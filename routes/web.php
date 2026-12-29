<?php

use App\Http\Controllers\Admin\BackupStatusController;
use App\Http\Controllers\Admin\PerformanceIntelligenceController;
use App\Http\Controllers\AdministrationHomeController;
use App\Http\Controllers\AlreadyWhitelistedUnlockController;
use App\Http\Controllers\ApprovalNumberController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\AutomationHealthController;
use App\Http\Controllers\AutomationOperationsController;
use App\Http\Controllers\CashBook\CashBookApprovalController;
use App\Http\Controllers\CashBook\CashBookController;
use App\Http\Controllers\CashBook\CashBookHandoverController;
use App\Http\Controllers\CashBook\CashBookReceiptController;
use App\Http\Controllers\CashfreeWebhookLogController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\CommercialServiceRestorationController;
use App\Http\Controllers\CompanyHolidayController;
use App\Http\Controllers\ConversationWorkspaceController;
use App\Http\Controllers\Customer360\Customer360InvoiceController;
use App\Http\Controllers\Customer360Controller;
use App\Http\Controllers\Customer360ProductReviewController;
use App\Http\Controllers\CustomerOrderHistoryController;
use App\Http\Controllers\Dashboard\DashboardOemHandoffSessionController;
use App\Http\Controllers\DashboardActivityController;
use App\Http\Controllers\DashboardBatchTransactionSerialExportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardDeviceModelComponentController;
use App\Http\Controllers\DashboardHardwareController;
use App\Http\Controllers\DashboardLiveController;
use App\Http\Controllers\DashboardServiceCaseController;
use App\Http\Controllers\DashboardTeamActivityController;
use App\Http\Controllers\DashboardWorkspaceActionController;
use App\Http\Controllers\DashboardWorkspaceComponentController;
use App\Http\Controllers\DashboardWorkspaceDeviceModelController;
use App\Http\Controllers\DeviceModelAliasController;
use App\Http\Controllers\DeviceModelController;
use App\Http\Controllers\DriverManagement\RadiumBoxDriverManagementController;
use App\Http\Controllers\EmailInboxController;
use App\Http\Controllers\Finance\BankAccountController;
use App\Http\Controllers\Finance\BankLedgerController;
use App\Http\Controllers\Finance\CaMonthlyReportController;
use App\Http\Controllers\Finance\CashAccountController;
use App\Http\Controllers\Finance\CashLedgerController;
use App\Http\Controllers\Finance\CustomerLedgerController;
use App\Http\Controllers\Finance\CustomerPaymentController;
use App\Http\Controllers\Finance\DailyClosingController;
use App\Http\Controllers\Finance\DashboardController as FinanceDashboardController;
use App\Http\Controllers\Finance\DashboardDrilldownController as FinanceDashboardDrilldownController;
use App\Http\Controllers\Finance\ExpenseCategoryController;
use App\Http\Controllers\Finance\ExpenseController as FinanceExpenseController;
use App\Http\Controllers\Finance\GstComplianceController;
use App\Http\Controllers\Finance\HistoricalInvoiceController;
use App\Http\Controllers\Finance\LegacyCashController;
use App\Http\Controllers\Finance\PaymentMethodController;
use App\Http\Controllers\Finance\RadiumMoneyController;
use App\Http\Controllers\Finance\ReceivablesController;
use App\Http\Controllers\Finance\SettingsController as FinanceSettingsController;
use App\Http\Controllers\Finance\StatutoryInvoiceController;
use App\Http\Controllers\Finance\StatutoryInvoiceIssueController;
use App\Http\Controllers\Finance\StatutoryInvoicePaymentBackfillController;
use App\Http\Controllers\Finance\VendorPaymentController;
use App\Http\Controllers\GmailAdminActionsController;
use App\Http\Controllers\HardwareReviewFollowupController;
use App\Http\Controllers\HistoricalOrderController;
use App\Http\Controllers\Inbox\SecondaryContactLinkController;
use App\Http\Controllers\InboxReplyTranslateController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\IncomingEmailAdminController;
use App\Http\Controllers\IncomingEmailContentController;
use App\Http\Controllers\Inventory\AdjustmentController as InventoryAdjustmentController;
use App\Http\Controllers\Inventory\BranchController as InventoryBranchController;
use App\Http\Controllers\Inventory\HardwareFulfilmentBulkDocumentsController as InventoryHardwareFulfilmentBulkDocumentsController;
use App\Http\Controllers\Inventory\HardwareFulfilmentBulkDownloadController as InventoryHardwareFulfilmentBulkDownloadController;
use App\Http\Controllers\Inventory\HardwareFulfilmentConsolidatedManifestController as InventoryHardwareFulfilmentConsolidatedManifestController;
use App\Http\Controllers\Inventory\HardwareFulfilmentPostRtoController as InventoryHardwareFulfilmentPostRtoController;
use App\Http\Controllers\Inventory\HardwareFulfilmentCancelBeforePickupController as InventoryHardwareFulfilmentCancelBeforePickupController;
use App\Http\Controllers\Inventory\HardwareFulfilmentReturnSerialController as InventoryHardwareFulfilmentReturnSerialController;
use App\Http\Controllers\Inventory\HardwareFulfilmentSerialController as InventoryHardwareFulfilmentSerialController;
use App\Http\Controllers\Inventory\InterBranchTransferController;
use App\Http\Controllers\Inventory\MovementController as InventoryMovementController;
use App\Http\Controllers\Inventory\OpeningImportController as InventoryOpeningImportController;
use App\Http\Controllers\Inventory\ProductController as InventoryProductController;
use App\Http\Controllers\Inventory\ProductPackagingController as InventoryProductPackagingController;
use App\Http\Controllers\Inventory\ReservationController as InventoryReservationController;
use App\Http\Controllers\Inventory\SerialController as InventorySerialController;
use App\Http\Controllers\Inventory\StockController as InventoryStockController;
use App\Http\Controllers\Inventory\TransferController as InventoryTransferController;
use App\Http\Controllers\IraMemoryAdminController;
use App\Http\Controllers\IraOperationsBrainController;
use App\Http\Controllers\LeaveRequestAmendmentController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\MyPerformanceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPollController;
use App\Http\Controllers\Oem\StartekAcplController;
use App\Http\Controllers\OnlineReturnRefundAllocationController;
use App\Http\Controllers\OnlineReturnRefundAllocationOpmConversionController;
use App\Http\Controllers\OperationalSystemSettingsController;
use App\Http\Controllers\Operations\InboxPerformanceController;
use App\Http\Controllers\OperationsDashboardController;
use App\Http\Controllers\OperationsWorkspaceController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderDeviceModelController;
use App\Http\Controllers\OrderLegacyVerificationController;
use App\Http\Controllers\OrderSerialController;
use App\Http\Controllers\OrderTransactionController;
use App\Http\Controllers\PlatformDashboardController;
use App\Http\Controllers\Pos\CounterController as PosCounterController;
use App\Http\Controllers\Pos\CustomerLookupController as PosCustomerLookupController;
use App\Http\Controllers\Pos\PosSaleSerialExchangePdfController;
use App\Http\Controllers\Pos\PosSaleSerialSwapController;
use App\Http\Controllers\Pos\PosSaleShiprocketController;
use App\Http\Controllers\Pos\PosSaleStatutoryInvoiceController;
use App\Http\Controllers\Pos\SaleController as PosSaleController;
use App\Http\Controllers\Pos\UpiIntentController as PosUpiIntentController;
use App\Http\Controllers\Pos\UpiIntentQrController as PosUpiIntentQrController;
use App\Http\Controllers\Pos\UpiPaymentVerificationController as PosUpiPaymentVerificationController;
use App\Http\Controllers\PosReturnRefundRequestController;
use App\Http\Controllers\PresenceHeartbeatController;
use App\Http\Controllers\PreShipmentCancellationFinanceController;
use App\Http\Controllers\PreShipmentCancellationRequestController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Purchasing\GoodsReceiptController as PurchasingGoodsReceiptController;
use App\Http\Controllers\Purchasing\PurchaseOrderController as PurchasingPurchaseOrderController;
use App\Http\Controllers\Purchasing\PurchasePaymentController as PurchasingPurchasePaymentController;
use App\Http\Controllers\Purchasing\SupplierInvoiceController as PurchasingSupplierInvoiceController;
use App\Http\Controllers\Purchasing\VendorController as PurchasingVendorController;
use App\Http\Controllers\QuickServiceRequestController;
use App\Http\Controllers\RealtimeAdminActionsController;
use App\Http\Controllers\RealtimeConnectionStatusController;
use App\Http\Controllers\RefundRequestController;
use App\Http\Controllers\RemarkController;
use App\Http\Controllers\ReturnExchangeCaseCentralQueueController;
use App\Http\Controllers\ReturnExchangeCaseController;
use App\Http\Controllers\ReturnExchangeCaseOnlineRefundController;
use App\Http\Controllers\ReturnExchangeCaseSerialReplacementController;
use App\Http\Controllers\ReturnExchangeManagementController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Service\ServiceCategoryController;
use App\Http\Controllers\Service\ServiceItemController;
use App\Http\Controllers\ServiceCaseAssignmentController;
use App\Http\Controllers\ServiceCaseStatusController;
use App\Http\Controllers\ServicePos\CounterController as ServicePosCounterController;
use App\Http\Controllers\ServicePos\QuoteController as ServicePosQuoteController;
use App\Http\Controllers\ServicePos\SaleController as ServicePosSaleController;
use App\Http\Controllers\ServicePos\ServiceOrderController as ServicePosOrderController;
use App\Http\Controllers\SessionHumanActivityController;
use App\Http\Controllers\SessionStatusController;
use App\Http\Controllers\SettingProductController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SettingSourceController;
use App\Http\Controllers\SettingsSectionController;
use App\Http\Controllers\ShortLinkAdminController;
use App\Http\Controllers\ShortLinkRedirectController;
use App\Http\Controllers\StatutoryInvoiceProviderPdfController;
use App\Http\Controllers\SupportAppointmentController;
use App\Http\Controllers\SupportScheduleRedirectController;
use App\Http\Controllers\TeamAvailabilityController;
use App\Http\Controllers\TeamPerformanceController;
use App\Http\Controllers\TeamTelegramBroadcastController;
use App\Http\Controllers\TeamWorkScheduleController;
use App\Http\Controllers\TodoController;
use App\Http\Controllers\Upi\UpiPaymentRequestController;
use App\Http\Controllers\Upi\UpiPaymentRequestVerificationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserTelegramSettingsController;
use App\Http\Controllers\WhatsAppAutoReplyRuleController;
use App\Http\Controllers\WhatsAppCloudInboxController;
use App\Http\Controllers\Workforce\AutoLeaveExplanationController;
use App\Http\Controllers\Workforce\EmployeeSalaryController;
use App\Http\Controllers\Workforce\LateLoginUnblockController;
use App\Http\Controllers\Workforce\MonthlyAttendanceController;
use App\Http\Controllers\Workforce\PayrollController;
use App\Http\Controllers\Workforce\ShortAttendanceReviewController;
use App\Http\Controllers\Workforce\WorkforceMember360Controller;
use App\Http\Controllers\Workforce\WorkRecognitionController;
use App\Http\Controllers\Workforce360Controller;
use App\Http\Controllers\WorkspaceActionController;
use App\Http\Controllers\WorkspaceComponentController;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Route;

$shortLinkDomain = (string) config('short_links.domain', 'ra8.in');
Route::domain($shortLinkDomain)->group(function () {
    Route::get('/', [ShortLinkRedirectController::class, 'root'])
        ->name('short-links.root');
    Route::get('/{slug}', [ShortLinkRedirectController::class, 'show'])
        ->where('slug', '[A-Za-z0-9_-]+')
        ->name('short-links.redirect');
});
Route::domain('www.'.$shortLinkDomain)->group(function () {
    Route::get('/', [ShortLinkRedirectController::class, 'root']);
    Route::get('/{slug}', [ShortLinkRedirectController::class, 'show'])
        ->where('slug', '[A-Za-z0-9_-]+');
});

Route::redirect('/', '/dashboard');

Route::get('support/schedule/{token}', SupportScheduleRedirectController::class)
    ->name('support.schedule.track');

Route::middleware('signed')->group(function () {
    Route::get('support-appointments/{incident}/book', [SupportAppointmentController::class, 'create'])
        ->name('support-appointments.create');
    Route::post('support-appointments/{incident}', [SupportAppointmentController::class, 'store'])
        ->name('support-appointments.store');
    Route::get('support-appointments/{incident}/{appointment}/confirmation', [SupportAppointmentController::class, 'confirmation'])
        ->name('support-appointments.confirmation');
});

Route::get('/session/status', SessionStatusController::class)
    ->middleware(['session.probe', 'active'])
    ->name('session.status');

Route::post('/session/human-activity', SessionHumanActivityController::class)
    ->middleware(['auth', 'active'])
    ->name('session.human-activity');

Route::get('provider/statutory-invoice-pdf/{invoice}', StatutoryInvoiceProviderPdfController::class)
    ->middleware(['signed', 'throttle:30,1'])
    ->name('statutory-invoices.provider-pdf');

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('workforce/absence-explanation', [AutoLeaveExplanationController::class, 'show'])
        ->name('workforce.absence-explanation');
    Route::post('workforce/absence-explanation', [AutoLeaveExplanationController::class, 'store'])
        ->name('workforce.absence-explanation.store');

    Route::prefix('driver-management/radiumbox')
        ->name('driver-management.radiumbox.')
        ->middleware('permission:'.RolePermissionSeeder::PERMISSION_DRIVERS_MANAGE_RADIUMBOX)
        ->group(function () {
            Route::get('/', [RadiumBoxDriverManagementController::class, 'index'])->name('index');
            Route::post('/authorize-media', [RadiumBoxDriverManagementController::class, 'authorizeMedia'])->name('authorize-media');
            Route::post('/quarantine', [RadiumBoxDriverManagementController::class, 'store'])->name('store');
            Route::post('/complete-media', [RadiumBoxDriverManagementController::class, 'completeMediaQuarantine'])->name('complete-media');
            Route::post('/publish', [RadiumBoxDriverManagementController::class, 'publish'])->name('publish');
        });

    Route::post('/inbox/translate-reply', InboxReplyTranslateController::class)
        ->middleware('throttle:30,1')
        ->name('inbox.translate-reply');

    Route::get('/whatsapp-inbox', [WhatsAppCloudInboxController::class, 'index'])->name('whatsapp-cloud.inbox');
    Route::get('/whatsapp-inbox/threads/{waId}/messages', [WhatsAppCloudInboxController::class, 'messages'])
        ->name('whatsapp-cloud.threads.messages');
    Route::post('/whatsapp-inbox/threads/{waId}/reply', [WhatsAppCloudInboxController::class, 'reply'])
        ->middleware('throttle:30,1')
        ->name('whatsapp-cloud.threads.reply');
    Route::post('/whatsapp-inbox/threads/{waId}/media', [WhatsAppCloudInboxController::class, 'sendMedia'])
        ->middleware('throttle:20,1')
        ->name('whatsapp-cloud.threads.media');
    Route::post('/whatsapp-inbox/threads/{waId}/template', [WhatsAppCloudInboxController::class, 'sendTemplate'])
        ->middleware('throttle:20,1')
        ->name('whatsapp-cloud.threads.template');
    Route::post('/whatsapp-inbox/threads/{waId}/spam', [WhatsAppCloudInboxController::class, 'toggleSpam'])
        ->name('whatsapp-cloud.threads.spam');
    Route::post('/whatsapp-inbox/threads/{waId}/owner', [WhatsAppCloudInboxController::class, 'assignOwner'])
        ->name('whatsapp-cloud.threads.owner');
    Route::post('/whatsapp-inbox/threads/{waId}/note', [WhatsAppCloudInboxController::class, 'storeNote'])
        ->middleware('throttle:30,1')
        ->name('whatsapp-cloud.threads.note');
    Route::post('/whatsapp-inbox/threads/{waId}/archive', [WhatsAppCloudInboxController::class, 'archive'])
        ->name('whatsapp-cloud.threads.archive');
    Route::post('/whatsapp-inbox/threads/{waId}/unarchive', [WhatsAppCloudInboxController::class, 'unarchive'])
        ->name('whatsapp-cloud.threads.unarchive');
    Route::get('/whatsapp-inbox/media/{message}', [WhatsAppCloudInboxController::class, 'media'])
        ->whereNumber('message')
        ->name('whatsapp-cloud.media');
    Route::post('/whatsapp-inbox/contacts/{waId}/link', [SecondaryContactLinkController::class, 'linkWhatsApp'])
        ->middleware('throttle:30,1')
        ->name('whatsapp-cloud.contacts.link');
    Route::delete('/whatsapp-inbox/contacts/{waId}/link', [SecondaryContactLinkController::class, 'unlinkWhatsApp'])
        ->middleware('throttle:30,1')
        ->name('whatsapp-cloud.contacts.unlink');

    Route::middleware('permission:'.RolePermissionSeeder::PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE)
        ->prefix('whatsapp-inbox/auto-replies')
        ->name('whatsapp-cloud.auto-replies.')
        ->group(function () {
        Route::get('/', [WhatsAppAutoReplyRuleController::class, 'index'])->name('index');
        Route::post('/', [WhatsAppAutoReplyRuleController::class, 'store'])->name('store');
        Route::post('/test', [WhatsAppAutoReplyRuleController::class, 'test'])
            ->middleware('throttle:30,1')
            ->name('test');
        Route::put('/{rule}', [WhatsAppAutoReplyRuleController::class, 'update'])->name('update');
        Route::delete('/{rule}', [WhatsAppAutoReplyRuleController::class, 'destroy'])->name('destroy');
        Route::post('/{rule}/toggle-approval', [WhatsAppAutoReplyRuleController::class, 'toggleApproval'])->name('toggle-approval');
    });

    Route::get('/email-inbox', [EmailInboxController::class, 'index'])->name('email-inbox.index');
    Route::post('/email-inbox/contacts/link', [SecondaryContactLinkController::class, 'linkEmail'])
        ->middleware('throttle:30,1')
        ->name('email-inbox.contacts.link');
    Route::delete('/email-inbox/contacts/link', [SecondaryContactLinkController::class, 'unlinkEmail'])
        ->middleware('throttle:30,1')
        ->name('email-inbox.contacts.unlink');
    Route::post('/email-inbox/threads/{threadId}/notes', [EmailInboxController::class, 'note'])
        ->middleware('throttle:60,1')
        ->name('email-inbox.threads.notes');
    Route::post('/email-inbox/threads/{threadId}/owner', [EmailInboxController::class, 'assignOwner'])
        ->name('email-inbox.threads.owner');
    Route::post('/email-inbox/threads/{threadId}/bucket', [EmailInboxController::class, 'bucket'])
        ->name('email-inbox.threads.bucket');
    Route::post('/email-inbox/threads/{threadId}/archive', [EmailInboxController::class, 'archive'])
        ->name('email-inbox.threads.archive');
    Route::post('/email-inbox/threads/{threadId}/unarchive', [EmailInboxController::class, 'unarchive'])
        ->name('email-inbox.threads.unarchive');
    Route::post('/email-inbox/messages/{incomingEmailMessage}/reply-preview', [EmailInboxController::class, 'replyPreview'])
        ->middleware('throttle:60,1')
        ->name('email-inbox.messages.reply-preview');
    Route::post('/email-inbox/messages/{incomingEmailMessage}/reply', [EmailInboxController::class, 'reply'])
        ->middleware('throttle:30,1')
        ->name('email-inbox.messages.reply');
    Route::get('/email-inbox/messages/{incomingEmailMessage}/html', [EmailInboxController::class, 'messageHtml'])
        ->name('email-inbox.messages.html');
    Route::get('/email-inbox/messages/{incomingEmailMessage}/attachments/{attachment}', [EmailInboxController::class, 'downloadAttachment'])
        ->name('email-inbox.messages.attachments.download');
    Route::get('/email-inbox/live-signature', [EmailInboxController::class, 'liveSignature'])
        ->name('email-inbox.live-signature');
    Route::get('/email-inbox/zeptomail/{zeptomailOutboundEmail}/body', [EmailInboxController::class, 'zeptomailBody'])
        ->name('email-inbox.zeptomail.body');

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/live', [DashboardLiveController::class, 'refresh'])->name('dashboard.live');
    Route::get('/dashboard/live/counts', [DashboardLiveController::class, 'counts'])->name('dashboard.live.counts');
    Route::get('/dashboard/live/rows', [DashboardLiveController::class, 'rows'])->name('dashboard.live.rows');
    Route::get('/dashboard/live/hardware', [DashboardLiveController::class, 'hardware'])->name('dashboard.live.hardware');
    Route::get('/dashboard/hardware/rows', [DashboardHardwareController::class, 'rows'])
        ->middleware('hardware.rows.guard')
        ->name('dashboard.hardware.rows');
    Route::get('/dashboard/hardware/counts', [DashboardHardwareController::class, 'navCounts'])->name('dashboard.hardware.counts');
    Route::get('/dashboard/hardware/shiprocket-balance', [DashboardHardwareController::class, 'shiprocketBalance'])->name('dashboard.hardware.shiprocket-balance');
    Route::get('/dashboard/hardware/stuck-summary', [DashboardHardwareController::class, 'stuckSummary'])->name('dashboard.hardware.stuck-summary');
    Route::post('/dashboard/hardware/review/{fulfilment}/claim', [HardwareReviewFollowupController::class, 'claim'])
        ->name('dashboard.hardware.review.claim');
    Route::post('/dashboard/hardware/review/{fulfilment}/dismiss', [HardwareReviewFollowupController::class, 'dismiss'])
        ->name('dashboard.hardware.review.dismiss');
    Route::post('/dashboard/hardware/review/{fulfilment}/release', [HardwareReviewFollowupController::class, 'release'])
        ->name('dashboard.hardware.review.release');
    Route::post('/dashboard/hardware/review/{fulfilment}/reassign', [HardwareReviewFollowupController::class, 'reassign'])
        ->name('dashboard.hardware.review.reassign');
    Route::get('/dashboard/workspace', [OperationsWorkspaceController::class, 'show'])
        ->name('dashboard.workspace');
    Route::get('/dashboard/activity', [DashboardActivityController::class, 'refresh'])->name('dashboard.activity');
    Route::get('/dashboard/team-activity', [DashboardTeamActivityController::class, 'refresh'])->name('dashboard.team-activity');
    Route::post('/dashboard/realtime/connection-status', RealtimeConnectionStatusController::class)
        ->name('dashboard.realtime.connection-status');
    Route::get('/search', [SearchController::class, 'search'])->name('search.index');
    Route::get('/historical-orders/document', [HistoricalOrderController::class, 'showByDocument'])
        ->name('historical-orders.document');
    Route::get('/historical-orders/{histOrder}', [HistoricalOrderController::class, 'show'])
        ->whereNumber('histOrder')
        ->name('historical-orders.show');
    Route::get('dashboard/service-cases/search-rows', [DashboardServiceCaseController::class, 'searchRows'])
        ->name('dashboard.service-cases.search-rows');
    Route::get('dashboard/service-cases/more', [DashboardServiceCaseController::class, 'loadMore'])
        ->name('dashboard.service-cases.load-more');
    Route::get('dashboard/service-cases/{incident}/row', [DashboardServiceCaseController::class, 'row'])
        ->name('dashboard.service-cases.row');
    Route::get('dashboard/service-cases/{incident}/oem-handoff/recover', [DashboardOemHandoffSessionController::class, 'recover'])
        ->name('dashboard.service-cases.oem-handoff.recover');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions', [DashboardOemHandoffSessionController::class, 'store'])
        ->middleware('throttle:'.config('dashboard_oem_handoff.start_rate_limit_per_minute', 20).',1')
        ->name('dashboard.service-cases.oem-handoff.sessions.store');
    Route::get('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}', [DashboardOemHandoffSessionController::class, 'show'])
        ->name('dashboard.service-cases.oem-handoff.sessions.show');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}/draft', [DashboardOemHandoffSessionController::class, 'submitDraft'])
        ->name('dashboard.service-cases.oem-handoff.sessions.draft');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}/startek-renewal', [DashboardOemHandoffSessionController::class, 'recordStartekRenewal'])
        ->name('dashboard.service-cases.oem-handoff.sessions.startek-renewal');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}/review', [DashboardOemHandoffSessionController::class, 'review'])
        ->name('dashboard.service-cases.oem-handoff.sessions.review');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}/complete-assignment', [DashboardOemHandoffSessionController::class, 'completeAssignment'])
        ->name('dashboard.service-cases.oem-handoff.sessions.complete-assignment');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}/confirm', [DashboardOemHandoffSessionController::class, 'confirm'])
        ->name('dashboard.service-cases.oem-handoff.sessions.confirm');
    Route::post('dashboard/service-cases/{incident}/oem-handoff/sessions/{sessionPublicId}/reject', [DashboardOemHandoffSessionController::class, 'reject'])
        ->name('dashboard.service-cases.oem-handoff.sessions.reject');
    Route::prefix('oem/startek')->name('oem.startek.')->group(function (): void {
        Route::post('lookup', [StartekAcplController::class, 'lookup'])->name('lookup');
        Route::get('wallet', [StartekAcplController::class, 'wallet'])->name('wallet');
        Route::post('quote-preview', [StartekAcplController::class, 'quotePreview'])->name('quote-preview');
        Route::post('activate-preview', [StartekAcplController::class, 'activatePreview'])->name('activate-preview');
        Route::post('activate', [StartekAcplController::class, 'activate'])->name('activate');
        Route::post('renew-preview', [StartekAcplController::class, 'renewPreview'])->name('renew-preview');
        Route::post('renew', [StartekAcplController::class, 'renew'])->name('renew');
    });
    Route::get('dashboard/service-cases/{incident}/customer-360', [Customer360Controller::class, 'show'])
        ->name('dashboard.service-cases.customer-360');
    Route::patch('dashboard/service-cases/{incident}/conversation-workspace', [ConversationWorkspaceController::class, 'update'])
        ->name('dashboard.service-cases.conversation-workspace.update');
    Route::get('dashboard/orders/{order}/customer-360', [Customer360Controller::class, 'showForOrder'])
        ->name('dashboard.orders.customer-360');
    Route::post('dashboard/service-cases/{incident}/customer-360/radiumbox-sync', [Customer360Controller::class, 'radiumBoxSync'])
        ->name('dashboard.service-cases.customer-360.radiumbox-sync');
    Route::post('dashboard/service-cases/{incident}/customer-360/hardware-tracking-refresh', [Customer360Controller::class, 'hardwareTrackingRefresh'])
        ->middleware('throttle:'.config('hardware_shipment_tracking.on_demand_rate_limit_per_minute', 12).',1')
        ->name('dashboard.service-cases.customer-360.hardware-tracking-refresh');
    Route::post('dashboard/service-cases/{incident}/customer-360/hardware-tracking/email', [Customer360Controller::class, 'hardwareTrackingEmail'])
        ->name('dashboard.service-cases.customer-360.hardware-tracking.email');
    Route::post('dashboard/service-cases/{incident}/customer-360/hardware-tracking/whatsapp', [Customer360Controller::class, 'hardwareTrackingWhatsApp'])
        ->name('dashboard.service-cases.customer-360.hardware-tracking.whatsapp');
    Route::get('customer-360/orders/{orderCode}/review-links', [Customer360ProductReviewController::class, 'links'])
        ->where('orderCode', '[A-Za-z0-9\-]+')
        ->name('customer-360.orders.review-links');
    Route::post('customer-360/orders/{orderCode}/review-requests', [Customer360ProductReviewController::class, 'store'])
        ->where('orderCode', '[A-Za-z0-9\-]+')
        ->name('customer-360.orders.review-requests');
    Route::post('dashboard/service-cases/{incident}/customer-360/commercial-service-restore/{refund}', [CommercialServiceRestorationController::class, 'store'])
        ->middleware('permission:'.RolePermissionSeeder::PERMISSION_COMMERCIAL_SERVICE_RESTORE)
        ->name('dashboard.service-cases.customer-360.commercial-service-restore');
    Route::post('dashboard/service-cases/{incident}/customer-360/commercial-service-restore/{restoration}/revoke', [CommercialServiceRestorationController::class, 'revoke'])
        ->middleware('permission:'.RolePermissionSeeder::PERMISSION_COMMERCIAL_SERVICE_RESTORE)
        ->name('dashboard.service-cases.customer-360.commercial-service-restore.revoke');
    Route::get('dashboard/service-cases/{incident}/customer-360/device', [Customer360Controller::class, 'device'])
        ->name('dashboard.service-cases.customer-360.device');
    Route::get('dashboard/service-cases/{incident}/customer-360/timeline', [Customer360Controller::class, 'timeline'])
        ->name('dashboard.service-cases.customer-360.timeline');
    Route::get('dashboard/service-cases/{incident}/customer-360/wallet-ledger', [Customer360Controller::class, 'walletLedger'])
        ->name('dashboard.service-cases.customer-360.wallet-ledger');
    Route::get('dashboard/service-cases/{incident}/email-thread', [Customer360Controller::class, 'emailThread'])
        ->name('dashboard.service-cases.email-thread');
    Route::post('dashboard/service-cases/{incident}/email-thread/read', [Customer360Controller::class, 'markEmailThreadRead'])
        ->name('dashboard.service-cases.email-thread.read');
    Route::post('dashboard/service-cases/{incident}/email-thread/compose', [Customer360Controller::class, 'sendCaseEmail'])
        ->name('dashboard.service-cases.email-thread.compose');
    Route::get('dashboard/service-cases/{incident}/customer-360/ai-workbench', [Customer360Controller::class, 'aiWorkbench'])
        ->name('dashboard.service-cases.customer-360.ai-workbench');
    Route::get('dashboard/service-cases/{incident}/customer-360/executive-summary', [Customer360Controller::class, 'executiveSummary'])
        ->name('dashboard.service-cases.customer-360.executive-summary');
    Route::post('dashboard/service-cases/{incident}/customer-360/ai-workbench/audit', [Customer360Controller::class, 'auditWorkbench'])
        ->name('dashboard.service-cases.customer-360.ai-workbench.audit');
    Route::post('dashboard/service-cases/{incident}/customer-360/executive-summary/translate', [Customer360Controller::class, 'translateExecutiveSummary'])
        ->name('dashboard.service-cases.customer-360.executive-summary.translate');
    Route::get('dashboard/service-cases/{incident}/invoices/{invoice}/pdf', [Customer360InvoiceController::class, 'pdf'])
        ->name('dashboard.service-cases.customer-360.invoices.pdf');
    Route::get('dashboard/service-cases/{incident}/invoices/{invoice}/download', [Customer360InvoiceController::class, 'download'])
        ->name('dashboard.service-cases.customer-360.invoices.download');
    Route::post('dashboard/service-cases/{incident}/invoices/{invoice}/email', [Customer360InvoiceController::class, 'email'])
        ->name('dashboard.service-cases.customer-360.invoices.email');
    Route::post('dashboard/service-cases/{incident}/invoices/{invoice}/whatsapp', [Customer360InvoiceController::class, 'whatsapp'])
        ->name('dashboard.service-cases.customer-360.invoices.whatsapp');
    Route::get('dashboard/incoming-email-messages/{incomingEmailMessage}/content', [IncomingEmailContentController::class, 'show'])
        ->name('dashboard.incoming-email-messages.content');
    Route::get('dashboard/incoming-email-messages/{incomingEmailMessage}/reply-context', [IncomingEmailContentController::class, 'replyContext'])
        ->name('dashboard.incoming-email-messages.reply-context');
    Route::post('dashboard/incoming-email-messages/{incomingEmailMessage}/reply-preview', [IncomingEmailContentController::class, 'replyPreview'])
        ->name('dashboard.incoming-email-messages.reply-preview');
    Route::post('dashboard/incoming-email-messages/{incomingEmailMessage}/reply', [IncomingEmailContentController::class, 'reply'])
        ->name('dashboard.incoming-email-messages.reply');
    Route::get('dashboard/incoming-email-messages/{incomingEmailMessage}/attachments/{attachment}', [IncomingEmailContentController::class, 'downloadAttachment'])
        ->name('dashboard.incoming-email-messages.attachments.download');
    Route::post('dashboard/transactions/bulk', [OrderTransactionController::class, 'bulkStore'])
        ->name('dashboard.transactions.bulk');
    Route::get('dashboard/components/batch-transaction', [DashboardWorkspaceComponentController::class, 'batchTransaction'])
        ->name('dashboard.components.batch-transaction');
    Route::get('dashboard/components/batch-transaction/serial-export', DashboardBatchTransactionSerialExportController::class)
        ->name('dashboard.components.batch-transaction.serial-export');
    Route::post('dashboard/workspace/batch-transaction', [DashboardWorkspaceActionController::class, 'batchTransaction'])
        ->name('dashboard.workspace.batch-transaction');
    Route::get('dashboard/components/batch-device-model', [DashboardDeviceModelComponentController::class, 'batchAssign'])
        ->name('dashboard.components.batch-device-model');
    Route::post('dashboard/workspace/batch-device-model', [DashboardWorkspaceDeviceModelController::class, 'batchAssign'])
        ->name('dashboard.workspace.batch-device-model');
    Route::post('service-requests/intake/search', [QuickServiceRequestController::class, 'search'])
        ->name('service-requests.intake.search');
    Route::get('customer-order-history', [CustomerOrderHistoryController::class, 'show'])
        ->name('customer-order-history.show');
    Route::post('service-requests/quick', [QuickServiceRequestController::class, 'store'])
        ->name('service-requests.quick.store');
    Route::get('orders/lookup', [OrderController::class, 'lookup'])->name('orders.lookup');
    Route::get('orders/{order}/service-cases/create', [OrderController::class, 'createServiceCase'])
        ->name('orders.service-cases.create');
    Route::post('orders/{order}/service-cases', [OrderController::class, 'storeServiceCase'])
        ->name('orders.service-cases.store');
    Route::post('orders/{order}/transaction', [OrderTransactionController::class, 'store'])->name('orders.transaction.store');
    Route::patch('orders/{order}/transaction/correct', [OrderTransactionController::class, 'correct'])
        ->name('orders.transaction.correct');
    Route::post('orders/{order}/legacy-verification', [OrderLegacyVerificationController::class, 'store'])
        ->name('orders.legacy-verification.store');
    Route::delete('orders/{order}/transaction', [OrderTransactionController::class, 'destroy'])->name('orders.transaction.destroy');
    Route::post('orders/{order}/serial', [OrderSerialController::class, 'store'])->name('orders.serial.store');
    Route::post('orders/{order}/device-model', [OrderDeviceModelController::class, 'store'])->name('orders.device-model.store');
    Route::resource('orders', OrderController::class);
    Route::resource('incidents', IncidentController::class);
    Route::patch('incidents/{incident}/assignment', [ServiceCaseAssignmentController::class, 'update'])
        ->name('incidents.assignment.update');
    Route::post('incidents/{incident}/aw-unlock', [AlreadyWhitelistedUnlockController::class, 'store'])
        ->name('incidents.aw-unlock');
    Route::patch('incidents/{incident}/status', [ServiceCaseStatusController::class, 'update'])
        ->name('incidents.status.update');
    Route::get('incidents/{incident}/components/{component}', [WorkspaceComponentController::class, 'show'])
        ->name('incidents.components.show');
    Route::patch('incidents/{incident}/workspace/action', [WorkspaceActionController::class, 'action'])
        ->name('incidents.workspace.action');
    Route::patch('incidents/{incident}/workspace/assign', [WorkspaceActionController::class, 'assign'])
        ->name('incidents.workspace.assign');
    Route::post('incidents/{incident}/workspace/remark', [WorkspaceActionController::class, 'remark'])
        ->name('incidents.workspace.remark');
    Route::post('incidents/{incident}/workspace/request-serial', [WorkspaceActionController::class, 'requestSerial'])
        ->name('incidents.workspace.request-serial');
    Route::post('incidents/{incident}/workspace/request-correct-serial', [WorkspaceActionController::class, 'requestCorrectSerial'])
        ->name('incidents.workspace.request-correct-serial');
    Route::post('incidents/{incident}/workspace/customer-not-responding', [WorkspaceActionController::class, 'customerNotResponding'])
        ->name('incidents.workspace.customer-not-responding');
    Route::post('incidents/{incident}/workspace/communication-actions/{key}', [WorkspaceActionController::class, 'communicationAction'])
        ->name('incidents.workspace.communication-action');
    Route::patch('incidents/{incident}/workspace/link-order', [WorkspaceActionController::class, 'linkOrder'])
        ->name('incidents.workspace.link-order');
    Route::post('incidents/{incident}/workspace/refund-request', [WorkspaceActionController::class, 'refundRequest'])
        ->name('incidents.workspace.refund-request');
    Route::patch('incidents/{incident}/workspace/correct-customer-details', [WorkspaceActionController::class, 'correctCustomerDetails'])
        ->name('incidents.workspace.correct-customer-details');
    Route::patch('incidents/{incident}/workspace/correct-serial-number', [WorkspaceActionController::class, 'correctSerialNumber'])
        ->name('incidents.workspace.correct-serial-number');
    Route::post('incidents/{incident}/workspace/correct-serial-number/validate', [WorkspaceActionController::class, 'validateCorrectSerialNumber'])
        ->name('incidents.workspace.correct-serial-number.validate');
    Route::patch('incidents/{incident}/workspace/correct-device-model', [WorkspaceActionController::class, 'correctDeviceModel'])
        ->name('incidents.workspace.correct-device-model');
    Route::patch('incidents/{incident}/workspace/correct-device-identity', [WorkspaceActionController::class, 'correctDeviceIdentity'])
        ->name('incidents.workspace.correct-device-identity');
    Route::post('incidents/{incident}/workspace/correct-device-identity/validate', [WorkspaceActionController::class, 'validateCorrectDeviceIdentity'])
        ->name('incidents.workspace.correct-device-identity.validate');
    Route::patch('incidents/{incident}/workspace/resolve', [WorkspaceActionController::class, 'resolve'])
        ->name('incidents.workspace.resolve');
    Route::patch('incidents/{incident}/workspace/close', [WorkspaceActionController::class, 'close'])
        ->name('incidents.workspace.close');

    Route::post('remarks', [RemarkController::class, 'store'])->name('remarks.store');
    Route::delete('remarks/{remark}', [RemarkController::class, 'destroy'])->name('remarks.destroy');

    Route::get('refunds/incidents/lookup', [RefundRequestController::class, 'lookupIncidents'])
        ->name('refunds.incidents.lookup');
    Route::get('refunds/calculation-preview', [RefundRequestController::class, 'calculationPreview'])
        ->name('refunds.calculation-preview');
    Route::post('refunds/{refund}/approve', [RefundRequestController::class, 'approve'])->name('refunds.approve');
    Route::post('refunds/{refund}/reject', [RefundRequestController::class, 'reject'])->name('refunds.reject');
    // GET only returns the operator to the refund page. It must not complete a refund.
    Route::get('refunds/{refund}/complete', [RefundRequestController::class, 'redirectBrowserCompletion'])
        ->name('refunds.complete.browser');
    Route::post('refunds/{refund}/complete', [RefundRequestController::class, 'complete'])->name('refunds.complete');
    Route::post('refunds/{refund}/revoke', [RefundRequestController::class, 'revoke'])->name('refunds.revoke');
    Route::post('refunds/{refund}/reroute-execution-method', [RefundRequestController::class, 'rerouteExecutionMethod'])
        ->name('refunds.reroute-execution-method');
    Route::resource('refunds', RefundRequestController::class)->except(['edit', 'update']);

    // Pre-shipment cancellation routes (P-27-08 blocker_reason storage; hardware dashboard JSON).
    Route::middleware(['preship_cancellation.enabled'])->group(function (): void {
        Route::get('pre-shipment-cancellations/central-queue', [PreShipmentCancellationFinanceController::class, 'index'])
            ->name('pre-shipment-cancellations.central-queue');
        Route::post('pre-shipment-cancellations/{pre_shipment_cancellation}/finance-approve', [PreShipmentCancellationFinanceController::class, 'approve'])
            ->name('pre-shipment-cancellations.finance-approve');
        Route::post('pre-shipment-cancellations/{pre_shipment_cancellation}/finance-reject', [PreShipmentCancellationFinanceController::class, 'reject'])
            ->name('pre-shipment-cancellations.finance-reject');
        Route::post('pre-shipment-cancellations/{pre_shipment_cancellation}/link-refund', [PreShipmentCancellationFinanceController::class, 'linkRefund'])
            ->name('pre-shipment-cancellations.link-refund');
        Route::post('pre-shipment-cancellations/{pre_shipment_cancellation}/retry-incident', [PreShipmentCancellationFinanceController::class, 'dispatchIncidentRetry'])
            ->name('pre-shipment-cancellations.retry-incident');
        Route::get('orders/{order}/pre-shipment-cancellations/create', [PreShipmentCancellationRequestController::class, 'create'])
            ->name('orders.pre-shipment-cancellations.create');
        Route::get('orders/{order}/pre-shipment-cancellations/preflight', [PreShipmentCancellationRequestController::class, 'preflight'])
            ->name('orders.pre-shipment-cancellations.preflight');
        Route::post('orders/{order}/pre-shipment-cancellations', [PreShipmentCancellationRequestController::class, 'store'])
            ->name('orders.pre-shipment-cancellations.store');
        Route::get('pre-shipment-cancellations/{pre_shipment_cancellation}', [PreShipmentCancellationRequestController::class, 'show'])
            ->name('pre-shipment-cancellations.show');
    });

    Route::get('return-cases/central-queue', [ReturnExchangeCaseCentralQueueController::class, 'index'])
        ->name('return-cases.central-queue');
    Route::post('return-cases/{return_case}/pos-refund-request', [PosReturnRefundRequestController::class, 'store'])
        ->name('return-cases.pos-refund-request.store');
    Route::post('return-cases/{return_case}/online-refund-request', [ReturnExchangeCaseOnlineRefundController::class, 'store'])
        ->name('return-cases.online-refund-request.store');
    Route::post('return-cases/{return_case}/serial-replacement', [ReturnExchangeCaseSerialReplacementController::class, 'store'])
        ->name('return-cases.serial-replacement.store');
    Route::post('return-cases/{return_case}/online-refund-allocation', [OnlineReturnRefundAllocationController::class, 'store'])
        ->name('return-cases.online-refund-allocation.store');
    Route::post('online-return-refund-allocations/{online_return_refund_allocation}/review', [OnlineReturnRefundAllocationController::class, 'review'])
        ->name('online-return-refund-allocations.review');
    Route::post('online-return-refund-allocation-lines/{line}/execute', [OnlineReturnRefundAllocationController::class, 'executeLine'])
        ->name('online-return-refund-allocation-lines.execute');
    Route::post('online-return-refund-allocation-lines/{line}/opm-conversions', [OnlineReturnRefundAllocationOpmConversionController::class, 'store'])
        ->name('online-return-refund-allocation-lines.opm-conversions.store');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/approve', [OnlineReturnRefundAllocationOpmConversionController::class, 'approve'])
        ->name('online-return-refund-allocation-opm-conversions.approve');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/reject', [OnlineReturnRefundAllocationOpmConversionController::class, 'reject'])
        ->name('online-return-refund-allocation-opm-conversions.reject');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/record-payout', [OnlineReturnRefundAllocationOpmConversionController::class, 'recordPayout'])
        ->name('online-return-refund-allocation-opm-conversions.record-payout');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/verify-finalize', [OnlineReturnRefundAllocationOpmConversionController::class, 'verifyAndFinalize'])
        ->name('online-return-refund-allocation-opm-conversions.verify-finalize');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/release', [OnlineReturnRefundAllocationOpmConversionController::class, 'release'])
        ->name('online-return-refund-allocation-opm-conversions.release');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/reconcile-reservation', [OnlineReturnRefundAllocationOpmConversionController::class, 'reconcileReservation'])
        ->name('online-return-refund-allocation-opm-conversions.reconcile-reservation');
    Route::post('online-return-refund-allocation-opm-conversions/{conversion}/reconcile-finalization', [OnlineReturnRefundAllocationOpmConversionController::class, 'reconcileFinalization'])
        ->name('online-return-refund-allocation-opm-conversions.reconcile-finalization');
    Route::post('pos-return-refund-requests/{pos_return_refund_request}/review', [PosReturnRefundRequestController::class, 'review'])
        ->name('pos-return-refund-requests.review');
    Route::post('return-cases/{return_case}/receive', [ReturnExchangeCaseController::class, 'receive'])
        ->name('return-cases.receive');
    Route::post('return-cases/{return_case}/receipts/{receipt}/inspect', [ReturnExchangeCaseController::class, 'inspect'])
        ->name('return-cases.receipts.inspect');
    Route::resource('return-cases', ReturnExchangeCaseController::class)->only(['index', 'create', 'store', 'show']);

    Route::prefix('return-exchange-management')->name('return-exchange-management.')->group(function (): void {
        Route::get('/', [ReturnExchangeManagementController::class, 'index'])->name('index');
        Route::get('/create', [ReturnExchangeManagementController::class, 'create'])->name('create');
        Route::post('/', [ReturnExchangeManagementController::class, 'store'])->name('store');
        Route::get('/demo/pos-6754', [ReturnExchangeManagementController::class, 'demoPos6754'])->name('demo.pos-6754');
        Route::get('/pos-sale-lookup', [ReturnExchangeManagementController::class, 'lookupPosSale'])->name('pos-sale-lookup');
        Route::get('/cases/{return_case}', [ReturnExchangeManagementController::class, 'show'])->name('show');
        Route::post('/cases/{return_case}/planned-replacement', [ReturnExchangeManagementController::class, 'planReplacement'])
            ->name('planned-replacement');
        Route::post('/cases/{return_case}/approvals', [ReturnExchangeManagementController::class, 'recordApproval'])
            ->name('approvals.store');
        Route::post('/cases/{return_case}/complete', [ReturnExchangeManagementController::class, 'attemptCompletion'])
            ->name('complete');
    });

    Route::prefix('cash-book')->name('cash-book.')->group(function () {
        Route::get('/', [CashBookController::class, 'index'])->name('index');
        Route::get('/create', [CashBookController::class, 'create'])->name('create');
        Route::post('/', [CashBookController::class, 'store'])->name('store');
        Route::get('/handover/create', [CashBookHandoverController::class, 'create'])->name('handover.create');
        Route::post('/handover', [CashBookHandoverController::class, 'store'])->name('handover.store');
        Route::post('/handovers/{cashBookHandover}/confirm', [CashBookHandoverController::class, 'confirm'])->name('handovers.confirm');
        Route::post('/handovers/{cashBookHandover}/reject', [CashBookHandoverController::class, 'reject'])->name('handovers.reject');
        Route::post('/entries/{cashBookEntry}/approve', [CashBookApprovalController::class, 'approve'])->name('entries.approve');
        Route::post('/entries/{cashBookEntry}/reject', [CashBookApprovalController::class, 'reject'])->name('entries.reject');
        Route::get('/historical/create', [CashBookController::class, 'historicalCreate'])->name('historical.create');
        Route::post('/historical', [CashBookController::class, 'historicalStore'])->name('historical.store');
        Route::get('/{cashBookEntry}/receipt', [CashBookReceiptController::class, 'show'])->name('receipt');
        Route::get('/{cashBookEntry}/edit-warning', [CashBookController::class, 'editWarning'])->name('edit-warning');
        Route::post('/{cashBookEntry}/edit-acknowledge', [CashBookController::class, 'acknowledgeEdit'])->name('edit-acknowledge');
        Route::get('/{cashBookEntry}/edit', [CashBookController::class, 'edit'])->name('edit');
        Route::put('/{cashBookEntry}', [CashBookController::class, 'update'])->name('update');
        Route::get('/{cashBookEntry}/delete-warning', [CashBookController::class, 'deleteWarning'])->name('delete-warning');
        Route::delete('/{cashBookEntry}', [CashBookController::class, 'destroy'])->name('destroy');
    });

    Route::get('approvals/{approval}/incidents/lookup', [ApprovalNumberController::class, 'lookupIncidents'])
        ->name('approvals.incidents.lookup');
    Route::post('approvals/{approval}/incidents', [ApprovalNumberController::class, 'linkIncidents'])
        ->name('approvals.incidents.link');
    Route::delete('approvals/{approval}/incidents/{incident}', [ApprovalNumberController::class, 'unlinkIncident'])
        ->name('approvals.incidents.unlink');
    Route::resource('approvals', ApprovalNumberController::class)->except(['edit', 'update']);

    Route::resource('audit-logs', AuditLogController::class)
        ->only(['index', 'show'])
        ->parameters(['audit-logs' => 'auditLog']);

    Route::get('/admin/automation', [AutomationOperationsController::class, 'index'])
        ->name('admin.automation.index');

    Route::get('/admin/operations/automation-health', [AutomationHealthController::class, 'index'])
        ->name('admin.operations.automation-health');
    Route::get('/admin/operations/automation-health/executions/{execution}', [AutomationHealthController::class, 'show'])
        ->name('admin.operations.automation-health.executions.show');

    Route::get('/admin/platform', [PlatformDashboardController::class, 'index'])
        ->name('admin.platform.index');
    Route::get('/admin/platform/cards/{card}', [PlatformDashboardController::class, 'showCard'])
        ->name('admin.platform.cards.show');
    Route::get('/admin/platform/zones/{zone}', [PlatformDashboardController::class, 'zone'])
        ->name('admin.platform.zones.show');
    Route::get('/admin/platform/zones/{zone}/expand/{item}', [PlatformDashboardController::class, 'expand'])
        ->name('admin.platform.zones.expand');

    Route::get('/operations/inbox-performance', [InboxPerformanceController::class, 'index'])
        ->name('operations.inbox-performance');

    Route::get('/admin/operations', [OperationsDashboardController::class, 'index'])
        ->name('admin.operations.index');
    Route::get('/admin/operations/live', [OperationsDashboardController::class, 'live'])
        ->name('admin.operations.live');
    Route::post('/admin/operations/ira/feedback', [IraOperationsBrainController::class, 'feedback'])
        ->name('admin.operations.ira.feedback');
    Route::post('/admin/operations/radiumbox/batch-recover', [OperationsDashboardController::class, 'batchRecoverRadiumBox'])
        ->name('admin.operations.radiumbox.batch-recover');
    Route::post('/admin/operations/telegram/broadcast', [TeamTelegramBroadcastController::class, 'store'])
        ->name('admin.operations.telegram.broadcast');

    Route::resource('leave-requests', LeaveRequestController::class)
        ->except(['destroy'])
        ->parameters(['leave-requests' => 'leaveRequest']);
    Route::post('leave-requests/{leaveRequest}/approve', [LeaveRequestController::class, 'approve'])
        ->name('leave-requests.approve');
    Route::post('leave-requests/{leaveRequest}/reject', [LeaveRequestController::class, 'reject'])
        ->name('leave-requests.reject');
    Route::post('leave-requests/{leaveRequest}/amendments', [LeaveRequestAmendmentController::class, 'store'])
        ->name('leave-requests.amendments.store');
    Route::post('leave-requests/{leaveRequest}/manage-update', [LeaveRequestController::class, 'manageUpdate'])
        ->name('leave-requests.manage-update');
    Route::post('leave-requests/{leaveRequest}/manage-cancel', [LeaveRequestController::class, 'manageCancel'])
        ->name('leave-requests.manage-cancel');
    Route::post('leave-request-amendments/{amendment}/approve', [LeaveRequestAmendmentController::class, 'approve'])
        ->name('leave-request-amendments.approve');
    Route::post('leave-request-amendments/{amendment}/reject', [LeaveRequestAmendmentController::class, 'reject'])
        ->name('leave-request-amendments.reject');

    Route::resource('todos', TodoController::class);
    Route::post('todos/{todo}/start', [TodoController::class, 'start'])->name('todos.start');
    Route::post('todos/{todo}/snooze', [TodoController::class, 'snooze'])->name('todos.snooze');
    Route::post('todos/{todo}/nudge', [TodoController::class, 'nudge'])->name('todos.nudge');
    Route::post('todos/{todo}/complete', [TodoController::class, 'complete'])->name('todos.complete');
    Route::post('todos/{todo}/reopen', [TodoController::class, 'reopen'])->name('todos.reopen');
    Route::post('todos/{todo}/cancel', [TodoController::class, 'cancel'])->name('todos.cancel');
    Route::post('todos/{todo}/assign', [TodoController::class, 'assign'])->name('todos.assign');

    Route::prefix('admin/workforce')->name('admin.workforce.')->group(function () {
        Route::get('holidays', [CompanyHolidayController::class, 'index'])->name('holidays.index');
        Route::post('holidays', [CompanyHolidayController::class, 'store'])->name('holidays.store');
        Route::delete('holidays/{holiday}', [CompanyHolidayController::class, 'destroy'])->name('holidays.destroy');
        Route::get('performance', [TeamPerformanceController::class, 'index'])->name('performance.index');
    });

    Route::prefix('workforce-management')->name('workforce-management.')->group(function () {
        Route::redirect('/', '/workforce-management/attendance');
        Route::get('attendance', [MonthlyAttendanceController::class, 'index'])->name('attendance.index');
        Route::post('attendance/auto-leave-present', [MonthlyAttendanceController::class, 'markAutoLeavePresent'])->name('attendance.auto-leave-present');
        Route::post('attendance/payroll-lock', [MonthlyAttendanceController::class, 'lock'])->name('attendance.payroll-lock');
        Route::post('attendance/payroll-unlock', [MonthlyAttendanceController::class, 'unlock'])->name('attendance.payroll-unlock');
        Route::get('payroll', [PayrollController::class, 'index'])->name('payroll.index');
        Route::post('payroll/finalize', [PayrollController::class, 'finalize'])->name('payroll.finalize');
        Route::get('payroll/members/{user}', [PayrollController::class, 'show'])->name('payroll.show');
        Route::get('salaries', [EmployeeSalaryController::class, 'index'])->name('salaries.index');
        Route::post('salaries', [EmployeeSalaryController::class, 'store'])->name('salaries.store');
        Route::post('salaries/{salary}/revisions', [EmployeeSalaryController::class, 'revise'])->name('salaries.revise');
        Route::get('recognition', [WorkRecognitionController::class, 'index'])->name('recognition.index');
        Route::post('recognition/scan', [WorkRecognitionController::class, 'scan'])->name('recognition.scan');
        Route::get('recognition/{review}', [WorkRecognitionController::class, 'show'])->name('recognition.show');
        Route::post('recognition/{review}/decide', [WorkRecognitionController::class, 'decide'])->name('recognition.decide');
        Route::post('recognition/{review}/refresh', [WorkRecognitionController::class, 'refresh'])->name('recognition.refresh');
        Route::get('late-login-blocks', [LateLoginUnblockController::class, 'index'])->name('late-login-blocks.index');
        Route::post('late-login-blocks/{lateLoginUnblock}/unblock', [LateLoginUnblockController::class, 'unblock'])->name('late-login-blocks.unblock');
        Route::get('short-attendance', [ShortAttendanceReviewController::class, 'index'])->name('short-attendance.index');
        Route::get('short-attendance/{review}', [ShortAttendanceReviewController::class, 'show'])->name('short-attendance.show');
        Route::post('short-attendance/{review}/decide', [ShortAttendanceReviewController::class, 'decide'])->name('short-attendance.decide');
        Route::get('members/{user}', [WorkforceMember360Controller::class, 'show'])->name('members.show');
    });

    Route::prefix('finance')->name('finance.')->group(function () {
        Route::redirect('/', '/finance/dashboard');
        Route::get('dashboard', FinanceDashboardController::class)->name('dashboard');
        Route::get('dashboard/drilldown/cash-drawer', [FinanceDashboardDrilldownController::class, 'cashDrawer'])
            ->name('dashboard.drilldown.cash-drawer');
        Route::get('dashboard/drilldown/today-collection', [FinanceDashboardDrilldownController::class, 'todayCollection'])
            ->name('dashboard.drilldown.today-collection');
        Route::get('dashboard/drilldown/today-expense', [FinanceDashboardDrilldownController::class, 'todayExpense'])
            ->name('dashboard.drilldown.today-expense');
        Route::get('payments', [CustomerPaymentController::class, 'index'])->name('payments.index');
        Route::post('payments', [CustomerPaymentController::class, 'store'])->name('payments.store');
        Route::post('payments/lump-sum', [CustomerPaymentController::class, 'storeLumpSum'])->name('payments.lump-sum');
        Route::post('payments/apply-advance', [CustomerPaymentController::class, 'applyAdvance'])->name('payments.apply-advance');
        Route::get('customer-ledger/export', [CustomerLedgerController::class, 'export'])->name('customer-ledger.export');
        Route::get('customer-ledger', [CustomerLedgerController::class, 'index'])->name('customer-ledger.index');
        Route::get('radium-money', [RadiumMoneyController::class, 'index'])->name('radium-money.index');
        Route::post('radium-money/requests', [RadiumMoneyController::class, 'store'])->name('radium-money.requests.store');
        Route::post('radium-money/requests/{manualCreditRequest}/approve', [RadiumMoneyController::class, 'approve'])->name('radium-money.requests.approve');
        Route::post('radium-money/requests/{manualCreditRequest}/reject', [RadiumMoneyController::class, 'reject'])->name('radium-money.requests.reject');
        Route::get('receivables', [ReceivablesController::class, 'index'])->name('receivables.index');
        Route::get('gst-compliance', [GstComplianceController::class, 'index'])->name('gst-compliance.index');
        Route::post('gst-compliance/otp', [GstComplianceController::class, 'requestOtp'])->name('gst-compliance.otp');
        Route::post('gst-compliance/otp/verify', [GstComplianceController::class, 'verifyOtp'])->name('gst-compliance.otp.verify');
        Route::get('gst-compliance/notices', [GstComplianceController::class, 'notices'])->name('gst-compliance.notices');
        Route::get('gst-compliance/notices/{refId}', [GstComplianceController::class, 'notice'])
            ->where('refId', '[A-Za-z0-9_-]{1,64}')
            ->name('gst-compliance.notices.show');
        Route::get('gst-compliance/balances', [GstComplianceController::class, 'balances'])->name('gst-compliance.balances');
        Route::get('gst-compliance/gstr2b', [GstComplianceController::class, 'gstr2b'])->name('gst-compliance.gstr2b');
        Route::get('expenses', [FinanceExpenseController::class, 'index'])->name('expenses.index');
        Route::get('expenses/create', [FinanceExpenseController::class, 'create'])->name('expenses.create');
        Route::post('expenses', [FinanceExpenseController::class, 'store'])->name('expenses.store');
        Route::get('expenses/{expense}', [FinanceExpenseController::class, 'show'])->name('expenses.show');
        Route::get('expenses/{expense}/edit', [FinanceExpenseController::class, 'edit'])->name('expenses.edit');
        Route::put('expenses/{expense}', [FinanceExpenseController::class, 'update'])->name('expenses.update');
        Route::post('expenses/{expense}/post', [FinanceExpenseController::class, 'post'])->name('expenses.post');
        Route::get('cash', [CashLedgerController::class, 'index'])->name('cash.index');
        Route::get('legacy-cash', [LegacyCashController::class, 'index'])->name('legacy-cash.index');
        Route::get('closings', [DailyClosingController::class, 'index'])->name('closings.index');
        Route::post('closings', [DailyClosingController::class, 'store'])->name('closings.store');
        Route::get('bank', [BankLedgerController::class, 'index'])->name('bank.index');
        Route::get('vendor-payments', [VendorPaymentController::class, 'index'])->name('vendor-payments.index');
        Route::get('invoices/pending', [StatutoryInvoiceIssueController::class, 'pending'])->name('invoices.pending');
        Route::get('invoices/historical/{invoice}/print', [HistoricalInvoiceController::class, 'print'])->name('invoices.historical.print');
        Route::match(['get', 'post'], 'invoices/historical', [HistoricalInvoiceController::class, 'index'])->name('invoices.historical');
        Route::get('reports/ca-monthly/export.xlsx', [CaMonthlyReportController::class, 'exportXlsx'])->name('reports.ca-monthly.export.xlsx');
        Route::get('reports/ca-monthly/export.csv', [CaMonthlyReportController::class, 'exportCsv'])->name('reports.ca-monthly.export.csv');
        Route::post('reports/ca-monthly/exports', [CaMonthlyReportController::class, 'queueExport'])->name('reports.ca-monthly.exports.store');
        Route::get('reports/ca-monthly/exports/{export}', [CaMonthlyReportController::class, 'showExport'])->name('reports.ca-monthly.exports.show');
        Route::get('reports/ca-monthly/exports/{export}/download', [CaMonthlyReportController::class, 'downloadExport'])->name('reports.ca-monthly.exports.download');
        Route::get('reports/ca-monthly/exports/{export}/download/signed', [CaMonthlyReportController::class, 'downloadExportSigned'])
            ->withoutMiddleware(['auth', 'active'])
            ->name('reports.ca-monthly.exports.download.signed');
        Route::post('reports/ca-monthly/exports/{export}/email', [CaMonthlyReportController::class, 'emailExport'])->name('reports.ca-monthly.exports.email');
        Route::get('reports/ca-monthly/preflight', [CaMonthlyReportController::class, 'preflight'])->name('reports.ca-monthly.preflight');
        Route::get('reports/ca-monthly/download-history', [CaMonthlyReportController::class, 'downloadHistory'])->name('reports.ca-monthly.download-history');
        Route::get('reports/ca-monthly', [CaMonthlyReportController::class, 'index'])->name('reports.ca-monthly.index');
        Route::get('invoices/export', [StatutoryInvoiceController::class, 'export'])->name('invoices.export');
        Route::get('invoices/commerce-orders/{order}', [StatutoryInvoiceIssueController::class, 'show'])->name('invoices.commerce-orders.show');
        Route::post('invoices/commerce-orders/{order}/issue', [StatutoryInvoiceIssueController::class, 'issue'])->name('invoices.commerce-orders.issue');
        Route::post('invoices/sales/{sale}/issue', [StatutoryInvoiceIssueController::class, 'issuePos'])->name('invoices.sales.issue');
        Route::post('invoices/service-orders/{serviceOrder}/issue', [StatutoryInvoiceIssueController::class, 'issueServiceOrder'])->name('invoices.service-orders.issue');
        Route::get('invoices', [StatutoryInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/{invoice}/pdf', [StatutoryInvoiceController::class, 'download'])->name('invoices.pdf');
        Route::post('invoices/{invoice}/reevaluate-einvoice', [StatutoryInvoiceController::class, 'reevaluateEinvoice'])->name('invoices.reevaluate-einvoice');
        Route::post('invoices/{invoice}/cancel', [StatutoryInvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::post('invoices/{invoice}/payment-backfill', [StatutoryInvoicePaymentBackfillController::class, 'store'])->name('invoices.payment-backfill');
        Route::get('invoices/{invoice}', [StatutoryInvoiceController::class, 'show'])->name('invoices.show');

        Route::prefix('settings')->name('settings.')->group(function () {
            Route::redirect('/', '/finance/settings/cash-accounts');
            Route::get('cash-accounts', [FinanceSettingsController::class, 'cashAccounts'])->name('cash-accounts');
            Route::post('cash-accounts', [CashAccountController::class, 'store'])->name('cash-accounts.store');
            Route::put('cash-accounts/{cashAccount}', [CashAccountController::class, 'update'])->name('cash-accounts.update');
            Route::patch('cash-accounts/{cashAccount}/toggle', [CashAccountController::class, 'toggle'])->name('cash-accounts.toggle');

            Route::get('bank-accounts', [FinanceSettingsController::class, 'bankAccounts'])->name('bank-accounts');
            Route::post('bank-accounts', [BankAccountController::class, 'store'])->name('bank-accounts.store');
            Route::put('bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])->name('bank-accounts.update');
            Route::patch('bank-accounts/{bankAccount}/toggle', [BankAccountController::class, 'toggle'])->name('bank-accounts.toggle');

            Route::get('payment-methods', [FinanceSettingsController::class, 'paymentMethods'])->name('payment-methods');
            Route::post('payment-methods', [PaymentMethodController::class, 'store'])->name('payment-methods.store');
            Route::put('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->name('payment-methods.update');
            Route::patch('payment-methods/{paymentMethod}/toggle', [PaymentMethodController::class, 'toggle'])->name('payment-methods.toggle');

            Route::get('expense-categories', [FinanceSettingsController::class, 'expenseCategories'])->name('expense-categories');
            Route::post('expense-categories', [ExpenseCategoryController::class, 'store'])->name('expense-categories.store');
            Route::put('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update'])->name('expense-categories.update');
            Route::patch('expense-categories/{expenseCategory}/toggle', [ExpenseCategoryController::class, 'toggle'])->name('expense-categories.toggle');

            Route::get('vendor-master', [FinanceSettingsController::class, 'vendorMaster'])->name('vendor-master');
            Route::get('chart-of-accounts', [FinanceSettingsController::class, 'chartOfAccounts'])->name('chart-of-accounts');
            Route::post('chart-of-accounts', [FinanceSettingsController::class, 'storeAccount'])->name('chart-of-accounts.store');
            Route::patch('chart-of-accounts/{account}/toggle', [FinanceSettingsController::class, 'toggleAccount'])->name('chart-of-accounts.toggle');
            Route::get('financial-preferences', [FinanceSettingsController::class, 'financialPreferences'])->name('financial-preferences');
            Route::put('financial-preferences', [FinanceSettingsController::class, 'updateFinancialPreferences'])->name('financial-preferences.update');
            Route::get('opening-balances', [FinanceSettingsController::class, 'openingBalances'])->name('opening-balances');
            Route::post('opening-balances', [FinanceSettingsController::class, 'storeOpeningBalance'])->name('opening-balances.store');
            Route::get('journals', [FinanceSettingsController::class, 'journals'])->name('journals');
            Route::get('journals/{journal}', [FinanceSettingsController::class, 'showJournal'])->name('journals.show');
        });
    });

    Route::prefix('purchasing')->name('purchasing.')->group(function () {
        Route::redirect('/', '/purchasing/purchase-orders');
        Route::get('vendors', [PurchasingVendorController::class, 'index'])->name('vendors.index');
        Route::get('vendors/create', [PurchasingVendorController::class, 'create'])->name('vendors.create');
        Route::get('vendors/search', [PurchasingVendorController::class, 'search'])->name('vendors.search');
        Route::post('vendors/gstin-by-pan', [PurchasingVendorController::class, 'gstinsByPan'])->name('vendors.gstin-by-pan');
        Route::post('vendors', [PurchasingVendorController::class, 'store'])->name('vendors.store');
        Route::get('vendors/{vendor}', [PurchasingVendorController::class, 'show'])->name('vendors.show');
        Route::post('vendors/{vendor}/gst-filing-status', [PurchasingVendorController::class, 'gstFilingStatus'])->name('vendors.gst-filing-status');
        Route::get('vendors/{vendor}/edit', [PurchasingVendorController::class, 'edit'])->name('vendors.edit');
        Route::put('vendors/{vendor}', [PurchasingVendorController::class, 'update'])->name('vendors.update');
        Route::post('vendors/{vendor}/toggle', [PurchasingVendorController::class, 'toggle'])->name('vendors.toggle');

        Route::get('purchase-orders', [PurchasingPurchaseOrderController::class, 'index'])->name('purchase-orders.index');
        Route::get('products/search', [PurchasingPurchaseOrderController::class, 'searchProducts'])->name('products.search');
        Route::get('purchase-orders/create', [PurchasingPurchaseOrderController::class, 'create'])->name('purchase-orders.create');
        Route::post('purchase-orders', [PurchasingPurchaseOrderController::class, 'store'])->name('purchase-orders.store');
        Route::get('purchase-orders/{purchaseOrder}', [PurchasingPurchaseOrderController::class, 'show'])->name('purchase-orders.show');
        Route::post('purchase-orders/{purchaseOrder}/send', [PurchasingPurchaseOrderController::class, 'send'])->name('purchase-orders.send');
        Route::post('purchase-orders/{purchaseOrder}/cancel', [PurchasingPurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');

        Route::get('goods-receipts', [PurchasingGoodsReceiptController::class, 'index'])->name('goods-receipts.index');
        Route::get('purchase-orders/{purchaseOrder}/goods-receipts/create', [PurchasingGoodsReceiptController::class, 'create'])->name('goods-receipts.create');
        Route::post('purchase-orders/{purchaseOrder}/goods-receipts', [PurchasingGoodsReceiptController::class, 'store'])->name('goods-receipts.store');
        Route::get('goods-receipts/{goodsReceipt}', [PurchasingGoodsReceiptController::class, 'show'])->name('goods-receipts.show');
        Route::post('goods-receipts/{goodsReceipt}/complete', [PurchasingGoodsReceiptController::class, 'complete'])->name('goods-receipts.complete');

        Route::get('supplier-invoices', [PurchasingSupplierInvoiceController::class, 'index'])->name('supplier-invoices.index');
        Route::get('purchase-orders/{purchaseOrder}/supplier-invoices/create', [PurchasingSupplierInvoiceController::class, 'create'])->name('supplier-invoices.create');
        Route::post('purchase-orders/{purchaseOrder}/supplier-invoices', [PurchasingSupplierInvoiceController::class, 'store'])->name('supplier-invoices.store');
        Route::get('supplier-invoices/{supplierInvoice}', [PurchasingSupplierInvoiceController::class, 'show'])->name('supplier-invoices.show');
        Route::get('supplier-invoices/{supplierInvoice}/documents/{document}', [PurchasingSupplierInvoiceController::class, 'downloadDocument'])->name('supplier-invoices.documents.download');

        Route::get('purchase-payments', [PurchasingPurchasePaymentController::class, 'index'])->name('purchase-payments.index');
        Route::get('supplier-invoices/{supplierInvoice}/payments/create', [PurchasingPurchasePaymentController::class, 'create'])->name('purchase-payments.create');
        Route::post('supplier-invoices/{supplierInvoice}/payments', [PurchasingPurchasePaymentController::class, 'store'])->name('purchase-payments.store');
    });

    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::redirect('/', '/inventory/stock');
        Route::get('stock', [InventoryStockController::class, 'index'])->name('stock.index');
        Route::get('stock/in', [InventoryStockController::class, 'create'])->name('stock.create');
        Route::post('stock/in', [InventoryStockController::class, 'store'])->name('stock.store');
        Route::get('stock/packaging/{product}', [InventoryProductPackagingController::class, 'edit'])->name('stock.packaging.edit');
        Route::put('stock/packaging/{product}', [InventoryProductPackagingController::class, 'update'])->name('stock.packaging.update');

        Route::get('opening-import', [InventoryOpeningImportController::class, 'create'])->name('opening-import.create');
        Route::post('opening-import/preview', [InventoryOpeningImportController::class, 'preview'])->name('opening-import.preview');
        Route::post('opening-import/{batch}/apply', [InventoryOpeningImportController::class, 'apply'])->name('opening-import.apply');

        Route::get('serials', [InventorySerialController::class, 'index'])->name('serials.index');
        Route::get('serials/{serial}', [InventorySerialController::class, 'show'])->name('serials.show');

        Route::get('hardware-fulfilments', [InventoryHardwareFulfilmentSerialController::class, 'index'])->name('hardware-fulfilments.index');
        Route::post('hardware-fulfilments/bulk/labels', [InventoryHardwareFulfilmentBulkDocumentsController::class, 'storeLabels'])->name('hardware-fulfilments.bulk.labels');
        Route::post('hardware-fulfilments/bulk/manifest', [InventoryHardwareFulfilmentBulkDocumentsController::class, 'storeManifest'])->name('hardware-fulfilments.bulk.manifest');
        Route::post('hardware-fulfilments/bulk/download/labels', [InventoryHardwareFulfilmentBulkDownloadController::class, 'downloadLabels'])->name('hardware-fulfilments.bulk.download.labels');
        Route::post('hardware-fulfilments/bulk/download/manifests', [InventoryHardwareFulfilmentBulkDownloadController::class, 'downloadManifests'])->name('hardware-fulfilments.bulk.download.manifests');
        Route::post('hardware-fulfilments/bulk/download/consolidated-manifest', [InventoryHardwareFulfilmentConsolidatedManifestController::class, 'download'])->name('hardware-fulfilments.bulk.download.consolidated-manifest');
        Route::post('hardware-fulfilments/bulk/download/package', [InventoryHardwareFulfilmentBulkDownloadController::class, 'downloadPackage'])->name('hardware-fulfilments.bulk.download.package');
        Route::get('hardware-fulfilments/awaiting/{order}/action-dialog', [InventoryHardwareFulfilmentSerialController::class, 'awaitingActionDialog'])->name('hardware-fulfilments.awaiting.action-dialog');
        Route::post('hardware-fulfilments/awaiting/{order}/open', [InventoryHardwareFulfilmentSerialController::class, 'storeOpen'])->name('hardware-fulfilments.awaiting.open');
        Route::get('hardware-fulfilments/{fulfilment}', [InventoryHardwareFulfilmentSerialController::class, 'show'])->name('hardware-fulfilments.show');
        Route::post('hardware-fulfilments/{fulfilment}/return-serials', [InventoryHardwareFulfilmentReturnSerialController::class, 'store'])->name('hardware-fulfilments.return-serials.store');
        Route::post('hardware-fulfilments/{fulfilment}/cancel-before-pickup', [InventoryHardwareFulfilmentCancelBeforePickupController::class, 'store'])->name('hardware-fulfilments.cancel-before-pickup.store');
        Route::post('hardware-fulfilments/{fulfilment}/post-rto/replacement-close', [InventoryHardwareFulfilmentPostRtoController::class, 'storeReplacement'])->name('hardware-fulfilments.post-rto.replacement-close');
        Route::post('hardware-fulfilments/{fulfilment}/post-rto/no-reship-close', [InventoryHardwareFulfilmentPostRtoController::class, 'storeNoReship'])->name('hardware-fulfilments.post-rto.no-reship-close');
        Route::get('hardware-fulfilments/{fulfilment}/action-dialog', [InventoryHardwareFulfilmentSerialController::class, 'actionDialog'])->name('hardware-fulfilments.action-dialog');
        Route::get('hardware-fulfilments/{fulfilment}/serials/search', [InventoryHardwareFulfilmentSerialController::class, 'search'])->name('hardware-fulfilments.serials.search');
        Route::post('hardware-fulfilments/{fulfilment}/ready', [InventoryHardwareFulfilmentSerialController::class, 'storeReady'])->name('hardware-fulfilments.ready.store');
        Route::post('hardware-fulfilments/{fulfilment}/serials', [InventoryHardwareFulfilmentSerialController::class, 'store'])->name('hardware-fulfilments.serials.store');
        Route::post('hardware-fulfilments/{fulfilment}/invoice', [InventoryHardwareFulfilmentSerialController::class, 'storeInvoice'])->name('hardware-fulfilments.invoice.store');
        Route::post('hardware-fulfilments/{fulfilment}/shipment', [InventoryHardwareFulfilmentSerialController::class, 'storeShipment'])->name('hardware-fulfilments.shipment.store');
        Route::post('hardware-fulfilments/{fulfilment}/parcel-snapshot', [InventoryHardwareFulfilmentSerialController::class, 'storeParcelSnapshot'])->name('hardware-fulfilments.parcel-snapshot.store');
        Route::post('hardware-fulfilments/{fulfilment}/parcel-measured', [InventoryHardwareFulfilmentSerialController::class, 'storeMeasuredParcel'])->name('hardware-fulfilments.parcel-measured.store');
        Route::get('hardware-fulfilments/{fulfilment}/label', [InventoryHardwareFulfilmentSerialController::class, 'downloadLabel'])->name('hardware-fulfilments.label.download');
        Route::get('hardware-fulfilments/{fulfilment}/manifest', [InventoryHardwareFulfilmentSerialController::class, 'downloadManifest'])->name('hardware-fulfilments.manifest.download');
        Route::get('hardware-fulfilments/{fulfilment}/manifest/view', [InventoryHardwareFulfilmentSerialController::class, 'viewManifest'])->name('hardware-fulfilments.manifest.view');
        Route::post('hardware-fulfilments/{fulfilment}/country', [InventoryHardwareFulfilmentSerialController::class, 'storeCountry'])->name('hardware-fulfilments.country.store');
        Route::post('hardware-fulfilments/{fulfilment}/courier-options', [InventoryHardwareFulfilmentSerialController::class, 'storeCourierOptions'])->name('hardware-fulfilments.courier-options.store');
        Route::post('hardware-fulfilments/{fulfilment}/courier', [InventoryHardwareFulfilmentSerialController::class, 'storeCourier'])->name('hardware-fulfilments.courier.store');
        Route::post('hardware-fulfilments/{fulfilment}/confirm-recommended-courier', [InventoryHardwareFulfilmentSerialController::class, 'storeConfirmRecommendedCourier'])->name('hardware-fulfilments.confirm-recommended-courier.store');
        Route::post('hardware-fulfilments/{fulfilment}/ship-and-label', [InventoryHardwareFulfilmentSerialController::class, 'storeShipAndLabel'])->name('hardware-fulfilments.ship-and-label.store');
        Route::post('hardware-fulfilments/{fulfilment}/awb', [InventoryHardwareFulfilmentSerialController::class, 'storeAwb'])->name('hardware-fulfilments.awb.store');
        Route::post('hardware-fulfilments/{fulfilment}/awb-reconcile', [InventoryHardwareFulfilmentSerialController::class, 'storeAwbReconcile'])->name('hardware-fulfilments.awb-reconcile.store');
        Route::post('hardware-fulfilments/{fulfilment}/courier-reassignment-reconcile', [InventoryHardwareFulfilmentSerialController::class, 'storeCourierReassignmentReconcile'])->name('hardware-fulfilments.courier-reassignment-reconcile.store');
        Route::post('hardware-fulfilments/{fulfilment}/label', [InventoryHardwareFulfilmentSerialController::class, 'storeLabel'])->name('hardware-fulfilments.label.store');
        Route::post('hardware-fulfilments/{fulfilment}/pickup', [InventoryHardwareFulfilmentSerialController::class, 'storePickup'])->name('hardware-fulfilments.pickup.store');
        Route::post('hardware-fulfilments/{fulfilment}/manifest', [InventoryHardwareFulfilmentSerialController::class, 'storeManifest'])->name('hardware-fulfilments.manifest.store');
        Route::post('hardware-fulfilments/{fulfilment}/ready-for-pickup', [InventoryHardwareFulfilmentSerialController::class, 'storeReadyForPickup'])->name('hardware-fulfilments.ready-for-pickup.store');
        Route::post('hardware-fulfilments/{fulfilment}/shipping-method', [InventoryHardwareFulfilmentSerialController::class, 'storeShippingMethod'])->name('hardware-fulfilments.shipping-method.store');
        Route::post('hardware-fulfilments/{fulfilment}/external-shipment', [InventoryHardwareFulfilmentSerialController::class, 'storeExternalShipment'])->name('hardware-fulfilments.external-shipment.store');
        Route::post('hardware-fulfilments/{fulfilment}/external-label', [InventoryHardwareFulfilmentSerialController::class, 'storeExternalLabel'])->name('hardware-fulfilments.external-label.store');
        Route::post('hardware-fulfilments/{fulfilment}/external-manifest', [InventoryHardwareFulfilmentSerialController::class, 'storeExternalManifest'])->name('hardware-fulfilments.external-manifest.store');
        Route::get('hardware-fulfilments/{fulfilment}/external-label', [InventoryHardwareFulfilmentSerialController::class, 'downloadExternalLabel'])->name('hardware-fulfilments.external-label.download');
        Route::get('hardware-fulfilments/{fulfilment}/external-manifest', [InventoryHardwareFulfilmentSerialController::class, 'downloadExternalManifest'])->name('hardware-fulfilments.external-manifest.download');
        Route::post('hardware-fulfilments/{fulfilment}/external-dispatch', [InventoryHardwareFulfilmentSerialController::class, 'storeExternalDispatch'])->name('hardware-fulfilments.external-dispatch.store');

        Route::get('movements', [InventoryMovementController::class, 'index'])->name('movements.index');

        Route::get('transfers', [InventoryTransferController::class, 'index'])->name('transfers.index');
        Route::get('transfers/create', [InventoryTransferController::class, 'create'])->name('transfers.create');
        Route::post('transfers', [InventoryTransferController::class, 'store'])->name('transfers.store');
        Route::get('transfers/{transfer}', [InventoryTransferController::class, 'show'])->name('transfers.show');

        Route::get('inter-branch-transfers', [InterBranchTransferController::class, 'index'])->name('inter-branch-transfers.index');
        Route::get('inter-branch-transfers/create', [InterBranchTransferController::class, 'create'])->name('inter-branch-transfers.create');
        Route::post('inter-branch-transfers', [InterBranchTransferController::class, 'store'])->name('inter-branch-transfers.store');
        Route::get('inter-branch-transfers/{interBranchTransfer}', [InterBranchTransferController::class, 'show'])->name('inter-branch-transfers.show');
        Route::post('inter-branch-transfers/{interBranchTransfer}/dispatch', [InterBranchTransferController::class, 'dispatch'])->name('inter-branch-transfers.dispatch');
        Route::post('inter-branch-transfers/{interBranchTransfer}/receive', [InterBranchTransferController::class, 'receive'])->name('inter-branch-transfers.receive');
        Route::post('inter-branch-transfers/{interBranchTransfer}/cancel', [InterBranchTransferController::class, 'cancel'])->name('inter-branch-transfers.cancel');

        Route::get('adjustments', [InventoryAdjustmentController::class, 'index'])->name('adjustments.index');
        Route::get('adjustments/create', [InventoryAdjustmentController::class, 'create'])->name('adjustments.create');
        Route::post('adjustments', [InventoryAdjustmentController::class, 'store'])->name('adjustments.store');

        Route::get('reservations', [InventoryReservationController::class, 'index'])->name('reservations.index');
        Route::get('reservations/create', [InventoryReservationController::class, 'create'])->name('reservations.create');
        Route::post('reservations', [InventoryReservationController::class, 'store'])->name('reservations.store');
        Route::post('reservations/{reservation}/release', [InventoryReservationController::class, 'release'])->name('reservations.release');

        Route::get('products', [InventoryProductController::class, 'index'])->name('products.index');
        Route::get('products/create', [InventoryProductController::class, 'create'])->name('products.create');
        Route::post('products', [InventoryProductController::class, 'store'])->name('products.store');
        Route::get('products/{product}/edit', [InventoryProductController::class, 'edit'])->name('products.edit');
        Route::put('products/{product}', [InventoryProductController::class, 'update'])->name('products.update');
        Route::post('products/{product}/retry-storefront-sync', [InventoryProductController::class, 'retryStorefrontSync'])->name('products.retry-storefront-sync');

        Route::get('branches', [InventoryBranchController::class, 'index'])->name('branches.index');
        Route::get('branches/create', [InventoryBranchController::class, 'create'])->name('branches.create');
        Route::post('branches', [InventoryBranchController::class, 'store'])->name('branches.store');
        Route::get('branches/{branch}/edit', [InventoryBranchController::class, 'edit'])->name('branches.edit');
        Route::put('branches/{branch}', [InventoryBranchController::class, 'update'])->name('branches.update');
    });

    Route::prefix('services')->name('services.')->group(function () {
        Route::redirect('/', '/services/items');
        Route::get('categories', [ServiceCategoryController::class, 'index'])->name('categories.index');
        Route::get('items', [ServiceItemController::class, 'index'])->name('items.index');
        Route::get('items/create', [ServiceItemController::class, 'create'])->name('items.create');
        Route::post('items', [ServiceItemController::class, 'store'])->name('items.store');
        Route::get('items/{item}/edit', [ServiceItemController::class, 'edit'])->name('items.edit');
        Route::put('items/{item}', [ServiceItemController::class, 'update'])->name('items.update');
        Route::patch('items/{item}/toggle', [ServiceItemController::class, 'toggle'])->name('items.toggle');
    });

    Route::prefix('service-pos')->name('service-pos.')->group(function () {
        Route::redirect('/', '/service-pos/counter');
        Route::get('sales', [ServicePosSaleController::class, 'index'])->name('sales.index');
        Route::get('counter', [ServicePosCounterController::class, 'create'])->name('counter.create');
        Route::get('items/search', [ServicePosCounterController::class, 'searchItems'])->name('items.search');
        Route::post('quotes', [ServicePosCounterController::class, 'storeQuote'])->name('quotes.store');
        Route::get('quotes/{quote}', [ServicePosQuoteController::class, 'show'])->name('quotes.show');
        Route::get('quotes/{quote}/print', [ServicePosQuoteController::class, 'print'])->name('quotes.print');
        Route::post('quotes/{quote}/convert', [ServicePosQuoteController::class, 'convert'])->name('quotes.convert');
        Route::get('orders/{serviceOrder}', [ServicePosOrderController::class, 'show'])->name('orders.show');
        Route::post('orders/{serviceOrder}/issue-invoice', [ServicePosOrderController::class, 'issueInvoice'])->name('orders.issue-invoice');
    });

    Route::prefix('pos')->name('pos.')->group(function () {
        Route::redirect('/', '/pos/counter');
        Route::get('counter', [PosCounterController::class, 'create'])->name('counter.create');
        Route::post('counter', [PosCounterController::class, 'store'])->name('counter.store');
        Route::get('products/search', [PosCounterController::class, 'searchProducts'])->name('products.search');
        Route::get('serials/search', [PosCounterController::class, 'searchSerials'])->name('serials.search');
        Route::get('serials/match', [PosCounterController::class, 'matchSerial'])->name('serials.match');
        Route::post('serials/match', [PosCounterController::class, 'matchSerialPost'])->name('serials.match.post');
        Route::get('customers/search', [PosCustomerLookupController::class, 'search'])->name('customers.search');
        Route::get('customers/lookup', [PosCustomerLookupController::class, 'lookup'])->name('customers.lookup');
        Route::get('customers/{customer}', [PosCustomerLookupController::class, 'show'])->name('customers.show');
        Route::get('sales', [PosSaleController::class, 'index'])->name('sales.index');
        Route::get('sales/{sale}/swap-serials/search', [PosSaleSerialSwapController::class, 'search'])->name('sales.swap-serials.search');
        Route::post('sales/{sale}/swap-serials', [PosSaleSerialSwapController::class, 'store'])->name('sales.swap-serials.store');
        Route::get('sales/{sale}/serial-exchanges/{exchange}/pdf', [PosSaleSerialExchangePdfController::class, 'show'])->name('sales.serial-exchanges.pdf');
        Route::get('sales/{sale}', [PosSaleController::class, 'show'])->name('sales.show');
        Route::get('sales/{sale}/invoice', [PosSaleController::class, 'invoice'])->name('sales.invoice');
        Route::get('sales/{sale}/statutory/pdf', [PosSaleStatutoryInvoiceController::class, 'pdf'])->name('sales.statutory.pdf');
        Route::get('sales/{sale}/statutory/download', [PosSaleStatutoryInvoiceController::class, 'download'])->name('sales.statutory.download');
        Route::post('sales/{sale}/statutory/email', [PosSaleStatutoryInvoiceController::class, 'email'])->name('sales.statutory.email');
        Route::post('sales/{sale}/cancel', [PosSaleController::class, 'cancel'])->name('sales.cancel');
        Route::post('sales/{sale}/return', [PosSaleController::class, 'returnSale'])->name('sales.return');
        Route::post('sales/{sale}/place-of-supply', [PosSaleController::class, 'correctPlaceOfSupply'])->name('sales.correct-place-of-supply');
        Route::post('sales/{sale}/place-of-supply/tax-review', [PosSaleController::class, 'acknowledgePlaceOfSupplyTaxReview'])->name('sales.acknowledge-place-of-supply-tax-review');
        Route::post('sales/{sale}/shiprocket/dispatch', [PosSaleShiprocketController::class, 'store'])->name('sales.shiprocket.dispatch');
        Route::post('sales/{sale}/shiprocket/refresh-tracking', [PosSaleShiprocketController::class, 'refreshTracking'])->name('sales.shiprocket.refresh-tracking');
        Route::get('upi/intents', [PosUpiIntentController::class, 'index'])->name('upi.intents.index');
        Route::get('upi/intents/{intent}', [PosUpiIntentController::class, 'show'])->name('upi.intents.show');
        Route::post('upi/intents/{intent}/abandon', [PosUpiIntentController::class, 'abandon'])->name('upi.intents.abandon');
        Route::post('upi/intents/{intent}/cancel', [PosUpiIntentController::class, 'cancel'])->name('upi.intents.cancel');
        Route::get('upi/intents/{intent}/qr.png', [PosUpiIntentQrController::class, 'downloadQr'])->name('upi.intents.qr');
        Route::post('upi/intents/{intent}/whatsapp', [PosUpiIntentQrController::class, 'sendWhatsApp'])->name('upi.intents.whatsapp');
        Route::get('upi/payments', [PosUpiPaymentVerificationController::class, 'index'])->name('upi.payments.index');
        Route::get('upi/payments/{intent}', [PosUpiPaymentVerificationController::class, 'show'])->name('upi.payments.show');
        Route::post('upi/payments/{intent}/verify', [PosUpiPaymentVerificationController::class, 'confirm'])->name('upi.payments.verify');
        Route::get('upi/customer-requests', [UpiPaymentRequestVerificationController::class, 'index'])->name('upi.customer-requests.index');
        Route::get('upi/customer-requests/{paymentRequest}', [UpiPaymentRequestVerificationController::class, 'show'])->name('upi.customer-requests.show');
        Route::post('upi/customer-requests/{paymentRequest}/verify', [UpiPaymentRequestVerificationController::class, 'verify'])->name('upi.customer-requests.verify');
        Route::post('upi/customer-requests/{paymentRequest}/cancel', [UpiPaymentRequestVerificationController::class, 'cancel'])->name('upi.customer-requests.cancel');
    });

    Route::middleware('auth')->prefix('upi')->name('upi.')->group(function () {
        Route::post('payment-requests', [UpiPaymentRequestController::class, 'store'])->name('payment-requests.store');
        Route::get('payment-requests/recent', [UpiPaymentRequestController::class, 'recentForCustomer'])->name('payment-requests.recent');
        Route::post('payment-requests/{paymentRequest}/whatsapp', [UpiPaymentRequestController::class, 'sendWhatsApp'])->name('payment-requests.whatsapp');
        Route::post('payment-requests/{paymentRequest}/ping-verifier', [UpiPaymentRequestController::class, 'pingVerifier'])->name('payment-requests.ping-verifier');
        Route::get('payment-requests/{paymentRequest}/qr.png', [UpiPaymentRequestController::class, 'downloadQr'])->name('payment-requests.qr');
    });

    Route::get('/my-performance', [MyPerformanceController::class, 'index'])->name('my-performance.index');

    Route::get('/workforce', [Workforce360Controller::class, 'index'])->name('workforce.index');
    Route::get('/workforce/{user}', [Workforce360Controller::class, 'show'])->name('workforce.show');
    Route::get('/my-workforce', [Workforce360Controller::class, 'my'])->name('my-workforce.index');

    Route::put('users/{user}/work-schedule', [TeamWorkScheduleController::class, 'update'])
        ->name('users.work-schedule.update');
    Route::put('users/{user}/telegram', [UserTelegramSettingsController::class, 'update'])
        ->name('users.telegram.update');

    Route::get('/admin/administration', AdministrationHomeController::class)
        ->name('admin.administration.index');

    Route::get('/admin/backups', [BackupStatusController::class, 'index'])
        ->name('admin.backups.index');

    Route::post('/admin/gmail/sync-now', [GmailAdminActionsController::class, 'syncNow'])
        ->name('admin.gmail.sync-now');
    Route::post('/admin/gmail/rebaseline', [GmailAdminActionsController::class, 'rebaseline'])
        ->name('admin.gmail.rebaseline');
    Route::get('/admin/gmail/logs', [GmailAdminActionsController::class, 'logs'])
        ->name('admin.gmail.logs');
    Route::get('/admin/gmail/failed-messages', [GmailAdminActionsController::class, 'failedMessages'])
        ->name('admin.gmail.failed-messages');

    Route::get('/admin/incoming-emails', [IncomingEmailAdminController::class, 'index'])
        ->name('admin.incoming-emails.index');
    Route::post('/admin/incoming-emails/learning', [IncomingEmailAdminController::class, 'applyLearning'])
        ->name('admin.incoming-emails.learning.apply');
    Route::post('/admin/incoming-emails/disposition', [IncomingEmailAdminController::class, 'applyDisposition'])
        ->name('admin.incoming-emails.disposition.apply');
    Route::post('/admin/incoming-emails/review', [IncomingEmailAdminController::class, 'applyReview'])
        ->name('admin.incoming-emails.review.apply');

    Route::get('/admin/ira-memory', [IraMemoryAdminController::class, 'index'])
        ->name('admin.ira-memory.index');
    Route::post('/admin/ira-memory/test', [IraMemoryAdminController::class, 'test'])
        ->name('admin.ira-memory.test');
    Route::post('/admin/ira-memory/merge', [IraMemoryAdminController::class, 'merge'])
        ->name('admin.ira-memory.merge');
    Route::get('/admin/ira-memory/{memory}', [IraMemoryAdminController::class, 'show'])
        ->name('admin.ira-memory.show');
    Route::put('/admin/ira-memory/{memory}', [IraMemoryAdminController::class, 'update'])
        ->name('admin.ira-memory.update');
    Route::patch('/admin/ira-memory/{memory}/toggle', [IraMemoryAdminController::class, 'toggle'])
        ->name('admin.ira-memory.toggle');
    Route::delete('/admin/ira-memory/{memory}', [IraMemoryAdminController::class, 'destroy'])
        ->name('admin.ira-memory.destroy');

    Route::get('/admin/system-settings', [OperationalSystemSettingsController::class, 'index'])
        ->name('admin.system-settings.index');
    Route::get('/admin/platform-configuration', [OperationalSystemSettingsController::class, 'platformConfiguration'])
        ->name('admin.platform-configuration.index');
    Route::get('/admin/performance-intelligence', [PerformanceIntelligenceController::class, 'index'])
        ->name('admin.performance-intelligence.index');
    Route::get('/admin/performance-intelligence/{userId}', [PerformanceIntelligenceController::class, 'show'])
        ->whereNumber('userId')
        ->name('admin.performance-intelligence.show');
    Route::post('/admin/performance-intelligence/capture', [PerformanceIntelligenceController::class, 'capture'])
        ->name('admin.performance-intelligence.capture');
    Route::put('/admin/system-settings', [OperationalSystemSettingsController::class, 'update'])
        ->name('admin.system-settings.update');
    Route::post('/admin/system-settings/realtime/test', [RealtimeAdminActionsController::class, 'test'])
        ->name('admin.system-settings.realtime.test');
    Route::post('/admin/system-settings/realtime/force-reconnect', [RealtimeAdminActionsController::class, 'forceReconnect'])
        ->name('admin.system-settings.realtime.force-reconnect');
    Route::post('/admin/system-settings/realtime/reset-status', [RealtimeAdminActionsController::class, 'resetStatus'])
        ->name('admin.system-settings.realtime.reset-status');

    Route::prefix('cashfree')->name('cashfree.')->group(function () {
        Route::get('webhook-explorer', [CashfreeWebhookLogController::class, 'index'])
            ->name('webhook-explorer.index');
        Route::get('webhook-explorer/{cashfreeWebhookLog}', [CashfreeWebhookLogController::class, 'show'])
            ->name('webhook-explorer.show');
    });

    Route::resource('users', UserController::class)->except(['show']);
    Route::patch('users/{user}/status', [UserController::class, 'updateStatus'])->name('users.status.update');
    Route::patch('users/{user}/password-reset', [UserController::class, 'resetPassword'])->name('users.password-reset.update');

    Route::get('/short-links', [ShortLinkAdminController::class, 'index'])->name('short-links.index');
    Route::post('/short-links', [ShortLinkAdminController::class, 'store'])->name('short-links.store');
    Route::get('/short-links/{shortLink}/edit', [ShortLinkAdminController::class, 'edit'])->name('short-links.edit');
    Route::put('/short-links/{shortLink}', [ShortLinkAdminController::class, 'update'])->name('short-links.update');
    Route::patch('/short-links/{shortLink}/toggle', [ShortLinkAdminController::class, 'toggle'])->name('short-links.toggle');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings/general', [SettingsSectionController::class, 'updateGeneral'])->name('settings.general.update');
    Route::put('/settings/assignment', [SettingsSectionController::class, 'updateAssignment'])->name('settings.assignment.update');
    Route::put('/settings/notifications', [SettingsSectionController::class, 'updateNotifications'])->name('settings.notifications.update');
    Route::put('/settings/sla', [SettingsSectionController::class, 'updateSla'])->name('settings.sla.update');
    Route::put('/settings/search', [SettingsSectionController::class, 'updateSearch'])->name('settings.search.update');
    Route::post('/settings/products', [SettingProductController::class, 'store'])->name('settings.products.store');
    Route::put('/settings/products/{product}', [SettingProductController::class, 'update'])->name('settings.products.update');
    Route::patch('/settings/products/{product}/toggle', [SettingProductController::class, 'toggle'])->name('settings.products.toggle');
    Route::post('/settings/sources', [SettingSourceController::class, 'store'])->name('settings.sources.store');
    Route::put('/settings/sources/{source}', [SettingSourceController::class, 'update'])->name('settings.sources.update');
    Route::patch('/settings/sources/{source}/toggle', [SettingSourceController::class, 'toggle'])->name('settings.sources.toggle');
    Route::post('/settings/device-models', [DeviceModelController::class, 'store'])->name('settings.device-models.store');
    Route::put('/settings/device-models/{deviceModel}', [DeviceModelController::class, 'update'])->name('settings.device-models.update');
    Route::patch('/settings/device-models/{deviceModel}/toggle', [DeviceModelController::class, 'toggle'])->name('settings.device-models.toggle');
    Route::post('/settings/device-model-aliases', [DeviceModelAliasController::class, 'store'])->name('settings.device-model-aliases.store');
    Route::put('/settings/device-model-aliases/{deviceModelAlias}', [DeviceModelAliasController::class, 'update'])->name('settings.device-model-aliases.update');
    Route::delete('/settings/device-model-aliases/{deviceModelAlias}', [DeviceModelAliasController::class, 'destroy'])->name('settings.device-model-aliases.destroy');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/telegram', [ProfileController::class, 'updateTelegram'])->name('profile.telegram.update');
    Route::patch('/profile/availability', [TeamAvailabilityController::class, 'update'])->name('profile.availability.update');
    Route::post('/presence/heartbeat', [PresenceHeartbeatController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('presence.heartbeat');
    Route::put('/password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/poll', [NotificationPollController::class, 'poll'])->name('notifications.poll');
    Route::get('/notifications/{notification}', [NotificationController::class, 'show'])->name('notifications.show');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');

    Route::get('/changelog', ChangelogController::class)->name('changelog.index');
});

require __DIR__.'/auth.php';
