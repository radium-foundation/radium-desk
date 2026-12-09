<?php

namespace App\Http\Controllers\Finance;

use App\Enums\StatutoryInvoiceChannel;
use App\Http\Controllers\Controller;
use App\Models\InventoryCustomer;
use App\Models\StatutoryInvoice;
use App\Services\ServicePos\ServicePaymentService;
use App\Support\Finance\FinanceAccess;
use App\Support\Finance\FinanceReceiptMethod;
use App\Support\Finance\FinanceReturnTo;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerPaymentController extends Controller
{
    public function __construct(
        private readonly ServicePaymentService $payments,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(
                FinanceAccess::allowsPermission(
                    $request->user(),
                    RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_VIEW,
                ),
                403,
            );

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $invoiceId = $request->integer('invoice_id');
        $selectedInvoice = $invoiceId > 0
            ? StatutoryInvoice::query()
                ->whereIn('channel', [
                    StatutoryInvoiceChannel::DeskService,
                    StatutoryInvoiceChannel::DeskPos,
                ])
                ->with('inventorySale.customer')
                ->find($invoiceId)
            : null;

        $outstanding = $selectedInvoice !== null
            ? $this->payments->outstandingForInvoice($selectedInvoice)
            : null;

        $requestedCustomerId = $request->integer('customer_id');
        $requestedCustomerId = $requestedCustomerId > 0 ? $requestedCustomerId : null;

        $selectedCustomerId = null;
        if ($selectedInvoice !== null) {
            $selectedCustomerId = $selectedInvoice->inventorySale?->customer_id;
            if ($selectedCustomerId === null && $selectedInvoice->buyer_phone) {
                $selectedCustomerId = InventoryCustomer::query()
                    ->where('phone', $selectedInvoice->buyer_phone)
                    ->value('id');
            }
        }
        if ($selectedCustomerId === null) {
            $selectedCustomerId = $requestedCustomerId;
        }

        $invoiceQuery = $this->invoiceLookupQuery($request);
        $payableInvoices = $this->payableInvoiceOptions($invoiceQuery, $requestedCustomerId);

        if ($selectedInvoice !== null && $payableInvoices->doesntContain('id', $selectedInvoice->id)) {
            $payableInvoices->prepend($selectedInvoice);
        }

        return view('finance.payments.index', [
            'payableInvoices' => $payableInvoices,
            'selectedInvoice' => $selectedInvoice,
            'selectedCustomerId' => $selectedCustomerId,
            'outstanding' => $outstanding,
            'invoiceQuery' => $invoiceQuery,
            'canRecord' => FinanceAccess::allowsPaymentRecord($request->user()),
        ]);
    }

    private function invoiceLookupQuery(Request $request): string
    {
        $query = $request->query('q');

        return is_string($query) ? trim($query) : '';
    }

    /**
     * @return Collection<int, StatutoryInvoice>
     */
    private function payableInvoiceOptions(string $invoiceQuery, ?int $customerId = null): Collection
    {
        $payableInvoices = StatutoryInvoice::query()
            ->whereIn('channel', [
                StatutoryInvoiceChannel::DeskService,
                StatutoryInvoiceChannel::DeskPos,
            ]);

        if ($customerId !== null) {
            $this->restrictToCustomer($payableInvoices, $customerId);
        }

        if ($invoiceQuery !== '') {
            $like = '%'.mb_strtolower($invoiceQuery, 'UTF-8').'%';
            $payableInvoices->where(function ($inner) use ($like): void {
                $inner->whereRaw("LOWER(COALESCE(invoice_number, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(buyer_name, '')) LIKE ?", [$like]);
            });
        }

        return $payableInvoices
            ->orderByDesc('issued_at')
            ->limit(100)
            ->get();
    }

    private function restrictToCustomer($query, int $customerId): void
    {
        $phone = InventoryCustomer::query()->whereKey($customerId)->value('phone');
        $phone = is_string($phone) ? trim($phone) : '';

        $query->where(function ($inner) use ($customerId, $phone): void {
            $inner->whereExists(function ($sale) use ($customerId): void {
                $sale->selectRaw('1')
                    ->from('inventory_sales')
                    ->whereColumn('inventory_sales.id', 'statutory_invoices.inventory_sale_id')
                    ->where('inventory_sales.customer_id', $customerId);
            })->orWhereExists(function ($order) use ($customerId): void {
                $order->selectRaw('1')
                    ->from('service_orders')
                    ->whereColumn('service_orders.statutory_invoice_id', 'statutory_invoices.id')
                    ->where('service_orders.customer_id', $customerId);
            });

            if ($phone !== '') {
                $inner->orWhere('statutory_invoices.buyer_phone', $phone);
            }
        });
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(FinanceAccess::allowsPaymentRecord($request->user()), 403);

        $data = $request->validate([
            'customer_id' => ['required', 'exists:inventory_customers,id'],
            'statutory_invoice_id' => ['required', 'exists:statutory_invoices,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'string', Rule::in(FinanceReceiptMethod::accepted())],
            'reference' => ['nullable', 'string', 'max:128'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_branch' => ['nullable', 'string', 'max:120'],
            'payment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'return_to' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }

                if (! is_string($value) || ! FinanceReturnTo::isSafe($value)) {
                    $fail('Return to must be a Finance page on this site.');
                }
            }],
        ]);

        $customer = InventoryCustomer::query()->findOrFail($data['customer_id']);
        $invoice = StatutoryInvoice::query()->findOrFail($data['statutory_invoice_id']);
        $bankDefaults = FinanceReceiptMethod::bankDefaults($data['method']);
        $bankName = $data['bank_name'] ?? $bankDefaults['bank_name'];
        $bankBranch = $data['bank_branch'] ?? $bankDefaults['bank_branch'];

        try {
            $this->payments->assertInvoiceSupportsPaymentRecording($invoice);
            $this->payments->assertNormalPaymentRecordingAllowed($invoice);

            $payment = $this->payments->recordPayment(
                customer: $customer,
                amount: (float) $data['amount'],
                method: $data['method'],
                paymentDate: new \DateTimeImmutable($data['payment_date']),
                actor: $request->user(),
                reference: $data['reference'] ?? null,
                notes: $data['notes'] ?? null,
                idempotencyKey: $data['idempotency_key'] ?? null,
                bankName: $bankName,
                bankBranch: $bankBranch,
            );

            $this->payments->allocatePayment(
                payment: $payment,
                invoice: $invoice,
                amount: (float) $data['amount'],
                actor: $request->user(),
                idempotencyKey: ($data['idempotency_key'] ?? null) !== null
                    ? 'alloc:'.$data['idempotency_key']
                    : null,
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $remaining = $this->payments->outstandingForInvoice($invoice->fresh() ?? $invoice);
        $status = 'Payment recorded. Outstanding: ₹'.number_format($remaining, 2);
        $returnTo = $data['return_to'] ?? null;
        if (is_string($returnTo) && FinanceReturnTo::isSafe($returnTo)) {
            return redirect()->to($returnTo)->with('status', $status);
        }

        return redirect()
            ->route('finance.payments.index', ['invoice_id' => $invoice->id])
            ->with('status', $status);
    }
}
