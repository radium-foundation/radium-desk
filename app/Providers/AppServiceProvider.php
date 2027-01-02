<?php

namespace App\Providers;

use App\Broadcasting\ResilientRealtimeBroadcaster;
use App\Channels\UserTelegramChannel;
use App\Contracts\AI\AIProvider;
use App\Contracts\Customer360\CaseIntelligenceLanguageEnhancer;
use App\Contracts\HardwareFulfilment\BoxFulfilmentCallbackGateway;
use App\Contracts\Operations\IraReasoningProvider;
use App\Contracts\Shipping\ShiprocketGateway;
use App\Contracts\StatutoryInvoice\BuyerGstinVerificationGateway;
use App\Contracts\StatutoryInvoice\EInvoiceGateway;
use App\Contracts\Workforce\CalendarPolicy;
use App\Contracts\Workforce\ContributionPolicy;
use App\Contracts\Workforce\ExtraQualificationPolicy;
use App\Contracts\Workforce\IncentivePolicy;
use App\Contracts\Workforce\WorkforceEventPublisher;
use App\Enums\ContributionSignalId;
use App\Events\Finance\OrderPaid;
use App\Events\Finance\RefundCompleted;
use App\Events\Inventory\InventorySaleCompleted;
use App\Events\Operations\SupportAppointmentSmartAssigned;
use App\Listeners\BroadcastNotificationCreated;
use App\Listeners\Finance\EnqueueRefundStatutoryAdjustment;
use App\Listeners\Finance\PostOrderPaidJournal;
use App\Listeners\Finance\PostPosSaleJournal;
use App\Listeners\Finance\PostRefundCompletedJournal;
use App\Listeners\HardwareFulfilment\CorrelateHardwareCashfreePayment;
use App\Listeners\LogDeskOutgoingZeptomailMailListener;
use App\Listeners\LogScheduledTaskTiming;
use App\Listeners\Operations\DispatchIraSmartAssignmentNotification;
use App\Listeners\PreventSuppressedOutboundMailListener;
use App\Listeners\RadiumBox\ConfirmRadiumBoxPaymentOnOrderPaid;
use App\Models\DeviceModel;
use App\Models\IraMemory;
use App\Models\Order;
use App\Models\SettingProduct;
use App\Models\SettingSource;
use App\Models\SystemSetting;
use App\Models\Todo;
use App\Models\User;
use App\Policies\DashboardPolicy;
use App\Policies\IraMemoryPolicy;
use App\Policies\SettingPolicy;
use App\Policies\SystemSettingPolicy;
use App\Policies\TeamActivityPolicy;
use App\Policies\Workforce360Policy;
use App\Services\AI\Providers\NullAIProvider;
use App\Services\AlreadyWhitelistedUnlockService;
use App\Services\StatutoryInvoice\OrderStatutoryInvoicePresentationService;
use App\Services\AssignReferenceBatchCoalescer;
use App\Services\Automation\AutomationIdempotencyKeyGenerator;
use App\Services\Automation\AutomationRuntime;
use App\Services\Automation\Handlers\AutoCloseActionHandler;
use App\Services\Automation\Handlers\NotificationActionHandler;
use App\Services\Automation\Handlers\NotifyTeamActionHandler;
use App\Services\Bonvoice\BonvoiceIncomingCallLatency;
use App\Services\Cashfree\CashfreeWebhookStageTiming;
use App\Services\ChangelogService;
use App\Services\CommunicationActions\CommunicationActionAvailabilityService;
use App\Services\CommunicationActions\CommunicationActionEligibilityService;
use App\Services\CommunicationActions\CommunicationActionRegistry;
use App\Services\CommunicationActions\CommunicationActionTargetProviderRegistry;
use App\Services\CommunicationActions\Targets\DeviceModelDriverTargetProvider;
use App\Services\CommunicationActions\Targets\DeviceModelProductTargetProvider;
use App\Services\CommunicationActions\Targets\DeviceModelRdServiceTargetProvider;
use App\Services\CommunicationActions\Targets\ReviewPlatformTargetProvider;
use App\Services\Customer360\Intelligence\CaseIntelligenceEngine;
use App\Services\Customer360\Intelligence\NullCaseIntelligenceLanguageEnhancer;
use App\Services\Dashboard\DashboardClassificationIndex;
use App\Services\Dashboard\DashboardIncidentQueueMembership;
use App\Services\Dashboard\DashboardLiveRefreshMetricsCache;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\DashboardBroadcastService;
use App\Services\GlobalSearch\ServiceCaseGlobalSearchProvider;
use App\Services\GlobalSearch\StatutoryInvoiceGlobalSearchProvider;
use App\Services\GlobalSearchService;
use App\Services\HardwareFulfilment\HardwareCarrierDocumentFetcher;
use App\Services\HardwareFulfilment\HardwareCarrierProviderDocumentArchiver;
use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use App\Services\HardwareFulfilment\HardwareDashboardRowChunkResolver;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkQueue;
use App\Services\HardwareFulfilment\HardwareNeedsActionSqlQuery;
use App\Services\HardwareFulfilment\HardwareSkuMapService;
use App\Services\HardwareFulfilment\HardwareStuckOrdersSnapshotRefresher;
use App\Services\HardwareFulfilment\HardwareStuckOrdersSnapshotStore;
use App\Services\HardwareFulfilment\HttpBoxFulfilmentCallbackGateway;
use App\Services\HardwareFulfilment\NullBoxFulfilmentCallbackGateway;
use App\Services\Inbox\InboxAcknowledgmentDetector;
use App\Services\Inbox\WhatsAppInboundNeedsReplyNoiseFilter;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\Interakt\InteraktTemplateConfigurationValidator;
use App\Services\MissingSerial\MissingSerialAutomationService;
use App\Services\Notifications\Channels\DesktopChannel;
use App\Services\Notifications\Channels\EmailChannel;
use App\Services\Notifications\Channels\TelegramChannel;
use App\Services\Notifications\Channels\WhatsAppChannel;
use App\Services\Notifications\NotificationAuditTrailService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Operations\OpenAIReasoningProvider;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\Operations\PresenceEngineService;
use App\Services\Operations\RuleBasedReasoningProvider;
use App\Services\Operations\TeamAvailabilityOverviewService;
use App\Services\Operations\TeamPerformanceMetricsService;
use App\Services\Operations\WorkCalendarService;
use App\Services\Operations\WorkforceAuthorityService;
use App\Services\Operations\WorkingHoursTodayService;
use App\Services\OrderLookup\OrderEnrichmentLookupService;
use App\Services\Performance\PerformanceRuntimeConfig;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Services\RadiumBox\RadiumBoxRequestCache;
use App\Services\ServiceCaseAutomationStatusService;
use App\Services\SettingService;
use App\Services\Shipping\HttpShiprocketGateway;
use App\Services\Shipping\NullShiprocketGateway;
use App\Services\StatutoryInvoice\NullBuyerGstinVerificationGateway;
use App\Services\StatutoryInvoice\NullEInvoiceGateway;
use App\Services\StatutoryInvoice\Whitebooks\WhitebooksBuyerGstinVerificationGateway;
use App\Services\StatutoryInvoice\Whitebooks\WhitebooksEInvoiceGateway;
use App\Services\SupportContactConfiguration;
use App\Services\SupportContactResolver;
use App\Services\SystemSettingsAdminCollection;
use App\Services\SystemSettingsService;
use App\Services\Timeline\Customer360TimelineRequestCache;
use App\Services\Timeline\Customer360TimelineSourceRegistry;
use App\Services\Timeline\Factories\ClassTimelineSourceFactory;
use App\Services\Timeline\Factories\OrderCustomerTimelineSourceFactory;
use App\Services\Timeline\Sources\AppointmentTimelineEventSource;
use App\Services\Timeline\Sources\BonVoiceCallTimelineEventSource;
use App\Services\Timeline\Sources\CorrectSerialRequestTimelineEventSource;
use App\Services\Timeline\Sources\CustomerDataCorrectionTimelineEventSource;
use App\Services\Timeline\Sources\CustomerIdentityProtectionTimelineEventSource;
use App\Services\Timeline\Sources\CustomerWaitingLifecycleTimelineEventSource;
use App\Services\Timeline\Sources\ExternalCustomerCommunicationTimelineEventSource;
use App\Services\Timeline\Sources\HardwareTrackingShareTimelineEventSource;
use App\Services\Timeline\Sources\IncomingEmailTimelineEventSource;
use App\Services\Timeline\Sources\NotificationTimelineEventSource;
use App\Services\Timeline\Sources\OrderSerialAssignedTimelineEventSource;
use App\Services\Timeline\Sources\OutgoingEmailTimelineEventSource;
use App\Services\Timeline\Sources\ProductReviewRequestTimelineEventSource;
use App\Services\Timeline\Sources\RadiumBoxSyncTimelineEventSource;
use App\Services\Timeline\Sources\ServiceCaseLifecycleTimelineEventSource;
use App\Services\Timeline\Sources\ServiceReferenceTimelineEventSource;
use App\Services\Timeline\Sources\StatutoryInvoiceShareTimelineEventSource;
use App\Services\Timeline\Sources\WhatsAppTemplateDispatchTimelineSource;
use App\Services\Timeline\Sources\WhatsAppTimelineEventSource;
use App\Services\VersionService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\Workforce\Contribution\ConfigContributionPolicy;
use App\Services\Workforce\Contribution\ContributionEngine;
use App\Services\Workforce\Contribution\Signals\ActiveDurationSignalCollector;
use App\Services\Workforce\Contribution\Signals\CallSignalCollector;
use App\Services\Workforce\Contribution\Signals\CaseClosedSignalCollector;
use App\Services\Workforce\Contribution\Signals\CaseSignalCollector;
use App\Services\Workforce\Contribution\Signals\CasesResolvedSignalCollector;
use App\Services\Workforce\Contribution\Signals\CommunicationsSignalCollector;
use App\Services\Workforce\Contribution\Signals\EmailSignalCollector;
use App\Services\Workforce\Contribution\Signals\OrderSignalCollector;
use App\Services\Workforce\Contribution\Signals\RemarkSignalCollector;
use App\Services\Workforce\Contribution\Signals\ReservedSignalCollector;
use App\Services\Workforce\Contribution\Signals\StatusUpdateSignalCollector;
use App\Services\Workforce\Contribution\Signals\WhatsAppSignalCollector;
use App\Services\Workforce\DailyWorkforceEngine;
use App\Services\Workforce\Events\NullWorkforceEventPublisher;
use App\Services\Workforce\Events\SafeWorkforceEventPublisher;
use App\Services\Workforce\Extra\ExtraQualificationEngine;
use App\Services\Workforce\Extra\RuleBookExtraQualificationPolicy;
use App\Services\Workforce\PayrollMonthLockService;
use App\Services\Workforce\Policies\CalendarPolicyAdapter;
use App\Services\Workforce\Recognition\ConfigIncentivePolicy;
use App\Support\Administration\PerformanceIntelligenceAccess;
use App\Support\Administration\PlatformConfigurationAccess;
use App\Support\Dashboard\Contracts\DashboardAttentionScoreCalculator;
use App\Support\Dashboard\NullDashboardAttentionScoreCalculator;
use App\Support\HardwareFulfilment\HardwareFulfilmentLinkIndex;
use App\Support\Notifications\NotificationBellPreview;
use App\Support\Notifications\NotificationCategoryMapper;
use App\Support\Todos\TodoNavbarBadgeCounts;
use App\Support\Workforce\MobileLeaveOnlyAccess;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CashfreeWebhookStageTiming::class);

        $this->app->singleton(RadiumBoxRequestCache::class);
        $this->app->singleton(BonvoiceIncomingCallLatency::class);
        $this->app->singleton(Customer360TimelineRequestCache::class);
        $this->app->singleton(Customer360TimelineSourceRegistry::class, function ($app): Customer360TimelineSourceRegistry {
            return new Customer360TimelineSourceRegistry([
                $app->make(OrderCustomerTimelineSourceFactory::class),
                new ClassTimelineSourceFactory($app, WhatsAppTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, WhatsAppTemplateDispatchTimelineSource::class),
                new ClassTimelineSourceFactory($app, NotificationTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, CorrectSerialRequestTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, OrderSerialAssignedTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, RadiumBoxSyncTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, AppointmentTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, ServiceCaseLifecycleTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, ServiceReferenceTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, BonVoiceCallTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, IncomingEmailTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, OutgoingEmailTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, ExternalCustomerCommunicationTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, StatutoryInvoiceShareTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, HardwareTrackingShareTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, ProductReviewRequestTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, CustomerDataCorrectionTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, CustomerIdentityProtectionTimelineEventSource::class),
                new ClassTimelineSourceFactory($app, CustomerWaitingLifecycleTimelineEventSource::class),
            ]);
        });
        $this->app->scoped(DashboardSnapshotStore::class);
        $this->app->scoped(DashboardLiveRefreshMetricsCache::class);
        $this->app->scoped(InboxAcknowledgmentDetector::class);
        $this->app->scoped(WhatsAppInboundNeedsReplyNoiseFilter::class);
        $this->app->singleton(HardwareSkuMapService::class);
        $this->app->scoped(HardwareFulfilmentWorkQueue::class);
        $this->app->scoped(HardwareFulfilmentLinkIndex::class);
        $this->app->scoped(HardwareNeedsActionSqlQuery::class);
        $this->app->singleton(HardwareStuckOrdersSnapshotStore::class);
        $this->app->singleton(HardwareStuckOrdersSnapshotRefresher::class);
        $this->app->singleton(HardwareDashboardRowChunkResolver::class);
        $this->app->scoped(DashboardClassificationIndex::class);
        $this->app->scoped(DashboardIncidentQueueMembership::class);
        $this->app->scoped(SettingService::class);
        $this->app->scoped(SystemSettingsAdminCollection::class);
        $this->app->scoped(AssignReferenceBatchCoalescer::class);
        $this->app->singleton(ResilientRealtimeBroadcaster::class);
        $this->app->scoped(DashboardBroadcastService::class);
        $this->app->scoped(OperationsQueueClassifier::class);
        $this->app->scoped(AlreadyWhitelistedUnlockService::class);
        $this->app->scoped(ServiceCaseAutomationStatusService::class);
        $this->app->scoped(RadiumBoxOrderEnrichmentSyncStore::class);
        $this->app->scoped(OrderEnrichmentLookupService::class);
        $this->app->scoped(TeamAvailabilityOverviewService::class);
        $this->app->scoped(TeamPerformanceMetricsService::class);
        $this->app->scoped(WorkforceAuthorityService::class);
        $this->app->scoped(WorkCalendarService::class);
        $this->app->scoped(WorkingHoursTodayService::class);
        $this->app->scoped(PresenceEngineService::class);
        $this->app->scoped(PayrollMonthLockService::class);
        $this->app->scoped(
            CalendarPolicy::class,
            CalendarPolicyAdapter::class,
        );
        $this->app->scoped(DailyWorkforceEngine::class);
        $this->app->singleton(
            WorkforceEventPublisher::class,
            function ($app): WorkforceEventPublisher {
                $inner = $app->bound('workforce.events.inner_publisher')
                    ? $app->make('workforce.events.inner_publisher')
                    : $app->make(NullWorkforceEventPublisher::class);

                return new SafeWorkforceEventPublisher($inner);
            },
        );
        $this->app->singleton(
            ContributionPolicy::class,
            ConfigContributionPolicy::class,
        );
        $this->app->singleton(ContributionEngine::class, function ($app): ContributionEngine {
            return new ContributionEngine(
                contributionPolicy: $app->make(ContributionPolicy::class),
                workforceEventPublisher: $app->make(WorkforceEventPublisher::class),
                collectors: [
                    $app->make(ActiveDurationSignalCollector::class),
                    $app->make(CaseSignalCollector::class),
                    $app->make(CasesResolvedSignalCollector::class),
                    $app->make(CaseClosedSignalCollector::class),
                    $app->make(CommunicationsSignalCollector::class),
                    $app->make(EmailSignalCollector::class),
                    $app->make(WhatsAppSignalCollector::class),
                    $app->make(CallSignalCollector::class),
                    $app->make(StatusUpdateSignalCollector::class),
                    $app->make(RemarkSignalCollector::class),
                    $app->make(OrderSignalCollector::class),
                    new ReservedSignalCollector(ContributionSignalId::Sales),
                    new ReservedSignalCollector(ContributionSignalId::ManualAdjustment),
                ],
            );
        });
        $this->app->singleton(
            ExtraQualificationPolicy::class,
            RuleBookExtraQualificationPolicy::class,
        );
        $this->app->singleton(ExtraQualificationEngine::class);
        $this->app->singleton(
            IncentivePolicy::class,
            ConfigIncentivePolicy::class,
        );
        $this->app->bind(
            DashboardAttentionScoreCalculator::class,
            NullDashboardAttentionScoreCalculator::class,
        );

        $this->app->singleton(IraReasoningProvider::class, function ($app): IraReasoningProvider {
            return match (config('ira.reasoning_provider')) {
                'openai' => $app->make(OpenAIReasoningProvider::class),
                default => $app->make(RuleBasedReasoningProvider::class),
            };
        });

        $this->app->singleton(AIProvider::class, function ($app): AIProvider {
            return match (config('ai.provider')) {
                'null' => $app->make(NullAIProvider::class),
                default => $app->make(NullAIProvider::class),
            };
        });

        $this->app->singleton(CaseIntelligenceLanguageEnhancer::class, NullCaseIntelligenceLanguageEnhancer::class);
        $this->app->scoped(CaseIntelligenceEngine::class);

        $this->app->singleton(GlobalSearchService::class, function ($app): GlobalSearchService {
            return new GlobalSearchService([
                $app->make(ServiceCaseGlobalSearchProvider::class),
                $app->make(StatutoryInvoiceGlobalSearchProvider::class),
            ]);
        });

        $this->app->singleton(NotificationDispatcher::class, function ($app): NotificationDispatcher {
            return new NotificationDispatcher(
                $app->make(SystemSettingsService::class),
                [
                    $app->make(WhatsAppChannel::class),
                    $app->make(EmailChannel::class),
                    $app->make(DesktopChannel::class),
                    $app->make(TelegramChannel::class),
                ],
                $app->make(NotificationAuditTrailService::class),
            );
        });

        $this->app->singleton(AutomationRuntime::class, function ($app): AutomationRuntime {
            return new AutomationRuntime(
                $app->make(AutomationIdempotencyKeyGenerator::class),
                [
                    $app->make(NotificationActionHandler::class),
                    $app->make(AutoCloseActionHandler::class),
                    $app->make(NotifyTeamActionHandler::class),
                ],
            );
        });

        $this->app->singleton(CommunicationActionTargetProviderRegistry::class, function ($app): CommunicationActionTargetProviderRegistry {
            return new CommunicationActionTargetProviderRegistry(
                providers: [
                    $app->make(DeviceModelDriverTargetProvider::class),
                    $app->make(ReviewPlatformTargetProvider::class),
                    $app->make(DeviceModelRdServiceTargetProvider::class),
                    $app->make(DeviceModelProductTargetProvider::class),
                ],
                communicationActionRegistry: $app->make(CommunicationActionRegistry::class),
                eligibilityService: $app->make(CommunicationActionEligibilityService::class),
                availabilityService: $app->make(CommunicationActionAvailabilityService::class),
            );
        });

        $this->app->bind(EInvoiceGateway::class, function ($app) {
            if ($this->shouldBindWhitebooksEInvoiceGateway()) {
                return $app->make(WhitebooksEInvoiceGateway::class);
            }

            return $app->make(NullEInvoiceGateway::class);
        });
        $this->app->bind(BuyerGstinVerificationGateway::class, function ($app) {
            $provider = config('statutory_invoices.buyer_gstin_verification.provider', 'none');
            if ($provider === 'whitebooks') {
                return $app->make(WhitebooksBuyerGstinVerificationGateway::class);
            }

            return $app->make(NullBuyerGstinVerificationGateway::class);
        });
        $this->app->bind(ShiprocketGateway::class, function ($app) {
            if ($this->shouldBindHttpShiprocket()) {
                return $app->make(HttpShiprocketGateway::class);
            }

            return $app->make(NullShiprocketGateway::class);
        });
        $this->app->singleton(
            HardwareCarrierDocumentFetcher::class,
            static fn (): HardwareCarrierDocumentFetcher => HardwareCarrierDocumentFetcher::fromConfig(),
        );
        $this->app->singleton(
            HardwareCarrierProviderDocumentArchiver::class,
            static fn (): HardwareCarrierProviderDocumentArchiver => HardwareCarrierProviderDocumentArchiver::fromConfig(),
        );
        $this->app->bind(BoxFulfilmentCallbackGateway::class, function ($app) {
            if (HttpBoxFulfilmentCallbackGateway::isConfigured()) {
                return $app->make(HttpBoxFulfilmentCallbackGateway::class);
            }

            return $app->make(NullBoxFulfilmentCallbackGateway::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Notification::extend(
            'user-telegram',
            fn ($app) => $app->make(UserTelegramChannel::class),
        );

        $this->applyApplicationTimezone();
        $this->applySupportContactConfiguration();
        $this->validateInteraktTemplateConfiguration();
        HardwareDashboardCountsCache::registerModelInvalidation();

        Event::listen(NotificationSent::class, BroadcastNotificationCreated::class);
        Event::listen(MessageSending::class, PreventSuppressedOutboundMailListener::class);
        Event::listen(MessageSent::class, LogDeskOutgoingZeptomailMailListener::class);
        // Ira operational Telegram (assignments, risks, briefings) is owned by
        // DispatchIraSmartAssignmentNotification + IraCommunicationService.
        // The legacy DispatchSupportAssignmentTelegramNotification listener was removed
        // so it cannot be re-registered via event discovery.
        Event::listen(SupportAppointmentSmartAssigned::class, DispatchIraSmartAssignmentNotification::class);
        Event::listen(OrderPaid::class, PostOrderPaidJournal::class);
        Event::listen(OrderPaid::class, CorrelateHardwareCashfreePayment::class);
        Event::listen(OrderPaid::class, ConfirmRadiumBoxPaymentOnOrderPaid::class);
        Event::listen(RefundCompleted::class, PostRefundCompletedJournal::class);
        Event::listen(RefundCompleted::class, EnqueueRefundStatutoryAdjustment::class);
        Event::listen(InventorySaleCompleted::class, PostPosSaleJournal::class);
        Event::listen([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskSkipped::class,
            ScheduledTaskFailed::class,
            ScheduledBackgroundTaskFinished::class,
        ], LogScheduledTaskTiming::class);

        Order::updated(function (Order $order): void {
            if ($order->wasChanged('serial_number')) {
                app(OrderStatutoryInvoicePresentationService::class)
                    ->regenerateLinkedInvoicesWhenSerialChanges($order);

                if ($order->isSerialLocked()) {
                    app(MissingSerialAutomationService::class)->markCompletedIfApplicable(
                        $order->fresh(),
                        'serial_resolved',
                    );
                }
            }
        });

        Gate::define('viewDashboardHardware', fn (User $user): bool => app(DashboardPolicy::class)->viewHardware($user));
        Gate::define('teamActivity.view', fn (User $user): bool => app(TeamActivityPolicy::class)->view($user));
        Gate::define(
            'managePlatformConfiguration',
            fn (?User $user): bool => PlatformConfigurationAccess::canManage($user),
        );
        Gate::define(
            'viewPerformanceIntelligence',
            fn (?User $user): bool => PerformanceIntelligenceAccess::canView($user),
        );

        $workforce360Policy = Workforce360Policy::class;
        Gate::define('workforce360.viewTeam', fn (User $user): bool => app($workforce360Policy)->viewTeam($user));
        Gate::define('workforce360.viewMember', fn (User $user, User $member): bool => app($workforce360Policy)->viewMember($user, $member));
        Gate::define('workforce360.viewSelf', fn (User $user): bool => app($workforce360Policy)->viewSelf($user));

        Gate::policy(SettingProduct::class, SettingPolicy::class);
        Gate::policy(SettingSource::class, SettingPolicy::class);
        Gate::policy(DeviceModel::class, SettingPolicy::class);
        Gate::policy(SystemSetting::class, SystemSettingPolicy::class);
        Gate::policy(IraMemory::class, IraMemoryPolicy::class);

        Paginator::useBootstrapFive();

        View::composer(['layouts.app', 'layouts.partials.navbar'], function ($view): void {
            $view->with('performanceRuntime', app(PerformanceRuntimeConfig::class)->forBlade());
        });

        View::composer([
            'layouts.app',
            'layouts.partials.sidebar',
            'layouts.partials.navbar',
        ], function ($view): void {
            $view->with('isMobileLeaveOnly', app(MobileLeaveOnlyAccess::class)->applies());
        });

        View::composer('layouts.partials.sidebar', function ($view): void {
            if (! config('whatsapp_cloud.enabled')) {
                $view->with('whatsappSidebarNeedsReplyDot', false);
            } else {
                $view->with(
                    'whatsappSidebarNeedsReplyDot',
                    app(WhatsAppCloudInboxService::class)->sidebarShowsNeedsReplyDot(),
                );
            }

            $view->with(
                'emailSidebarNeedsReplyDot',
                app(EmailInboxService::class)->sidebarShowsNeedsReplyDot(),
            );
        });

        View::composer('layouts.partials.navbar', function ($view): void {
            $user = auth()->user();

            if ($user === null) {
                return;
            }

            $unreadCount = $user->unreadNotifications()->count();
            $todoNavbarBadgeCounts = $user->can('viewAny', Todo::class)
                ? TodoNavbarBadgeCounts::forUser($user)
                : ['open_count' => 0, 'overdue_count' => 0];

            $view->with([
                'todoNavbarOpenCount' => $todoNavbarBadgeCounts['open_count'],
                'todoNavbarOverdueCount' => $todoNavbarBadgeCounts['overdue_count'],
                'notificationUnreadCount' => $unreadCount,
                'notificationUnreadBadge' => match (true) {
                    $unreadCount <= 0 => null,
                    $unreadCount > 99 => '99+',
                    default => (string) $unreadCount,
                },
                'latestNotifications' => NotificationBellPreview::latestForUser($user),
                'categoryMapper' => new NotificationCategoryMapper,
            ]);
        });

        View::composer([
            'layouts.partials.version-footer',
            'layouts.partials.whats-new-modal',
        ], function ($view): void {
            $versionService = app(VersionService::class);

            $view->with([
                'applicationLabel' => $versionService->applicationLabel(),
                'shortVersionLabel' => $versionService->shortVersionLabel(),
                'buildLabel' => $versionService->buildLabel(),
                'footerTitle' => $versionService->footerTitle(),
            ]);
        });

        View::composer('layouts.partials.whats-new-modal', function ($view): void {
            $changelogService = app(ChangelogService::class);

            $view->with([
                'changelogEntries' => $changelogService->currentReleaseEntries(),
                'missingReleaseNotesMessage' => $changelogService->missingReleaseNotesMessage(),
            ]);
        });

        View::composer('emails.layouts.master', function ($view): void {
            $view->with(app(SupportContactResolver::class)->mergeIntoVariables($view->getData()));
        });
    }

    private function validateInteraktTemplateConfiguration(): void
    {
        $this->app->booted(function (): void {
            try {
                $this->app->make(InteraktTemplateConfigurationValidator::class)->logValidationSummaryOnce();
            } catch (\Throwable) {
                //
            }
        });
    }

    private function applySupportContactConfiguration(): void
    {
        $this->app->booted(function (): void {
            try {
                $this->app->make(SupportContactConfiguration::class)->applyToConfig();
            } catch (\Throwable) {
                //
            }
        });
    }

    private function applyApplicationTimezone(): void
    {
        $this->app->booted(function (): void {
            try {
                $timezone = $this->app->make(SettingService::class)->get('general.timezone');

                if (is_string($timezone) && $timezone !== '') {
                    config(['app.timezone' => $timezone]);
                    date_default_timezone_set($timezone);
                }
            } catch (\Throwable) {
                //
            }
        });
    }

    private function shouldBindWhitebooksEInvoiceGateway(): bool
    {
        return (string) config('statutory_invoices.einvoice.provider', 'none') === 'whitebooks';
    }

    private function shouldBindHttpShiprocket(): bool
    {
        if (! (bool) config('shipping.enabled')) {
            return false;
        }

        if ((string) config('shipping.provider') !== 'shiprocket') {
            return false;
        }

        if (! (bool) config('shipping.http_enabled')) {
            return false;
        }

        $email = trim((string) config('shipping.api_email'));
        $password = trim((string) config('shipping.api_password'));

        return $email !== '' && $password !== '';
    }
}
