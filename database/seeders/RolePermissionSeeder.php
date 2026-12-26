<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public const ROLE_SUPERADMIN = 'superadmin';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_AGENT = 'agent';

    public const ROLE_OPERATIONS_ADMIN = 'operations_admin';

    public const ROLE_SUPPORT_SPECIALIST = 'support_specialist';

    public const ROLE_CUSTOMER_COORDINATOR = 'customer_coordinator';

    public const ROLE_HARDWARE_TEAM = 'hardware_team';

    public const ROLE_ESCALATION_SPECIALIST = 'escalation_specialist';

    public const ROLE_EMPLOYEE = 'employee';

    public const PERMISSION_CORRECT_ORDER_IDENTITY = 'orders.correct-identity';

    public const PERMISSION_TEAM_ACTIVITY_VIEW = 'team-activity.view';

    public const PERMISSION_WORKFORCE_VIEW = 'workforce.view';

    public const PERMISSION_WORKFORCE_PAYROLL_MANAGE = 'workforce.payroll.manage';

    /**
     * Future: reopen a finalized payroll month. Super Admin only.
     */
    public const PERMISSION_WORKFORCE_PAYROLL_REOPEN = 'workforce.payroll.reopen';

    /** Short Attendance Phase 2 — HR review queue (view). */
    public const PERMISSION_SHORT_ATTENDANCE_VIEW = 'workforce.short_attendance.view';

    /** Short Attendance Phase 2 — HR review decisions (Shipra / Ops Admin). */
    public const PERMISSION_SHORT_ATTENDANCE_REVIEW = 'workforce.short_attendance.review';

    /**
     * Unblock a same-day late-login block. Seeded on Operations Admin (Shipra)
     * and Super Admin. Deploy must run RolePermissionSeeder so existing roles
     * receive it without a manual permission click.
     */
    public const PERMISSION_LATE_LOGIN_UNBLOCK = 'attendance.late_login.unblock';

    public const PERMISSION_FINANCE_VIEW = 'finance.view';

    public const PERMISSION_FINANCE_DASHBOARD_VIEW = 'finance.dashboard.view';

    public const PERMISSION_FINANCE_PAYMENTS_VIEW = 'finance.payments.view';

    public const PERMISSION_FINANCE_EXPENSES_VIEW = 'finance.expenses.view';

    public const PERMISSION_FINANCE_CASH_VIEW = 'finance.cash.view';

    public const PERMISSION_FINANCE_CLOSINGS_VIEW = 'finance.closings.view';

    public const PERMISSION_FINANCE_BANK_VIEW = 'finance.bank.view';

    public const PERMISSION_FINANCE_VENDOR_PAYMENTS_VIEW = 'finance.vendor-payments.view';

    public const PERMISSION_FINANCE_SETTINGS_VIEW = 'finance.settings.view';

    public const PERMISSION_FINANCE_INVOICES_VIEW = 'finance.invoices.view';

    public const PERMISSION_FINANCE_INVOICES_ISSUE = 'finance.invoices.issue';

    public const PERMISSION_FINANCE_INVOICES_CANCEL = 'finance.invoices.cancel';

    public const PERMISSION_FINANCE_REPORTS_EXPORT = 'finance.reports.export';

    public const PERMISSION_FINANCE_WALLET_VIEW = 'finance.wallet.view';

    public const PERMISSION_FINANCE_RECEIVABLES_VIEW = 'finance.receivables.view';

    public const PERMISSION_FINANCE_PAYMENTS_RECORD = 'finance.payments.record';

    public const PERMISSION_FINANCE_INVOICES_PAYMENT_BACKFILL = 'finance.invoices.payment_backfill';

    public const PERMISSION_SERVICES_VIEW = 'services.view';

    public const PERMISSION_SERVICES_MANAGE = 'services.manage';

    public const PERMISSION_SERVICE_POS_SELL = 'service-pos.sell';

    public const PERMISSION_CASHBOOK_VIEW = 'cashbook.view';

    public const PERMISSION_CASHBOOK_CREATE = 'cashbook.create';

    public const PERMISSION_CASHBOOK_MANAGE = 'cashbook.manage';

    public const PERMISSION_CASHBOOK_HISTORICAL = 'cashbook.historical';

    public const PERMISSION_EMAIL_REPLY = 'email.reply';

    public const PERMISSION_EMAIL_INTAKE_VIEW = 'email-intake.view';

    public const PERMISSION_EMAIL_INTAKE_MANAGE = 'email-intake.manage';

    /** WhatsApp Inbox Q&A auto-reply rules (CRUD, approval, dry-test). */
    public const PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE = 'whatsapp.auto-replies.manage';

    /** Record Finance-verified external wallet reverse → restore commercial service. */
    public const PERMISSION_COMMERCIAL_SERVICE_RESTORE = 'commercial.service.restore';

    /** Revoke a completed wallet refund (reverse wallet + restore service). */
    public const PERMISSION_REFUNDS_REVOKE = 'refunds.revoke';

    /** Re-route a pending_execution wallet refund to Cashfree when wallet credit is unsupported. */
    public const PERMISSION_REFUNDS_REROUTE_EXECUTION_METHOD = 'refunds.reroute_execution_method';

    /** View internal return/exchange cases (intake; no stock or tax effects). */
    public const PERMISSION_RETURNS_CASES_VIEW = 'returns.cases.view';

    /** Create internal return/exchange cases (intake only). */
    public const PERMISSION_RETURNS_CASES_CREATE = 'returns.cases.create';

    /**
     * Cross-branch return-case queue and central operations (read-only queue uses this alone).
     * Seeded on {@see self::ROLE_ADMIN}, {@see self::ROLE_OPERATIONS_ADMIN}, and {@see self::ROLE_SUPERADMIN}.
     */
    public const PERMISSION_RETURNS_CASES_CENTRAL = 'returns.cases.central';

    /** Receive returned goods on a case at an assigned branch (quarantine only). */
    public const PERMISSION_RETURNS_CASES_RECEIVE = 'returns.cases.receive';

    /** Record inspection results on received goods (no stock release). */
    public const PERMISSION_RETURNS_CASES_INSPECT = 'returns.cases.inspect';

    /** Submit POS return-case Finance refund request (branch; no payout). */
    public const PERMISSION_RETURNS_CASES_POS_REFUND_SUBMIT = 'returns.cases.pos_refund.submit';

    /** Review approve/reject POS return-case refund requests (central Finance; no payout). */
    public const PERMISSION_RETURNS_CASES_POS_REFUND_REVIEW = 'returns.cases.pos_refund.review';

    /** Submit order-based refund request for inspected online hardware return cases. */
    public const PERMISSION_RETURNS_CASES_ORDER_REFUND_SUBMIT = 'returns.cases.order_refund.submit';

    /** Record equal-value serial replacement on an inspected return case (branch). */
    public const PERMISSION_RETURNS_CASES_SERIAL_REPLACE = 'returns.cases.serial_replace';

    /** Submit online return-case Finance refund allocation (split tender; no payout). */
    public const PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_SUBMIT = 'returns.cases.order_refund.allocation.submit';

    /** Review approve/reject online return-case Finance refund allocations (central). */
    public const PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_REVIEW = 'returns.cases.order_refund.allocation.review';

    /** Execute approved online return-case Finance refund allocation lines (central; gated by config flag). */
    public const PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_EXECUTE = 'returns.cases.order_refund.allocation.execute';

    /** Request wallet-to-OPM conversion for a succeeded allocation wallet credit (branch or central). */
    public const PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_OPM_CONVERSION_REQUEST = 'returns.cases.order_refund.allocation.opm_conversion.request';

    public const PERMISSION_PRESHIP_CANCELLATIONS_SUBMIT = 'preship_cancellations.submit';

    public const PERMISSION_PRESHIP_CANCELLATIONS_VIEW = 'preship_cancellations.view';

    public const PERMISSION_PRESHIP_CANCELLATIONS_CENTRAL = 'preship_cancellations.central';

    public const PERMISSION_PRESHIP_CANCELLATIONS_REVIEW = 'preship_cancellations.review';

    public const PERMISSION_PRESHIP_CANCELLATIONS_APPROVE = 'preship_cancellations.approve';

    public const PERMISSION_PRESHIP_CANCELLATIONS_REJECT = 'preship_cancellations.reject';

    /** Hybrid return/exchange management workspace (filters, workflow panels; no stock completion). */
    public const PERMISSION_RETURNS_CASES_MANAGE = 'returns.cases.manage';

    /** Record planned replacement serial intent (no inventory allocation). */
    public const PERMISSION_RETURNS_CASES_HYBRID_PLAN_REPLACEMENT = 'returns.cases.hybrid.plan_replacement';

    public const PERMISSION_RETURNS_CASES_HYBRID_APPROVE_BUSINESS = 'returns.cases.hybrid.approve.business';

    public const PERMISSION_RETURNS_CASES_HYBRID_APPROVE_GOODWILL = 'returns.cases.hybrid.approve.goodwill';

    public const PERMISSION_RETURNS_CASES_HYBRID_APPROVE_PRICE = 'returns.cases.hybrid.approve.price_difference';

    public const PERMISSION_RETURNS_CASES_HYBRID_APPROVE_STATUTORY = 'returns.cases.hybrid.approve.statutory';

    public const PERMISSION_RETURNS_CASES_HYBRID_APPROVE_FINANCE = 'returns.cases.hybrid.approve.finance';

    /** Approve or reject return-case allocation wallet-to-OPM conversion (central Finance). */
    public const PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_APPROVE = 'refunds.wallet_opm_conversion.approve';

    /** Record manual Cashfree payout evidence and drive verification for wallet-to-OPM conversion (central Finance). */
    public const PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_PAYOUT = 'refunds.wallet_opm_conversion.payout';

    /** Release a wallet OPM reservation before payout (central Finance). */
    public const PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RELEASE = 'refunds.wallet_opm_conversion.release';

    public const PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RECONCILE = 'refunds.wallet_opm_conversion.reconcile';

    /** Read-only backup status in Administration (Super Admin only). */
    public const PERMISSION_BACKUPS_VIEW = 'backups.view';

    /** Quarantine/publish RadiumBox catalogue driver binaries via Desk UI (site-scoped). */
    public const PERMISSION_DRIVERS_MANAGE_RADIUMBOX = 'drivers.manage.radiumbox';

    public const PERMISSION_INVENTORY_VIEW = 'inventory.view';

    public const PERMISSION_INVENTORY_PRODUCTS_MANAGE = 'inventory.products.manage';

    /** Record verified packed shipping dimensions. Not product-master rights. */
    public const PERMISSION_INVENTORY_PACKAGING_VERIFY = 'inventory.packaging.verify';

    public const PERMISSION_INVENTORY_BRANCHES_MANAGE = 'inventory.branches.manage';

    public const PERMISSION_INVENTORY_STOCK_IN = 'inventory.stock.in';

    public const PERMISSION_INVENTORY_STOCK_TRANSFER = 'inventory.stock.transfer';

    public const PERMISSION_INVENTORY_STOCK_ADJUST = 'inventory.stock.adjust';

    public const PERMISSION_INVENTORY_STOCK_RESERVE = 'inventory.stock.reserve';

    public const PERMISSION_INVENTORY_OPENING_IMPORT = 'inventory.opening.import';

    public const PERMISSION_POS_VIEW = 'pos.view';

    public const PERMISSION_POS_SELL = 'pos.sell';

    /** View the Ready Queue operations workspace tab. Not a named-user grant. */
    public const PERMISSION_READY_QUEUE_VIEW = 'dashboard.ready_queue.view';

    /** Allocate Desk stock serials to hardware fulfilments. Not a named-user grant. */
    public const PERMISSION_HARDWARE_FULFILMENT_OPERATE = 'hardware.fulfilment.operate';

    /** Fill-if-absent shipping country overlay. Admin-team only. Not hardware_team. */
    public const PERMISSION_HARDWARE_FULFILMENT_CORRECT_COUNTRY = 'hardware.fulfilment.correct-country';

    /** Cancel a verified historical duplicate Desk fulfilment. Admin role only. */
    public const PERMISSION_HARDWARE_FULFILMENT_CANCEL_HISTORICAL_DUPLICATE = 'hardware.fulfilment.cancel-historical-duplicate';

    public const PERMISSION_POS_CANCEL = 'pos.cancel';

    /** Execute customer-requested serial exchange on a completed POS sale (serial swap only). */
    public const PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE = 'pos.customer_serial_exchange.execute';

    /** Attest owner-confirmed physical receipt and resaleable condition for serial exchange. */
    public const PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST = 'pos.customer_serial_exchange.attest';

    /** Record CA/statutory treatment approval for serial exchange with issued invoice. */
    public const PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_STATUTORY = 'pos.customer_serial_exchange.statutory';

    /** Confirm a pending UPI POS intent after checking the live bank. Assigned to no role. */
    public const PERMISSION_POS_PAYMENTS_VERIFY = 'pos.payments.verify';

    /** Operate stock and POS at every branch without a per-branch assignment. */
    public const PERMISSION_INVENTORY_OPERATE_ALL_BRANCHES = 'inventory.branches.operate-all';

    public const PERMISSION_PURCHASE_VIEW = 'purchase.view';

    public const PERMISSION_PURCHASE_CREATE = 'purchase.create';

    public const PERMISSION_PURCHASE_EDIT = 'purchase.edit';

    public const PERMISSION_PURCHASE_RECEIVE = 'purchase.receive';

    public const PERMISSION_PURCHASE_INVOICE = 'purchase.invoice';

    public const PERMISSION_PURCHASE_PAYMENT = 'purchase.payment';

    public const PERMISSION_PURCHASE_VENDOR_MANAGE = 'purchase.vendor.manage';

    public const PERMISSION_TODOS_VIEW = 'todos.view';

    public const PERMISSION_TODOS_CREATE = 'todos.create';

    public const PERMISSION_TODOS_UPDATE = 'todos.update';

    public const PERMISSION_TODOS_ASSIGN = 'todos.assign';

    public const PERMISSION_TODOS_MANAGE = 'todos.manage';

    /**
     * Baseline To-Do access for roles that already create leave requests.
     *
     * @var list<string>
     */
    private const TODO_BASELINE_PERMISSIONS = [
        self::PERMISSION_TODOS_VIEW,
        self::PERMISSION_TODOS_CREATE,
        self::PERMISSION_TODOS_UPDATE,
    ];

    /**
     * Inventory + POS action permissions for admin-team roles.
     *
     * @var list<string>
     */
    private const INVENTORY_ADMIN_PERMISSIONS = [
        self::PERMISSION_INVENTORY_VIEW,
        self::PERMISSION_INVENTORY_PRODUCTS_MANAGE,
        self::PERMISSION_INVENTORY_PACKAGING_VERIFY,
        self::PERMISSION_INVENTORY_BRANCHES_MANAGE,
        self::PERMISSION_INVENTORY_STOCK_IN,
        self::PERMISSION_INVENTORY_STOCK_TRANSFER,
        self::PERMISSION_INVENTORY_STOCK_ADJUST,
        self::PERMISSION_INVENTORY_STOCK_RESERVE,
        self::PERMISSION_INVENTORY_OPENING_IMPORT,
        self::PERMISSION_POS_VIEW,
        self::PERMISSION_POS_SELL,
        self::PERMISSION_POS_CANCEL,
        self::PERMISSION_INVENTORY_OPERATE_ALL_BRANCHES,
        self::PERMISSION_HARDWARE_FULFILMENT_OPERATE,
        self::PERMISSION_HARDWARE_FULFILMENT_CORRECT_COUNTRY,
        self::PERMISSION_SERVICES_VIEW,
        self::PERMISSION_SERVICES_MANAGE,
        self::PERMISSION_SERVICE_POS_SELL,
    ];

    /**
     * Counter + warehouse operations for hardware team.
     *
     * @var list<string>
     */
    private const INVENTORY_HARDWARE_PERMISSIONS = [
        self::PERMISSION_INVENTORY_VIEW,
        self::PERMISSION_INVENTORY_STOCK_IN,
        self::PERMISSION_INVENTORY_STOCK_TRANSFER,
        self::PERMISSION_INVENTORY_STOCK_RESERVE,
        self::PERMISSION_POS_VIEW,
        self::PERMISSION_POS_SELL,
        self::PERMISSION_HARDWARE_FULFILMENT_OPERATE,
        self::PERMISSION_RETURNS_CASES_VIEW,
        self::PERMISSION_RETURNS_CASES_RECEIVE,
        self::PERMISSION_RETURNS_CASES_INSPECT,
        self::PERMISSION_RETURNS_CASES_SERIAL_REPLACE,
        self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE,
        self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST,
    ];

    /**
     * Purchasing workflow permissions for admin-team roles.
     *
     * @var list<string>
     */
    private const PURCHASING_ADMIN_PERMISSIONS = [
        self::PERMISSION_PURCHASE_VIEW,
        self::PERMISSION_PURCHASE_CREATE,
        self::PERMISSION_PURCHASE_EDIT,
        self::PERMISSION_PURCHASE_RECEIVE,
        self::PERMISSION_PURCHASE_INVOICE,
        self::PERMISSION_PURCHASE_PAYMENT,
        self::PERMISSION_PURCHASE_VENDOR_MANAGE,
    ];

    /**
     * Cross-user assign/manage for admin team roles.
     *
     * @var list<string>
     */
    private const TODO_ADMIN_PERMISSIONS = [
        self::PERMISSION_TODOS_ASSIGN,
        self::PERMISSION_TODOS_MANAGE,
    ];

    /**
     * @var list<string>
     */
    public const DIRECT_ASSIGNABLE_PERMISSIONS = [
        self::PERMISSION_CORRECT_ORDER_IDENTITY,
        self::PERMISSION_CASHBOOK_VIEW,
        self::PERMISSION_CASHBOOK_CREATE,
        self::PERMISSION_CASHBOOK_MANAGE,
        self::PERMISSION_CASHBOOK_HISTORICAL,
        self::PERMISSION_EMAIL_REPLY,
        self::PERMISSION_EMAIL_INTAKE_VIEW,
        self::PERMISSION_EMAIL_INTAKE_MANAGE,
        self::PERMISSION_DRIVERS_MANAGE_RADIUMBOX,
    ];

    /**
     * Permissions granted alongside workforce team visibility.
     *
     * Any role that receives {@see self::PERMISSION_WORKFORCE_VIEW} inherits these
     * automatically so new operational roles do not need a separate Team Activity grant.
     *
     * @var list<string>
     */
    private const WORKFORCE_TEAM_VISIBILITY_PERMISSIONS = [
        self::PERMISSION_TEAM_ACTIVITY_VIEW,
    ];

    /**
     * Finance Phase 1 view permissions. Granted with {@see self::PERMISSION_FINANCE_VIEW}.
     *
     * @var list<string>
     */
    private const FINANCE_MODULE_VIEW_PERMISSIONS = [
        self::PERMISSION_FINANCE_DASHBOARD_VIEW,
        self::PERMISSION_FINANCE_PAYMENTS_VIEW,
        self::PERMISSION_FINANCE_EXPENSES_VIEW,
        self::PERMISSION_FINANCE_CASH_VIEW,
        self::PERMISSION_FINANCE_CLOSINGS_VIEW,
        self::PERMISSION_FINANCE_BANK_VIEW,
        self::PERMISSION_FINANCE_VENDOR_PAYMENTS_VIEW,
        self::PERMISSION_FINANCE_SETTINGS_VIEW,
        self::PERMISSION_FINANCE_INVOICES_VIEW,
        self::PERMISSION_FINANCE_REPORTS_EXPORT,
        self::PERMISSION_FINANCE_WALLET_VIEW,
        self::PERMISSION_FINANCE_RECEIVABLES_VIEW,
    ];

    /**
     * @var list<string>
     */
    public const SUPPORT_TEAM_ROLES = [
        self::ROLE_AGENT,
        self::ROLE_SUPPORT_SPECIALIST,
        self::ROLE_CUSTOMER_COORDINATOR,
    ];

    /**
     * @var list<string>
     */
    public const INQUIRY_ASSIGNMENT_ROLES = [
        self::ROLE_AGENT,
        self::ROLE_CUSTOMER_COORDINATOR,
    ];

    /**
     * @var list<string>
     */
    public const ADMIN_TEAM_ROLES = [
        self::ROLE_ADMIN,
        self::ROLE_OPERATIONS_ADMIN,
        self::ROLE_SUPERADMIN,
    ];

    /**
     * @var array<string, list<string>>
     */
    private const ROLE_PERMISSIONS = [
        self::ROLE_AGENT => [
            'orders.view',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'approvals.view',
            'refunds.view',
            'refunds.create',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            'leave-requests.view',
            'leave-requests.create',
            'workforce.view',
            'workforce.self',
            ...self::TODO_BASELINE_PERMISSIONS,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_EMAIL_INTAKE_VIEW,
            self::PERMISSION_EMAIL_INTAKE_MANAGE,
            self::PERMISSION_FINANCE_WALLET_VIEW,
        ],
        self::ROLE_SUPPORT_SPECIALIST => [
            'orders.view',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'approvals.view',
            'refunds.view',
            'refunds.create',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            'leave-requests.view',
            'leave-requests.create',
            'workforce.view',
            'workforce.self',
            ...self::TODO_BASELINE_PERMISSIONS,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_EMAIL_INTAKE_VIEW,
            self::PERMISSION_EMAIL_INTAKE_MANAGE,
            self::PERMISSION_FINANCE_WALLET_VIEW,
        ],
        self::ROLE_CUSTOMER_COORDINATOR => [
            'orders.view',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'approvals.view',
            'refunds.view',
            'refunds.create',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            'leave-requests.view',
            'leave-requests.create',
            'workforce.view',
            'workforce.self',
            ...self::TODO_BASELINE_PERMISSIONS,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_EMAIL_INTAKE_VIEW,
            self::PERMISSION_EMAIL_INTAKE_MANAGE,
            self::PERMISSION_FINANCE_WALLET_VIEW,
        ],
        self::ROLE_ESCALATION_SPECIALIST => [
            'orders.view',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'approvals.view',
            'refunds.view',
            'refunds.create',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            'leave-requests.view',
            'leave-requests.create',
            'workforce.view',
            'workforce.self',
            ...self::TODO_BASELINE_PERMISSIONS,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_FINANCE_WALLET_VIEW,
        ],
        self::ROLE_HARDWARE_TEAM => [
            'dashboard.hardware.view',
            'orders.view',
            'orders.update',
            'incidents.view',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'leave-requests.view',
            'leave-requests.create',
            'workforce.view',
            'workforce.self',
            ...self::TODO_BASELINE_PERMISSIONS,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            ...self::INVENTORY_HARDWARE_PERMISSIONS,
            self::PERMISSION_PRESHIP_CANCELLATIONS_SUBMIT,
            self::PERMISSION_PRESHIP_CANCELLATIONS_VIEW,
        ],
        // Non-support staff: own attendance + leave only (profile/notifications are auth-gated).
        self::ROLE_EMPLOYEE => [
            'leave-requests.view',
            'leave-requests.create',
            'workforce.self',
            ...self::TODO_BASELINE_PERMISSIONS,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
        ],
        self::ROLE_ADMIN => [
            'dashboard.hardware.view',
            self::PERMISSION_READY_QUEUE_VIEW,
            'orders.view',
            'orders.create',
            'orders.update',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'approvals.view',
            'approvals.create',
            'approvals.link',
            'refunds.view',
            'refunds.create',
            'refunds.review',
            'refunds.execute',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            self::PERMISSION_RETURNS_CASES_CENTRAL,
            self::PERMISSION_RETURNS_CASES_RECEIVE,
            self::PERMISSION_RETURNS_CASES_INSPECT,
            self::PERMISSION_RETURNS_CASES_POS_REFUND_SUBMIT,
            self::PERMISSION_RETURNS_CASES_POS_REFUND_REVIEW,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_SUBMIT,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_SUBMIT,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_REVIEW,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_EXECUTE,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_OPM_CONVERSION_REQUEST,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_APPROVE,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_PAYOUT,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RELEASE,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RECONCILE,
            self::PERMISSION_RETURNS_CASES_SERIAL_REPLACE,
            self::PERMISSION_RETURNS_CASES_MANAGE,
            self::PERMISSION_PRESHIP_CANCELLATIONS_SUBMIT,
            self::PERMISSION_PRESHIP_CANCELLATIONS_VIEW,
            self::PERMISSION_PRESHIP_CANCELLATIONS_CENTRAL,
            self::PERMISSION_PRESHIP_CANCELLATIONS_REVIEW,
            self::PERMISSION_PRESHIP_CANCELLATIONS_APPROVE,
            self::PERMISSION_PRESHIP_CANCELLATIONS_REJECT,
            self::PERMISSION_RETURNS_CASES_HYBRID_PLAN_REPLACEMENT,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_BUSINESS,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_GOODWILL,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_PRICE,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_STATUTORY,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_FINANCE,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_STATUTORY,
            'audit-logs.view',
            'automation-operations.view',
            'operations-dashboard.view',
            'system-settings.manage',
            'cashfree-webhook-logs.view',
            'users.view',
            'users.manage',
            'leave-requests.view',
            'leave-requests.create',
            'leave-requests.review',
            'leave-requests.manage',
            'workforce-calendar.manage',
            'team-performance.view',
            'workforce.view',
            'workforce.view.member',
            'workforce.self',
            'workforce.recognition.view',
            ...self::TODO_BASELINE_PERMISSIONS,
            ...self::TODO_ADMIN_PERMISSIONS,
            self::PERMISSION_SHORT_ATTENDANCE_VIEW,
            self::PERMISSION_SHORT_ATTENDANCE_REVIEW,
            self::PERMISSION_FINANCE_VIEW,
            self::PERMISSION_FINANCE_INVOICES_ISSUE,
            self::PERMISSION_FINANCE_INVOICES_CANCEL,
            self::PERMISSION_FINANCE_PAYMENTS_RECORD,
            self::PERMISSION_FINANCE_INVOICES_PAYMENT_BACKFILL,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_CASHBOOK_MANAGE,
            self::PERMISSION_EMAIL_REPLY,
            self::PERMISSION_EMAIL_INTAKE_VIEW,
            self::PERMISSION_EMAIL_INTAKE_MANAGE,
            self::PERMISSION_COMMERCIAL_SERVICE_RESTORE,
            self::PERMISSION_REFUNDS_REVOKE,
            self::PERMISSION_REFUNDS_REROUTE_EXECUTION_METHOD,
            self::PERMISSION_HARDWARE_FULFILMENT_CANCEL_HISTORICAL_DUPLICATE,
            ...self::INVENTORY_ADMIN_PERMISSIONS,
            ...self::PURCHASING_ADMIN_PERMISSIONS,
        ],
        self::ROLE_OPERATIONS_ADMIN => [
            'dashboard.hardware.view',
            self::PERMISSION_READY_QUEUE_VIEW,
            'orders.view',
            'orders.create',
            'orders.update',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'remarks.view',
            'remarks.create',
            'approvals.view',
            'approvals.create',
            'approvals.link',
            'refunds.view',
            'refunds.create',
            'refunds.review',
            'refunds.execute',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            self::PERMISSION_RETURNS_CASES_CENTRAL,
            self::PERMISSION_RETURNS_CASES_RECEIVE,
            self::PERMISSION_RETURNS_CASES_INSPECT,
            self::PERMISSION_RETURNS_CASES_POS_REFUND_SUBMIT,
            self::PERMISSION_RETURNS_CASES_POS_REFUND_REVIEW,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_SUBMIT,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_SUBMIT,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_REVIEW,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_EXECUTE,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_OPM_CONVERSION_REQUEST,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_APPROVE,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_PAYOUT,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RELEASE,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RECONCILE,
            self::PERMISSION_RETURNS_CASES_SERIAL_REPLACE,
            self::PERMISSION_RETURNS_CASES_MANAGE,
            self::PERMISSION_PRESHIP_CANCELLATIONS_SUBMIT,
            self::PERMISSION_PRESHIP_CANCELLATIONS_VIEW,
            self::PERMISSION_PRESHIP_CANCELLATIONS_CENTRAL,
            self::PERMISSION_PRESHIP_CANCELLATIONS_REVIEW,
            self::PERMISSION_PRESHIP_CANCELLATIONS_APPROVE,
            self::PERMISSION_PRESHIP_CANCELLATIONS_REJECT,
            self::PERMISSION_RETURNS_CASES_HYBRID_PLAN_REPLACEMENT,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_BUSINESS,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_GOODWILL,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_PRICE,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_STATUTORY,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_FINANCE,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_STATUTORY,
            'audit-logs.view',
            'automation-operations.view',
            'operations-dashboard.view',
            'platform-dashboard.view',
            'system-settings.manage',
            'cashfree-webhook-logs.view',
            'users.view',
            'users.manage',
            'leave-requests.view',
            'leave-requests.create',
            'leave-requests.review',
            'leave-requests.manage',
            'workforce-calendar.manage',
            'team-performance.view',
            'workforce.view',
            'workforce.view.member',
            'workforce.self',
            'workforce.recognition.view',
            'workforce.recognition.review',
            ...self::TODO_BASELINE_PERMISSIONS,
            ...self::TODO_ADMIN_PERMISSIONS,
            self::PERMISSION_SHORT_ATTENDANCE_VIEW,
            self::PERMISSION_SHORT_ATTENDANCE_REVIEW,
            self::PERMISSION_LATE_LOGIN_UNBLOCK,
            self::PERMISSION_WORKFORCE_PAYROLL_MANAGE,
            self::PERMISSION_FINANCE_VIEW,
            self::PERMISSION_FINANCE_INVOICES_ISSUE,
            self::PERMISSION_FINANCE_INVOICES_CANCEL,
            self::PERMISSION_FINANCE_PAYMENTS_RECORD,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_EMAIL_REPLY,
            self::PERMISSION_EMAIL_INTAKE_VIEW,
            self::PERMISSION_EMAIL_INTAKE_MANAGE,
            self::PERMISSION_COMMERCIAL_SERVICE_RESTORE,
            self::PERMISSION_REFUNDS_REVOKE,
            self::PERMISSION_REFUNDS_REROUTE_EXECUTION_METHOD,
            self::PERMISSION_DRIVERS_MANAGE_RADIUMBOX,
            ...self::INVENTORY_ADMIN_PERMISSIONS,
            ...self::PURCHASING_ADMIN_PERMISSIONS,
        ],
        self::ROLE_SUPERADMIN => [
            'dashboard.hardware.view',
            self::PERMISSION_READY_QUEUE_VIEW,
            'orders.view',
            'orders.create',
            'orders.update',
            'orders.delete',
            'incidents.view',
            'incidents.create',
            'incidents.update',
            'incidents.delete',
            'remarks.view',
            'remarks.create',
            'remarks.delete',
            'approvals.view',
            'approvals.create',
            'approvals.link',
            'approvals.delete',
            'refunds.view',
            'refunds.create',
            'refunds.review',
            'refunds.execute',
            'refunds.delete',
            self::PERMISSION_RETURNS_CASES_VIEW,
            self::PERMISSION_RETURNS_CASES_CREATE,
            self::PERMISSION_RETURNS_CASES_CENTRAL,
            self::PERMISSION_RETURNS_CASES_RECEIVE,
            self::PERMISSION_RETURNS_CASES_INSPECT,
            self::PERMISSION_RETURNS_CASES_POS_REFUND_SUBMIT,
            self::PERMISSION_RETURNS_CASES_POS_REFUND_REVIEW,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_SUBMIT,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_SUBMIT,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_REVIEW,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_EXECUTE,
            self::PERMISSION_RETURNS_CASES_ORDER_REFUND_ALLOCATION_OPM_CONVERSION_REQUEST,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_APPROVE,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_PAYOUT,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RELEASE,
            self::PERMISSION_REFUNDS_WALLET_OPM_CONVERSION_RECONCILE,
            self::PERMISSION_RETURNS_CASES_SERIAL_REPLACE,
            self::PERMISSION_RETURNS_CASES_MANAGE,
            self::PERMISSION_PRESHIP_CANCELLATIONS_SUBMIT,
            self::PERMISSION_PRESHIP_CANCELLATIONS_VIEW,
            self::PERMISSION_PRESHIP_CANCELLATIONS_CENTRAL,
            self::PERMISSION_PRESHIP_CANCELLATIONS_REVIEW,
            self::PERMISSION_PRESHIP_CANCELLATIONS_APPROVE,
            self::PERMISSION_PRESHIP_CANCELLATIONS_REJECT,
            self::PERMISSION_RETURNS_CASES_HYBRID_PLAN_REPLACEMENT,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_BUSINESS,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_GOODWILL,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_PRICE,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_STATUTORY,
            self::PERMISSION_RETURNS_CASES_HYBRID_APPROVE_FINANCE,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST,
            self::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_STATUTORY,
            'audit-logs.view',
            'automation-operations.view',
            'operations-dashboard.view',
            'platform-dashboard.view',
            'system-settings.manage',
            'cashfree-webhook-logs.view',
            'users.view',
            'users.manage',
            'leave-requests.view',
            'leave-requests.create',
            'leave-requests.review',
            'leave-requests.manage',
            'workforce-calendar.manage',
            'team-performance.view',
            'workforce.view',
            'workforce.view.member',
            'workforce.self',
            'workforce.recognition.view',
            'workforce.recognition.review',
            ...self::TODO_BASELINE_PERMISSIONS,
            ...self::TODO_ADMIN_PERMISSIONS,
            self::PERMISSION_SHORT_ATTENDANCE_VIEW,
            self::PERMISSION_SHORT_ATTENDANCE_REVIEW,
            self::PERMISSION_LATE_LOGIN_UNBLOCK,
            self::PERMISSION_WORKFORCE_PAYROLL_MANAGE,
            self::PERMISSION_WORKFORCE_PAYROLL_REOPEN,
            self::PERMISSION_FINANCE_VIEW,
            self::PERMISSION_FINANCE_INVOICES_ISSUE,
            self::PERMISSION_FINANCE_INVOICES_CANCEL,
            self::PERMISSION_FINANCE_PAYMENTS_RECORD,
            self::PERMISSION_FINANCE_INVOICES_PAYMENT_BACKFILL,
            self::PERMISSION_CASHBOOK_VIEW,
            self::PERMISSION_CASHBOOK_CREATE,
            self::PERMISSION_CASHBOOK_MANAGE,
            self::PERMISSION_CASHBOOK_HISTORICAL,
            self::PERMISSION_EMAIL_REPLY,
            self::PERMISSION_EMAIL_INTAKE_VIEW,
            self::PERMISSION_EMAIL_INTAKE_MANAGE,
            self::PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE,
            self::PERMISSION_COMMERCIAL_SERVICE_RESTORE,
            self::PERMISSION_REFUNDS_REVOKE,
            self::PERMISSION_REFUNDS_REROUTE_EXECUTION_METHOD,
            self::PERMISSION_BACKUPS_VIEW,
            self::PERMISSION_DRIVERS_MANAGE_RADIUMBOX,
            ...self::INVENTORY_ADMIN_PERMISSIONS,
            ...self::PURCHASING_ADMIN_PERMISSIONS,
        ],
    ];

    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = collect(self::ROLE_PERMISSIONS)
            ->flatten()
            ->merge(self::DIRECT_ASSIGNABLE_PERMISSIONS)
            ->merge(self::WORKFORCE_TEAM_VISIBILITY_PERMISSIONS)
            ->merge(self::FINANCE_MODULE_VIEW_PERMISSIONS)
            ->merge(self::TODO_BASELINE_PERMISSIONS)
            ->merge(self::TODO_ADMIN_PERMISSIONS)
            ->merge([
                self::PERMISSION_POS_PAYMENTS_VERIFY,
                self::PERMISSION_SERVICES_VIEW,
                self::PERMISSION_SERVICES_MANAGE,
                self::PERMISSION_SERVICE_POS_SELL,
                self::PERMISSION_FINANCE_RECEIVABLES_VIEW,
                self::PERMISSION_FINANCE_PAYMENTS_RECORD,
                self::PERMISSION_FINANCE_INVOICES_PAYMENT_BACKFILL,
                self::PERMISSION_DRIVERS_MANAGE_RADIUMBOX,
            ])
            ->merge(self::PURCHASING_ADMIN_PERMISSIONS)
            ->unique()
            ->values();

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (self::ROLE_PERMISSIONS as $roleName => $rolePermissions) {
            $role = Role::findOrCreate($roleName, 'web');
            $role->syncPermissions($this->permissionsForRole($rolePermissions));
        }
    }

    /**
     * @param  list<string>  $rolePermissions
     * @return list<string>
     */
    private function permissionsForRole(array $rolePermissions): array
    {
        $expanded = $rolePermissions;

        if (in_array(self::PERMISSION_WORKFORCE_VIEW, $rolePermissions, true)) {
            $expanded = [
                ...$expanded,
                ...self::WORKFORCE_TEAM_VISIBILITY_PERMISSIONS,
            ];
        }

        if (in_array(self::PERMISSION_FINANCE_VIEW, $rolePermissions, true)) {
            $expanded = [
                ...$expanded,
                ...self::FINANCE_MODULE_VIEW_PERMISSIONS,
            ];
        }

        return array_values(array_unique($expanded));
    }
}
