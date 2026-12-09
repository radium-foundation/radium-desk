<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\InventoryCustomer;
use App\Models\User;
use App\Services\Finance\CustomerLedgerService;
use App\Support\Finance\CsvDownload;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerLedgerController extends Controller
{
    public function __construct(
        private readonly CustomerLedgerService $ledger,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(self::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $customers = $this->ledger->searchCustomers($filters['q'], $filters['customer_id']);
        if ($filters['customer_id'] === null && $filters['q'] !== '' && $customers->count() === 1) {
            $filters['customer_id'] = (int) $customers->first()->id;
        }
        $customer = $filters['customer_id'] !== null
            ? InventoryCustomer::query()->find($filters['customer_id'])
            : null;
        $statement = $customer !== null
            ? $this->ledger->statement($customer, $filters['fy'], $filters['channel'])
            : null;

        return view('finance.customer-ledger.index', [
            'customers' => $customers,
            'customer' => $customer,
            'statement' => $statement,
            'filters' => $filters,
            'financialYears' => $this->yearOptions($filters['fy']),
            'canRecordPayment' => FinanceAccess::allowsPaymentRecord($request->user()),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $customer = $filters['customer_id'] !== null
            ? InventoryCustomer::query()->find($filters['customer_id'])
            : null;
        abort_unless($customer !== null, 404);

        $statement = $this->ledger->statement($customer, $filters['fy'], $filters['channel']);
        $slug = str($customer->name)->slug()->toString();
        if ($slug === '') {
            $slug = 'customer-'.$customer->id;
        }

        return CsvDownload::stream(
            'customer-ledger-'.$slug.'-'.$statement['fy'].'-'.$statement['channel'].'.csv',
            $this->ledger->csvHeaders(),
            $this->ledger->csvRows($statement),
        );
    }

    public static function allows(?User $user): bool
    {
        return FinanceAccess::allowsReceivables($user)
            || FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_VIEW);
    }

    /**
     * @return array{q: string, customer_id: ?int, fy: string, channel: string}
     */
    private function filters(Request $request): array
    {
        $customerId = $request->integer('customer_id');

        return [
            'q' => $request->string('q')->trim()->toString(),
            'customer_id' => $customerId > 0 ? $customerId : null,
            'fy' => $this->ledger->normalizeFinancialYear($request->string('fy')->toString()),
            'channel' => $this->ledger->normalizeChannel($request->string('channel')->toString()),
        ];
    }

    /**
     * @return list<string>
     */
    private function yearOptions(string $selected): array
    {
        $options = $this->ledger->financialYearOptions();
        if (! in_array($selected, $options, true)) {
            array_splice($options, -1, 0, [$selected]);
        }

        return $options;
    }
}
