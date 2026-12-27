<?php

namespace App\Http\Controllers\Finance;

use App\Enums\PosHistoricalPaymentMethod;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoicePaymentBackfillOutcome;
use App\Http\Controllers\Controller;
use App\Models\InventoryCustomer;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoicePaymentReconciliation;
use App\Models\User;
use App\Services\ServicePos\ServicePaymentService;
use App\Services\StatutoryInvoice\BuyerGstin;
use App\Services\StatutoryInvoice\StatutoryInvoicePaymentBackfillService;
use App\Services\StatutoryInvoice\StatutoryInvoicePaymentReconciliationService;
use App\Support\Finance\FinanceAccess;
use App\Support\Finance\FinanceReceiptMethod;
use App\Support\Finance\FinanceReturnTo;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerPaymentController extends Controller
{
    public function __construct(
        private readonly ServicePaymentService $payments,
        private readonly StatutoryInvoicePaymentReconciliationService $reconciliation,
        private readonly StatutoryInvoicePaymentBackfillService $backfill,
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
            if ($this->shouldBridgeHistoricalBackfill($request->user(), $invoice)) {
                $historicalMethod = $this->historicalBackfillMethod($data['method']);
                if ($historicalMethod !== null) {
                    $record = $this->backfill->backfill(
                        $invoice,
                        $request->user(),
                        $this->historicalBackfillPayload($invoice, $data, $bankName, $bankBranch, $historicalMethod),
                    );

                    return $this->redirectWithStatus(
                        $invoice,
                        $data['return_to'] ?? null,
                        $this->historicalBackfillStatus($record),
                    );
                }
            }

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
                    ? $this->boundedIdempotencyKey('alloc:', $data['idempotency_key'])
                    : null,
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $remaining = $this->payments->outstandingForInvoice($invoice->fresh() ?? $invoice);

        return $this->redirectWithStatus(
            $invoice,
            $data['return_to'] ?? null,
            'Payment recorded. Outstanding: ₹'.number_format($remaining, 2),
        );
    }

    private function shouldBridgeHistoricalBackfill(?User $user, StatutoryInvoice $invoice): bool
    {
        return $this->reconciliation->requiresReconciliation($invoice)
            && $this->reconciliation->allowsBackfill($invoice)
            && FinanceAccess::allowsPaymentBackfill($user);
    }

    /**
     * Maps a Finance receipt method onto a historical backfill case.
     * UPI and legacy Bank Transfer are not in {@see PosHistoricalPaymentMethod::backfillCases()}.
     */
    private function historicalBackfillMethod(string $method): ?PosHistoricalPaymentMethod
    {
        $mapped = match ($method) {
            FinanceReceiptMethod::HDFC_M => PosHistoricalPaymentMethod::HdfcM,
            FinanceReceiptMethod::HDFC_D => PosHistoricalPaymentMethod::HdfcD,
            FinanceReceiptMethod::INDUSIND => PosHistoricalPaymentMethod::Indus,
            FinanceReceiptMethod::CASH => PosHistoricalPaymentMethod::Cash,
            default => null,
        };

        if ($mapped === null || ! $mapped->isAllowedForHistoricalBackfill()) {
            return null;
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function historicalBackfillPayload(
        StatutoryInvoice $invoice,
        array $data,
        ?string $bankName,
        ?string $bankBranch,
        PosHistoricalPaymentMethod $method,
    ): array {
        $amount = round((float) $data['amount'], 2);
        $outstanding = $this->reconciliation->outstandingAmount($invoice);
        $outcome = $amount >= ($outstanding - 0.005)
            ? StatutoryInvoicePaymentBackfillOutcome::Paid
            : StatutoryInvoicePaymentBackfillOutcome::PartiallyPaid;
        $notes = isset($data['notes']) ? trim((string) $data['notes']) : '';

        return [
            'outcome' => $outcome->value,
            'amount' => $amount,
            'payment_date' => $data['payment_date'],
            'payment_method' => $method->value,
            'bank_name' => $bankName,
            'bank_branch' => $bankBranch,
            'reference' => $data['reference'] ?? null,
            'verification_remark' => $notes !== ''
                ? $notes
                : 'Recorded via Finance Customer Payments ('.$data['method'].')',
            'confirm' => true,
        ];
    }

    private function historicalBackfillStatus(StatutoryInvoicePaymentReconciliation $record): string
    {
        if ($record->outcome === StatutoryInvoicePaymentBackfillOutcome::Paid) {
            return 'Historical payment recorded. Invoice marked paid.';
        }

        return 'Historical payment recorded. Invoice remains partially paid.';
    }

    private function redirectWithStatus(StatutoryInvoice $invoice, mixed $returnTo, string $status): RedirectResponse
    {
        return $this->redirectToFinance($returnTo, $status, [
            'finance.payments.index',
            ['invoice_id' => $invoice->id],
        ]);
    }

    public function storeLumpSum(Request $request): RedirectResponse
    {
        abort_unless(FinanceAccess::allowsPaymentRecord($request->user()), 403);

        $data = $request->validate([
            'customer_id' => ['required', 'exists:inventory_customers,id'],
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
            'allocations' => ['nullable', 'array'],
            'allocations.*.statutory_invoice_id' => ['required', 'integer', 'exists:statutory_invoices,id'],
            'allocations.*.amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $customer = InventoryCustomer::query()->findOrFail((int) $data['customer_id']);
        $totalAmount = round((float) $data['amount'], 2);
        $rawAllocations = is_array($data['allocations'] ?? null) ? $data['allocations'] : [];
        $bankDefaults = FinanceReceiptMethod::bankDefaults($data['method']);
        $bankName = $data['bank_name'] ?? $bankDefaults['bank_name'];
        $bankBranch = $data['bank_branch'] ?? $bankDefaults['bank_branch'];
        $notes = isset($data['notes']) ? trim((string) $data['notes']) : '';

        try {
            $summary = DB::transaction(function () use (
                $request,
                $customer,
                $data,
                $totalAmount,
                $rawAllocations,
                $bankName,
                $bankBranch,
                $notes,
            ): array {
                $allocationRows = [];
                $allocationTotal = 0.0;
                foreach ($rawAllocations as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $invoiceId = (int) ($row['statutory_invoice_id'] ?? 0);
                    $lineAmount = round((float) ($row['amount'] ?? 0), 2);
                    if ($invoiceId <= 0 || $lineAmount <= 0) {
                        throw ValidationException::withMessages([
                            'allocations' => 'Each allocation must target an invoice with a positive amount.',
                        ]);
                    }
                    $allocationRows[] = ['invoice_id' => $invoiceId, 'amount' => $lineAmount];
                    $allocationTotal = round($allocationTotal + $lineAmount, 2);
                }

                if ($allocationTotal - $totalAmount > 0.005) {
                    throw ValidationException::withMessages([
                        'allocations' => 'Allocated amounts cannot exceed the total receipt.',
                    ]);
                }

                $invoices = StatutoryInvoice::query()
                    ->whereIn('id', array_column($allocationRows, 'invoice_id'))
                    ->get()
                    ->keyBy('id');

                $needsHistoricalBackfill = false;
                foreach ($allocationRows as $line) {
                    /** @var StatutoryInvoice|null $invoice */
                    $invoice = $invoices->get($line['invoice_id']);
                    if ($invoice === null) {
                        throw ValidationException::withMessages([
                            'allocations' => 'One or more invoices could not be found.',
                        ]);
                    }

                    if (! $this->invoiceBelongsToCustomerGroup($customer, $invoice)) {
                        throw ValidationException::withMessages([
                            'allocations' => 'Each invoice must belong to the selected customer or the same company PAN.',
                        ]);
                    }

                    $this->payments->assertInvoiceSupportsPaymentRecording($invoice);
                    $outstanding = $this->payments->outstandingForInvoice($invoice);
                    if ($line['amount'] - $outstanding > 0.005) {
                        throw ValidationException::withMessages([
                            'allocations' => 'An allocation exceeds the invoice outstanding balance.',
                        ]);
                    }

                    if ($this->shouldBridgeHistoricalBackfill($request->user(), $invoice)) {
                        $needsHistoricalBackfill = true;
                        if ($this->historicalBackfillMethod($data['method']) === null) {
                            throw ValidationException::withMessages([
                                'method' => 'Historical POS invoices in this receipt require HDFC M, HDFC D, IndusInd, or Cash.',
                            ]);
                        }
                    } elseif ($this->reconciliation->requiresReconciliation($invoice)) {
                        throw ValidationException::withMessages([
                            'allocations' => 'Historical payment reconciliation permission is required for one or more selected invoices.',
                        ]);
                    } else {
                        $this->payments->assertNormalPaymentRecordingAllowed($invoice);
                    }
                }

                if ($needsHistoricalBackfill && ! FinanceAccess::allowsPaymentBackfill($request->user())) {
                    throw ValidationException::withMessages([
                        'allocations' => 'Historical payment reconciliation permission is required for one or more selected invoices.',
                    ]);
                }

                $payment = $this->payments->recordPayment(
                    customer: $customer,
                    amount: $totalAmount,
                    method: $data['method'],
                    paymentDate: new \DateTimeImmutable($data['payment_date']),
                    actor: $request->user(),
                    reference: $data['reference'] ?? null,
                    notes: $notes !== '' ? $notes : null,
                    idempotencyKey: $data['idempotency_key'] ?? null,
                    bankName: $bankName,
                    bankBranch: $bankBranch,
                );

                $invoiceCount = 0;
                foreach ($allocationRows as $index => $line) {
                    $invoice = $invoices->get($line['invoice_id']);
                    if (! $invoice instanceof StatutoryInvoice) {
                        continue;
                    }

                    if ($this->shouldBridgeHistoricalBackfill($request->user(), $invoice)) {
                        $remark = $notes !== ''
                            ? $notes
                            : 'Recorded via Finance lump-sum receipt ('.$data['method'].')';
                        $this->backfill->attachExistingCustomerPayment(
                            payment: $payment,
                            invoice: $invoice,
                            actor: $request->user(),
                            amount: $line['amount'],
                            verificationRemark: $remark,
                        );
                    } else {
                        $this->payments->allocatePayment(
                            payment: $payment,
                            invoice: $invoice,
                            amount: $line['amount'],
                            actor: $request->user(),
                            idempotencyKey: ($data['idempotency_key'] ?? null) !== null
                                ? $this->boundedIdempotencyKey('lump-alloc:', $data['idempotency_key'], $invoice->id)
                                : null,
                        );
                    }
                    $invoiceCount++;
                }

                $advance = $this->payments->unallocatedForPayment($payment->fresh() ?? $payment);

                return [
                    'allocated' => $allocationTotal,
                    'advance' => $advance,
                    'invoice_count' => $invoiceCount,
                ];
            });
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $message = $this->lumpSumStatusMessage(
            total: $totalAmount,
            allocated: (float) $summary['allocated'],
            advance: (float) $summary['advance'],
            invoiceCount: (int) $summary['invoice_count'],
        );

        return $this->redirectToFinance(
            $data['return_to'] ?? null,
            $message,
            [
                'finance.customer-ledger.index',
                ['customer_id' => $customer->id],
            ],
        );
    }

    public function applyAdvance(Request $request): RedirectResponse
    {
        abort_unless(FinanceAccess::allowsPaymentRecord($request->user()), 403);

        $data = $request->validate([
            'customer_id' => ['required', 'exists:inventory_customers,id'],
            'statutory_invoice_id' => ['required', 'exists:statutory_invoices,id'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'return_to' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }

                if (! is_string($value) || ! FinanceReturnTo::isSafe($value)) {
                    $fail('Return to must be a Finance page on this site.');
                }
            }],
        ]);

        $customer = InventoryCustomer::query()->findOrFail((int) $data['customer_id']);
        $invoice = StatutoryInvoice::query()->findOrFail((int) $data['statutory_invoice_id']);

        try {
            $applied = DB::transaction(function () use ($request, $customer, $invoice, $data): float {
                if (! $this->invoiceBelongsToCustomerGroup($customer, $invoice)) {
                    throw ValidationException::withMessages([
                        'statutory_invoice_id' => 'This invoice does not belong to the selected customer.',
                    ]);
                }

                $this->payments->assertInvoiceSupportsPaymentRecording($invoice);
                $outstanding = $this->payments->outstandingForInvoice($invoice);
                if ($outstanding <= 0) {
                    throw ValidationException::withMessages([
                        'statutory_invoice_id' => 'This invoice has no outstanding balance.',
                    ]);
                }

                $availableAdvance = $this->payments->availableAdvanceForCustomer((int) $customer->id);
                if ($availableAdvance <= 0.005) {
                    throw ValidationException::withMessages([
                        'amount' => 'No advance credit is available for this customer.',
                    ]);
                }

                $requested = isset($data['amount']) ? round((float) $data['amount'], 2) : null;
                $target = $requested ?? round(min($availableAdvance, $outstanding), 2);
                if ($target <= 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'Amount must be greater than zero.',
                    ]);
                }
                if ($target - $outstanding > 0.005) {
                    throw ValidationException::withMessages([
                        'amount' => 'Amount cannot exceed the invoice outstanding balance.',
                    ]);
                }
                if ($target - $availableAdvance > 0.005) {
                    throw ValidationException::withMessages([
                        'amount' => 'Amount cannot exceed available advance credit.',
                    ]);
                }

                $remaining = $target;
                foreach ($this->payments->unallocatedPaymentsFifo($customer) as $payment) {
                    if ($remaining <= 0.005) {
                        break;
                    }

                    $bucket = $this->payments->unallocatedForPayment($payment);
                    if ($bucket <= 0.005) {
                        continue;
                    }

                    $slice = round(min($remaining, $bucket), 2);
                    if ($this->shouldBridgeHistoricalBackfill($request->user(), $invoice)) {
                        if (! FinanceAccess::allowsPaymentBackfill($request->user())) {
                            throw ValidationException::withMessages([
                                'invoice' => 'Historical payment reconciliation permission is required before advance can be applied.',
                            ]);
                        }

                        $this->backfill->attachExistingCustomerPayment(
                            payment: $payment,
                            invoice: $invoice,
                            actor: $request->user(),
                            amount: $slice,
                            verificationRemark: 'Applied from Finance unallocated advance credit.',
                        );
                    } else {
                        if ($this->reconciliation->requiresReconciliation($invoice)) {
                            throw ValidationException::withMessages([
                                'invoice' => 'Historical payment reconciliation is required before advance can be applied.',
                            ]);
                        }
                        $this->payments->assertNormalPaymentRecordingAllowed($invoice);
                        $this->payments->allocatePayment(
                            payment: $payment,
                            invoice: $invoice,
                            amount: $slice,
                            actor: $request->user(),
                        );
                    }

                    $remaining = round($remaining - $slice, 2);
                }

                if ($remaining > 0.005) {
                    throw ValidationException::withMessages([
                        'amount' => 'Advance credit changed while applying. Please try again.',
                    ]);
                }

                return $target;
            });
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $label = (string) ($invoice->invoice_number ?: 'Invoice '.$invoice->id);
        $message = 'Applied ₹'.number_format($applied, 2).' from advance credit to '.$label.'.';

        return $this->redirectToFinance(
            $data['return_to'] ?? null,
            $message,
            [
                'finance.customer-ledger.index',
                ['customer_id' => $customer->id],
            ],
        );
    }

    private function lumpSumStatusMessage(float $total, float $allocated, float $advance, int $invoiceCount): string
    {
        $base = 'Recorded ₹'.number_format($total, 2);
        if ($invoiceCount === 0) {
            return $base.' as advance credit.';
        }

        $parts = $base.' across '.$invoiceCount.' invoice'.($invoiceCount === 1 ? '' : 's')
            .' (₹'.number_format($allocated, 2).' allocated';

        if ($advance > 0.005) {
            return $parts.', ₹'.number_format($advance, 2).' saved as advance credit).';
        }

        return $parts.').';
    }

    private function redirectToFinance(mixed $returnTo, string $status, array $fallback): RedirectResponse
    {
        if (is_string($returnTo) && FinanceReturnTo::isSafe($returnTo)) {
            return redirect()->to($returnTo)->with('status', $status);
        }

        return redirect()->route($fallback[0], $fallback[1] ?? [])->with('status', $status);
    }

    private function invoiceBelongsToCustomerGroup(InventoryCustomer $customer, StatutoryInvoice $invoice): bool
    {
        $invoiceCustomerId = $this->resolveInvoiceCustomerId($invoice);
        if ($invoiceCustomerId !== null && $invoiceCustomerId === (int) $customer->id) {
            return true;
        }

        $customerPan = $this->panFromGstin($customer->gstin);
        $invoicePan = $this->panFromGstin($invoice->buyer_gstin);
        if ($invoicePan === null && $invoiceCustomerId !== null) {
            $linked = InventoryCustomer::query()->find($invoiceCustomerId);
            $invoicePan = $this->panFromGstin($linked?->gstin);
        }

        return $customerPan !== null && $invoicePan !== null && $customerPan === $invoicePan;
    }

    private function resolveInvoiceCustomerId(StatutoryInvoice $invoice): ?int
    {
        $invoice->loadMissing('inventorySale');
        if ($invoice->inventorySale?->customer_id !== null) {
            return (int) $invoice->inventorySale->customer_id;
        }

        $orderCustomerId = ServiceOrder::query()
            ->where('statutory_invoice_id', $invoice->id)
            ->value('customer_id');

        if ($orderCustomerId !== null) {
            return (int) $orderCustomerId;
        }

        $phone = is_string($invoice->buyer_phone) ? trim($invoice->buyer_phone) : '';
        if ($phone !== '') {
            $id = InventoryCustomer::query()->where('phone', $phone)->value('id');

            return $id !== null ? (int) $id : null;
        }

        return null;
    }

    private function panFromGstin(mixed $gstin): ?string
    {
        if (! is_string($gstin) || ! BuyerGstin::isValid($gstin)) {
            return null;
        }

        $normalized = BuyerGstin::normalize($gstin);

        return substr($normalized, 2, 10);
    }

    private function boundedIdempotencyKey(string $prefix, string $base, ?int $suffix = null): string
    {
        $key = $suffix !== null
            ? $prefix.$base.':'.$suffix
            : $prefix.$base;

        if (strlen($key) <= 120) {
            return $key;
        }

        return $prefix.'h:'.substr(hash('sha256', $key), 0, 48);
    }
}
