@props([
    'active' => 'dashboard',
])

@php
    use App\Enums\UpiPaymentRequestStatus;
    use App\Models\RefundRequest;
    use App\Models\UpiPaymentRequest;
    use App\Support\Finance\FinanceAccess;
    use App\Support\Inventory\PosAccess;
    use App\Support\PreShipmentCancellation\PreShipmentCancellationAccess;
    use Database\Seeders\RolePermissionSeeder;
    use Illuminate\Support\Facades\Gate;

    $user = auth()->user();

    $upiPendingCount = 0;
    if (PosAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY)) {
        $upiPendingCount = UpiPaymentRequest::query()
            ->where('status', UpiPaymentRequestStatus::Pending)
            ->count();
    }

    $tabs = [
        'dashboard' => [
            'label' => 'Dashboard',
            'url' => route('finance.dashboard'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_DASHBOARD_VIEW),
        ],
        'payments' => [
            'label' => 'Customer Payments',
            'url' => route('finance.payments.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_VIEW),
        ],
        'upi_verification' => [
            'label' => 'UPI Verification',
            'url' => route('pos.upi.customer-requests.index'),
            'visible' => PosAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY),
            'badge' => $upiPendingCount,
        ],
        'radium_money' => [
            'label' => 'Radium Money',
            'icon' => 'icons.radium-money',
            'url' => route('finance.radium-money.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_WALLET_VIEW),
        ],
        'receivables' => [
            'label' => 'Receivables',
            'url' => route('finance.receivables.index'),
            'visible' => FinanceAccess::allowsReceivables($user),
        ],
        'customer_ledger' => [
            'label' => 'Customer Ledger',
            'url' => route('finance.customer-ledger.index'),
            'visible' => FinanceAccess::allowsReceivables($user)
                || FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_VIEW),
        ],
        'expenses' => [
            'label' => 'Expenses',
            'url' => route('finance.expenses.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_EXPENSES_VIEW),
        ],
        'cash' => [
            'label' => 'Cash Ledger',
            'url' => route('finance.cash.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_CASH_VIEW),
        ],
        'closings' => [
            'label' => 'Daily Closing',
            'url' => route('finance.closings.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_CLOSINGS_VIEW),
        ],
        'bank' => [
            'label' => 'Bank Ledger',
            'url' => route('finance.bank.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_BANK_VIEW),
        ],
        'vendor_payments' => [
            'label' => 'Vendor Payments',
            'url' => route('finance.vendor-payments.index'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_VENDOR_PAYMENTS_VIEW),
        ],
        'cash_book' => [
            'label' => 'Cash Book',
            'url' => route('cash-book.index'),
            'visible' => $user?->can(RolePermissionSeeder::PERMISSION_CASHBOOK_VIEW) ?? false,
        ],
        'refunds' => [
            'label' => 'Refunds',
            'url' => route('dashboard', ['workspace' => 'refunds', 'status' => 'pending']),
            'visible' => Gate::check('viewAny', RefundRequest::class),
        ],
        'preship_cancellations' => [
            'label' => 'Pre-ship cancel',
            'url' => route('pre-shipment-cancellations.central-queue'),
            'visible' => PreShipmentCancellationAccess::canViewCentral($user),
        ],
        'ca_monthly_report' => [
            'label' => 'Sales Report',
            'url' => route('finance.reports.ca-monthly.index'),
            'visible' => FinanceAccess::allowsInvoices($user),
        ],
        'gst_compliance' => [
            'label' => 'GST Compliance',
            'url' => route('finance.gst-compliance.index'),
            'visible' => FinanceAccess::allowsGstCompliance($user),
        ],
        'invoices' => [
            'label' => 'Statutory invoices',
            'url' => route('finance.invoices.index'),
            'visible' => FinanceAccess::allowsInvoices($user),
        ],
        'historical' => [
            'label' => 'Historical reprint',
            'url' => route('finance.invoices.historical'),
            'visible' => FinanceAccess::allowsInvoices($user),
        ],
        'issue' => [
            'label' => 'Issue invoices',
            'url' => route('finance.invoices.pending'),
            'visible' => FinanceAccess::allowsInvoices($user),
        ],
        'settings' => [
            'label' => 'Settings',
            'url' => route('finance.settings.cash-accounts'),
            'visible' => FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_SETTINGS_VIEW),
        ],
    ];

    $primaryKeys = ['dashboard', 'payments', 'upi_verification', 'radium_money', 'expenses', 'cash_book', 'refunds', 'closings'];
    $reportKeys = [
        'receivables',
        'customer_ledger',
        'cash',
        'bank',
        'vendor_payments',
        'preship_cancellations',
        'ca_monthly_report',
        'gst_compliance',
        'invoices',
        'historical',
        'issue',
        'settings',
    ];
    $primary = [];
    $reports = [];

    foreach ($primaryKeys as $key) {
        if (isset($tabs[$key]) && ($tabs[$key]['visible'] ?? true)) {
            $primary[$key] = $tabs[$key];
        }
    }

    foreach ($reportKeys as $key) {
        if (isset($tabs[$key]) && ($tabs[$key]['visible'] ?? true)) {
            $reports[$key] = $tabs[$key];
        }
    }

    foreach ($tabs as $key => $tab) {
        if (isset($primary[$key]) || isset($reports[$key]) || ! ($tab['visible'] ?? true)) {
            continue;
        }

        $reports[$key] = $tab;
    }
@endphp

@include('navigation.partials.grouped-workspace-tabs', [
    'ariaLabel' => 'Finance workspace',
    'navClass' => 'workspace-nav finance-workspace-nav mb-4',
    'primary' => $primary,
    'menus' => $reports === [] ? [] : [['label' => 'Ledgers & Reports', 'items' => $reports]],
    'active' => $active,
])
