<?php

namespace App\Services;

use App\Data\AI\AIContextBuildSnapshot;
use App\Data\AI\AIWorkbenchDTO;
use App\Data\AI\CustomerJourneyBuildContext;
use App\Data\AI\IRAExecutiveSummaryDTO;
use App\Data\Customer360\Intelligence\CaseIntelligenceSnapshot;
use App\Data\Timeline\BusinessTimelineViewModel;
use App\Data\TimelineViewModel;
use App\Enums\ApprovedRefundMethod;
use App\Enums\CommercialState;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Enums\SupportAppointmentStatus;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\AI\AIService;
use App\Services\AI\AIWorkbenchService;
use App\Services\AI\CustomerScopeQueryCache;
use App\Services\AI\IRAExecutiveSummaryService;
use App\Services\Bonvoice\BonvoiceCustomerCallService;
use App\Services\Bonvoice\BonvoiceCustomerContactIntelligenceService;
use App\Services\Commercial\CommercialStateResolver;
use App\Services\CommunicationActions\CommunicationActionEligibilityService;
use App\Services\ConversationWorkspace\ConversationWorkspaceModeResolver;
use App\Services\ConversationWorkspace\ConversationWorkspaceSessionService;
use App\Services\Customer360\Customer360ActionVisibilityService;
use App\Services\CustomerOrderHistory\CustomerOrderHistoryService;
use App\Services\Customer360\Customer360MissingInvoiceReasonPresenter;
use App\Services\Customer360\Customer360RecentCommunicationService;
use App\Services\Customer360\Customer360StatutoryInvoicePresenter;
use App\Services\Customer360\Customer360StatutoryMintOutboxPresenter;
use App\Services\Customer360\Intelligence\CaseIntelligenceEngine;
use App\Services\HistoricalInvoice\HistoricalInvoiceLookupService;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\IncomingEmailWorkspaceReadState;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\Inquiry\InquiryOrderLinkEligibilityService;
use App\Services\Interakt\CustomerNotRespondingEligibilityService;
use App\Services\Interakt\RequestCorrectSerialCommunicationHistoryService;
use App\Services\Interakt\RequestCorrectSerialEligibilityService;
use App\Services\Interakt\RequestSerialCommunicationHistoryService;
use App\Services\Interakt\RequestSerialNumberEligibilityService;
use App\Services\Operations\OperationsAdvisorService;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Services\RadiumBox\RadiumBoxSyncTimelineService;
use App\Services\StatutoryInvoice\CommerceOrderBuyerGstVerificationService;
use App\Services\Timeline\Customer360TimelineService;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use App\Support\AppDateFormatter;
use App\Support\Commercial\CommercialStatePresenter;
use App\Support\ConversationWorkspace\ConversationWorkspacePresenter;
use App\Support\Customer360\CaseIntelligenceAssembler;
use App\Support\Customer360\CaseIntelligenceV2OverviewPresenter;
use App\Support\Customer360\Customer360CommunicationActionStatusPresenter;
use App\Support\Customer360\Customer360CommunicationSectionPresenter;
use App\Support\Customer360\Customer360ConversationFeedPresenter;
use App\Support\Customer360\Customer360HealthCardPresenter;
use App\Support\Customer360\Customer360InsightsPresenter;
use App\Support\Customer360\Customer360IraAdvisorPresenter;
use App\Support\Customer360\Customer360IraPanelPresenter;
use App\Support\Customer360\Customer360OverflowMenuPresenter;
use App\Support\Customer360\Journey\CustomerJourneyBuilder;
use App\Support\Customer360\RdServiceStatusResolver;
use App\Support\Customer360\ScheduledSupportAppointmentContext;
use App\Support\DeviceModelFormatter;
use App\Support\Finance\FinanceAccess;
use App\Support\Finance\WalletLedgerAccess;
use App\Support\HardwareFulfilment\HardwareFulfilmentCustomer360Presenter;
use App\Support\HardwareFulfilment\HardwareShipmentJourneyPresenter;
use App\Support\RadiumBox\RadiumBoxSyncErrorFormatter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;

class Customer360Service
{
    public function __construct(
        private readonly Customer360TimelineService $customer360TimelineService,
        private readonly RadiumBoxOrderEnrichmentSyncStore $enrichmentSyncStore,
        private readonly RadiumBoxSyncTimelineService $syncTimelineService,
        private readonly RadiumBoxSyncErrorFormatter $syncErrorFormatter,
        private readonly RequestSerialNumberEligibilityService $requestSerialEligibilityService,
        private readonly RequestCorrectSerialEligibilityService $requestCorrectSerialEligibilityService,
        private readonly CustomerNotRespondingEligibilityService $customerNotRespondingEligibilityService,
        private readonly InquiryOrderLinkEligibilityService $inquiryOrderLinkEligibilityService,
        private readonly RequestSerialCommunicationHistoryService $requestSerialCommunicationHistoryService,
        private readonly RequestCorrectSerialCommunicationHistoryService $requestCorrectSerialCommunicationHistoryService,
        private readonly IncidentWaitingStateService $waitingStateService,
        private readonly AIService $aiService,
        private readonly OperationsAdvisorService $operationsAdvisorService,
        private readonly AIWorkbenchService $aiWorkbenchService,
        private readonly IRAExecutiveSummaryService $executiveSummaryService,
        private readonly BonvoiceCustomerCallService $bonvoiceCustomerCallService,
        private readonly BonvoiceCustomerContactIntelligenceService $bonvoiceContactIntelligenceService,
        private readonly Customer360ActionVisibilityService $actionVisibilityService,
        private readonly RdServiceStatusResolver $rdServiceStatusResolver,
        private readonly ScheduledSupportAppointmentContext $scheduledSupportAppointmentContext,
        private readonly CustomerJourneyBuilder $customerJourneyBuilder,
        private readonly Customer360HealthCardPresenter $healthCardPresenter,
        private readonly Customer360InsightsPresenter $insightsPresenter,
        private readonly Customer360IraAdvisorPresenter $iraAdvisorPresenter,
        private readonly Customer360IraPanelPresenter $iraPanelPresenter,
        private readonly CaseIntelligenceAssembler $caseIntelligenceAssembler,
        private readonly CaseIntelligenceV2OverviewPresenter $caseIntelligenceV2OverviewPresenter,
        private readonly CommunicationActionEligibilityService $communicationActionEligibilityService,
        private readonly Customer360CommunicationActionStatusPresenter $communicationActionStatusPresenter,
        private readonly Customer360RecentCommunicationService $recentCommunicationService,
        private readonly CaseIntelligenceEngine $caseIntelligenceEngine,
        private readonly CommercialStateResolver $commercialStateResolver,
        private readonly CommercialStatePresenter $commercialStatePresenter,
        private readonly ConversationWorkspaceModeResolver $conversationWorkspaceModeResolver,
        private readonly ConversationWorkspaceSessionService $conversationWorkspaceSessionService,
        private readonly ConversationWorkspacePresenter $conversationWorkspacePresenter,
    ) {}

    /**
     * @param  array{live_incoming_call?: bool, call_id?: string|null, historical_invoice?: string|null}  $context
     * @return array<string, mixed>
     */
    public function drawerData(Incident $incident, array $context = []): array
    {
        $data = $this->buildDrawerData($incident);
        $data['conversationWorkspace'] = $this->conversationWorkspacePayload($incident, $data, $context);

        $user = auth()->user();
        $data['emailUnreadCount'] = $user instanceof User
            ? app(IncomingEmailWorkspaceReadState::class)->unreadInboundCount($incident, $user)
            : 0;
        $data['emailThreadUrl'] = route('dashboard.service-cases.email-thread', $incident);
        $data['emailThreadReadUrl'] = route('dashboard.service-cases.email-thread.read', $incident);
        $data['communicationSection'] = app(Customer360CommunicationSectionPresenter::class)
            ->forIncident($incident, $user instanceof User ? $user : null);
        $data['conversationFeed'] = app(Customer360ConversationFeedPresenter::class)
            ->forIncident($incident, $user instanceof User ? $user : null);
        $data['historicalInvoice'] = $this->historicalInvoiceCard(
            $incident,
            is_string($context['historical_invoice'] ?? null) ? $context['historical_invoice'] : null,
            $user instanceof User ? $user : null,
        );
        $data['statutoryInvoices'] = app(Customer360StatutoryInvoicePresenter::class)
            ->forIncident($incident, $user instanceof User ? $user : null);
        $data['statutoryMintOutbox'] = app(Customer360StatutoryMintOutboxPresenter::class)
            ->forIncident($incident, $user instanceof User ? $user : null);
        $commerceOrder = $this->commerceOrderForIncident($incident);
        $data['buyerGstVerification'] = $commerceOrder !== null
            ? app(CommerceOrderBuyerGstVerificationService::class)->customer360Summary($commerceOrder)
            : null;
        $data['missingInvoiceReason'] = ($data['statutoryInvoices'] ?? []) === []
            ? app(Customer360MissingInvoiceReasonPresenter::class)->forIncident(
                $incident,
                $commerceOrder,
                is_array($data['statutoryMintOutbox'] ?? null) ? $data['statutoryMintOutbox'] : null,
            )
            : null;

        $data['whatsappCloudInboxUrl'] = $this->whatsappCloudInboxUrlForIncident($incident, $data['order'] ?? null);

        $drawerOrder = $data['order'] ?? $incident->order;
        $customerPhone = trim((string) ($drawerOrder?->customer_phone ?? ''));
        $customerEmail = trim((string) ($drawerOrder?->customer_email ?? ''));
        $data['whatsappUnrepliedCount'] = app(WhatsAppCloudInboxService::class)
            ->unrepliedThreadCountForCustomerPhone($customerPhone !== '' ? $customerPhone : null);
        $inboxEmailUnreplied = app(EmailInboxService::class)
            ->unrepliedThreadCountForCustomerEmail($customerEmail !== '' ? $customerEmail : null);
        $data['emailUnrepliedCount'] = $inboxEmailUnreplied > 0
            ? $inboxEmailUnreplied
            : (int) ($data['emailUnreadCount'] ?? 0);
        $data['totalOrdersCount'] = (int) (($data['summary']['total_orders'] ?? 0));

        return $data;
    }

    private function commerceOrderForIncident(Incident $incident): ?CommerceOrder
    {
        $sourceId = trim((string) ($incident->order?->order_id ?? ''));
        if ($sourceId === '') {
            return null;
        }

        return CommerceOrder::query()
            ->where(function ($query) use ($sourceId): void {
                $query->where('source_id', $sourceId)
                    ->orWhere('source_order_id', $sourceId);
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDrawerData(Incident $incident): array
    {
        $incident->loadMissing([
            'order.deviceModel',
            'activeWaitingState',
            'assignee',
        ]);

        if ($incident->isActive()) {
            $incident->loadMissing([
                'supportAppointments' => fn ($query) => $query
                    ->where('status', SupportAppointmentStatus::Scheduled)
                    ->latest('preferred_date')
                    ->latest('id'),
            ]);
        }

        $actionVisibility = $this->actionVisibilityService->forIncident($incident, auth()->user());
        $order = $incident->order;
        $communicationActionStatuses = $this->communicationActionStatusPresenter->forIncident(
            $incident,
            auth()->user(),
        );

        if ($order === null) {
            return array_merge($this->emptyDrawerData($incident), [
                'canRequestSerialNumber' => $actionVisibility['canRequestSerialNumber'],
                'canRequestCorrectSerial' => $actionVisibility['canRequestCorrectSerial'],
                'canCustomerNotResponding' => $actionVisibility['canCustomerNotResponding'],
                'canLinkOrder' => $actionVisibility['canLinkOrder'],
                'canCorrectCustomerDetails' => $actionVisibility['canCorrectCustomerDetails'],
                'canCorrectSerialNumber' => $actionVisibility['canCorrectSerialNumber'],
                'canCorrectDeviceModel' => $actionVisibility['canCorrectDeviceModel'],
                'canCorrectDeviceIdentity' => $actionVisibility['canCorrectDeviceIdentity'],
                'correctCustomerDetailsEligibility' => $actionVisibility['correctCustomerDetailsEligibility'],
                'correctSerialNumberEligibility' => $actionVisibility['correctSerialNumberEligibility'],
                'correctDeviceModelEligibility' => $actionVisibility['correctDeviceModelEligibility'],
                'correctDeviceIdentityEligibility' => $actionVisibility['correctDeviceIdentityEligibility'],
                'showIdentityCorrectionActions' => $actionVisibility['showIdentityCorrectionActions'],
                'isWaitingForCustomer' => $actionVisibility['isWaitingForCustomer'],
                'hideWorkflowActions' => $actionVisibility['hideWorkflowActions'],
                'hasRecommendedActions' => $actionVisibility['hasRecommendedActions'],
                'communicationActions' => $this->communicationActionEligibilityService->menuItems($incident, auth()->user()),
                'communicationActionStatuses' => $communicationActionStatuses,
            ], $this->overflowMenuPayload(
                incident: $incident,
                order: null,
                actionVisibility: $actionVisibility,
            ));
        }

        $fullModelName = $order->displayDeviceModelName();
        $enrichmentMetadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $customer = $this->customerSection($order);
        $activeServices = $this->activeServices($incident, $order, $enrichmentMetadata);
        $scopeCache = new CustomerScopeQueryCache($order->customer_phone);
        $summary = $scopeCache->customerSummary();
        $customerOrdersMenu = ((int) ($summary['total_orders'] ?? 0)) >= 2
            ? $scopeCache->customerOrdersList((int) $order->id)
            : ['items' => [], 'overflow' => 0];
        $waitingStateCard = $this->waitingStateService->customer360Card($incident);
        $serialRequestState = $this->serialRequestState($order);
        $correctSerialRequestState = $this->correctSerialRequestState($order);
        $supportAppointments = $incident->isActive()
            ? $incident->supportAppointments
            : collect();

        return [
            'incident' => $incident,
            'order' => $order,
            'customer' => $customer,
            'device' => $this->deviceSection($order, $fullModelName, $incident),
            'sync_history' => $this->syncTimelineService->forOrder($order),
            'activeServices' => $activeServices,
            'summary' => $summary,
            'customerOrdersList' => $customerOrdersMenu['items'],
            'customerOrdersOverflow' => $customerOrdersMenu['overflow'],
            'healthCard' => $this->healthCard($order, $customer, $activeServices, $summary),
            'commercialState' => $this->commercialStateViewData($incident),
            'canRequestSerialNumber' => $actionVisibility['canRequestSerialNumber'],
            'canRequestCorrectSerial' => $actionVisibility['canRequestCorrectSerial'],
            'canCustomerNotResponding' => $actionVisibility['canCustomerNotResponding'],
            'canLinkOrder' => $actionVisibility['canLinkOrder'],
            'canCorrectCustomerDetails' => $actionVisibility['canCorrectCustomerDetails'],
            'canCorrectSerialNumber' => $actionVisibility['canCorrectSerialNumber'],
            'canCorrectDeviceModel' => $actionVisibility['canCorrectDeviceModel'],
            'canCorrectDeviceIdentity' => $actionVisibility['canCorrectDeviceIdentity'],
            'correctCustomerDetailsEligibility' => $actionVisibility['correctCustomerDetailsEligibility'],
            'correctSerialNumberEligibility' => $actionVisibility['correctSerialNumberEligibility'],
            'correctDeviceModelEligibility' => $actionVisibility['correctDeviceModelEligibility'],
            'correctDeviceIdentityEligibility' => $actionVisibility['correctDeviceIdentityEligibility'],
            'showIdentityCorrectionActions' => $actionVisibility['showIdentityCorrectionActions'],
            'isWaitingForCustomer' => $actionVisibility['isWaitingForCustomer'],
            'hideWorkflowActions' => $actionVisibility['hideWorkflowActions'],
            'hasRecommendedActions' => $actionVisibility['hasRecommendedActions'],
            'serialRequestState' => $serialRequestState,
            'correctSerialRequestState' => $correctSerialRequestState,
            'waitingStateCard' => $waitingStateCard,
            'supportAppointments' => $supportAppointments,
            'hardwareFulfilment' => $hardwareFulfilment = app(HardwareFulfilmentCustomer360Presenter::class)
                ->present($order, auth()->user(), $incident),
            'shipmentJourney' => is_array($hardwareFulfilment)
                ? ($hardwareFulfilment['journey'] ?? null)
                : ($order->isProductOrder()
                    ? app(HardwareShipmentJourneyPresenter::class)->fromOrder($order)
                    : null),
            'isProductOrder' => $order->isProductOrder(),
            'isHardwareOrder' => $order->isProductOrder(),
            'timelineTabUrl' => route('dashboard.service-cases.customer-360.timeline', $incident).'?tab=1',
            'canViewWalletLedger' => WalletLedgerAccess::allows(auth()->user()),
            'walletTabUrl' => WalletLedgerAccess::allows(auth()->user())
                ? route('dashboard.service-cases.customer-360.wallet-ledger', $incident).'?tab=1'
                : null,
            'communicationActions' => $this->communicationActionEligibilityService->menuItems($incident, auth()->user()),
            'communicationActionStatuses' => $communicationActionStatuses,
            'customerOrderHistory' => auth()->user()?->can('orders.view')
                ? app(CustomerOrderHistoryService::class)->historyForContext(
                    phone: $order->customer_phone,
                    email: $order->customer_email,
                    highlightOrderDbId: $order->id,
                )
                : null,
            ...$this->overflowMenuPayload(
                $incident,
                $order,
                $serialRequestState,
                $correctSerialRequestState,
                $supportAppointments,
                $actionVisibility,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $drawerData
     * @param  array{live_incoming_call?: bool, call_id?: string|null}  $context
     * @return array<string, mixed>|null
     */
    private function conversationWorkspacePayload(Incident $incident, array $drawerData, array $context): ?array
    {
        $order = $drawerData['order'] ?? $incident->order;

        if (! $this->conversationWorkspaceModeResolver->isActive($incident, $order instanceof Order ? $order : null, $context)) {
            return null;
        }

        $session = $this->conversationWorkspaceSessionService->firstOrCreateForIncident(
            $incident,
            auth()->user(),
            isset($context['call_id']) && is_string($context['call_id']) ? $context['call_id'] : null,
        );

        return $this->conversationWorkspacePresenter->present(
            incident: $incident,
            order: $order,
            sessionView: $this->conversationWorkspaceSessionService->viewModel($session),
            canLinkOrder: (bool) ($drawerData['canLinkOrder'] ?? false),
            callId: isset($context['call_id']) && is_string($context['call_id']) ? $context['call_id'] : null,
            viewer: auth()->user(),
        );
    }

    /**
     * @param  array{requested?: bool, requested_at_label?: string|null}  $serialRequestState
     * @param  array{requested?: bool, requested_at_label?: string|null}  $correctSerialRequestState
     * @param  array<string, mixed>|null  $actionVisibility
     * @return array{
     *     overflowMenuGroups: list<array{label: string, items: list<array<string, mixed>>}>,
     *     paletteActions: list<array<string, mixed>>,
     * }
     */
    private function overflowMenuPayload(
        Incident $incident,
        ?Order $order,
        array $serialRequestState = ['requested' => false],
        array $correctSerialRequestState = ['requested' => false],
        $supportAppointments = null,
        ?array $actionVisibility = null,
    ): array {
        $user = auth()->user();

        if ($user === null) {
            return [
                'overflowMenuGroups' => [],
                'paletteActions' => [],
            ];
        }

        $emailUnreadCount = app(IncomingEmailWorkspaceReadState::class)->unreadInboundCount($incident, $user);
        $emailThreadUrl = route('dashboard.service-cases.email-thread', $incident);
        $emailThreadReadUrl = route('dashboard.service-cases.email-thread.read', $incident);

        $overflowMenu = app(Customer360OverflowMenuPresenter::class)->build(
            $incident,
            $user,
            $order,
            $serialRequestState,
            $correctSerialRequestState,
            $supportAppointments ?? collect(),
            $actionVisibility,
            $emailUnreadCount,
            $emailThreadUrl,
            $emailThreadReadUrl,
        );

        return [
            'overflowMenuGroups' => $overflowMenu['groups'],
            'paletteActions' => $overflowMenu['paletteActions'],
        ];
    }

    /**
     * @return array{html: string}
     */
    public function executiveSummaryPayload(Incident $incident): array
    {
        $incident->loadMissing(['order.deviceModel', 'activeWaitingState', 'assignee']);
        $order = $incident->order;

        if ($order === null) {
            return ['html' => ''];
        }

        $snapshot = $this->caseIntelligenceSnapshot($incident);
        $canRequestCorrectSerial = $this->requestCorrectSerialEligibilityService->canShowAction($incident);
        $correctSerialRequestState = $this->correctSerialRequestState($order);
        $translateUrl = route('dashboard.service-cases.customer-360.executive-summary.translate', $incident);

        if ($snapshot !== null) {
            $iraPanel = $this->iraPanelPresenter->present(
                snapshot: $snapshot,
                incident: $incident,
                canRequestCorrectSerial: $canRequestCorrectSerial,
                correctSerialRequestState: $correctSerialRequestState,
                translateUrl: $translateUrl,
                workbench: $this->aiWorkbenchService->fromSnapshot($snapshot),
            );

            if ($this->caseIntelligenceAssembler->enabled()) {
                $aggregate = $this->caseIntelligenceAssembler->fromSnapshot($snapshot, $incident);
                $iraV2 = $this->caseIntelligenceV2OverviewPresenter->present(
                    $aggregate,
                    $incident,
                    $iraPanel,
                );

                return [
                    'html' => view('customer-360.partials.executive-summary', [
                        'incident' => $incident,
                        'iraPanel' => null,
                        'iraV2' => $iraV2,
                    ])->render(),
                ];
            }
        } else {
            $executiveSummary = $this->legacyExecutiveSummary($incident);

            if ($executiveSummary === null) {
                return ['html' => ''];
            }

            $iraPanel = $this->iraPanelPresenter->presentFromExecutiveSummary(
                executiveSummary: $executiveSummary,
                incident: $incident,
                evidenceItems: null,
                canRequestCorrectSerial: $canRequestCorrectSerial,
                correctSerialRequestState: $correctSerialRequestState,
                translateUrl: $translateUrl,
            );
        }

        return [
            'html' => view('customer-360.partials.executive-summary', [
                'incident' => $incident,
                'iraPanel' => $iraPanel,
                'iraV2' => null,
            ])->render(),
        ];
    }

    /**
     * Legacy executive-summary assembly path (pre CaseIntelligenceEngine).
     * Kept for instant rollback via ira.case_intelligence_engine.enabled=false.
     */
    private function legacyExecutiveSummary(Incident $incident): ?IRAExecutiveSummaryDTO
    {
        $order = $incident->order;

        if ($order === null) {
            return null;
        }

        $enrichmentMetadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $activeServices = $this->activeServices($incident, $order, $enrichmentMetadata);
        $scopeCache = new CustomerScopeQueryCache($order->customer_phone);
        $summary = $scopeCache->customerSummary();
        $timeline = $this->customer360TimelineService->forOrder($order);
        $waitingStateCard = $this->waitingStateService->customer360Card($incident);
        $supportAppointment = $this->scheduledSupportAppointmentContext->forIncident($incident);
        $customerJourney = $this->customerJourneyBuilder->forIncident($incident, new CustomerJourneyBuildContext(
            incident: $incident,
            waitingState: $waitingStateCard,
            supportAppointment: $supportAppointment,
            timeline: $timeline,
        ));
        $snapshot = new AIContextBuildSnapshot(
            customerSummary: $summary,
            activeServices: $activeServices,
            enrichmentMetadata: $enrichmentMetadata,
            timeline: $timeline,
            waitingStateCard: $waitingStateCard,
            supportAppointment: $supportAppointment,
            customerJourney: $customerJourney,
        );
        $aiBundle = $this->aiService->buildBundle($incident, $snapshot, $scopeCache);
        $operationsAdvisorInsights = $this->operationsAdvisorService->incidentInsightsFromBundle($incident, $aiBundle, $snapshot);

        return $this->executiveSummaryService->buildFromBundle(
            $incident,
            $aiBundle,
            $snapshot,
            $operationsAdvisorInsights,
        );
    }

    /**
     * @return array{timeline: TimelineViewModel|BusinessTimelineViewModel, html: string, business: bool}
     */
    public function timelineTabPayload(Incident $incident, int $offset = 0, ?string $query = null): array
    {
        $incident->loadMissing('order');
        $timelineUrl = route('dashboard.service-cases.customer-360.timeline', $incident);
        $businessEnabled = (bool) config('ira.business_timeline.enabled', true);

        if ($businessEnabled) {
            $viewModel = $this->customer360TimelineService->businessForIncident(
                $incident,
                $offset,
                null,
                $query,
            );

            return [
                'timeline' => $viewModel,
                'business' => true,
                'html' => view('customer-360.partials.timeline-tab', [
                    'timeline' => $viewModel,
                    'businessTimeline' => true,
                    'timelineLoadMoreUrl' => $timelineUrl,
                    'timelineRefreshUrl' => $timelineUrl,
                    'timelineQuery' => $query,
                ])->render(),
            ];
        }

        $viewModel = $this->customer360TimelineService->forIncident($incident, $offset);

        return [
            'timeline' => $viewModel,
            'business' => false,
            'html' => view('customer-360.partials.timeline-tab', [
                'timeline' => $viewModel,
                'businessTimeline' => false,
                'timelineLoadMoreUrl' => $timelineUrl,
                'timelineRefreshUrl' => $timelineUrl,
                'timelineQuery' => null,
            ])->render(),
        ];
    }

    /**
     * @return array{timeline: TimelineViewModel|BusinessTimelineViewModel, html: string, business: bool}
     */
    public function timelinePayload(Incident $incident, int $offset = 0, ?string $query = null): array
    {
        $businessEnabled = (bool) config('ira.business_timeline.enabled', true);
        $timelineUrl = route('dashboard.service-cases.customer-360.timeline', $incident);

        if ($businessEnabled) {
            $viewModel = $this->customer360TimelineService->businessForIncident(
                $incident,
                $offset,
                null,
                $query,
            );

            return [
                'timeline' => $viewModel,
                'business' => true,
                'html' => view('customer-360.partials.timeline-section', [
                    'viewModel' => $viewModel,
                    'businessTimeline' => true,
                    'loadMoreUrl' => $timelineUrl,
                    'timelineRefreshUrl' => $timelineUrl,
                    'timelineQuery' => $query,
                ])->render(),
            ];
        }

        $viewModel = $this->customer360TimelineService->forIncident($incident, $offset);

        return [
            'timeline' => $viewModel,
            'business' => false,
            'html' => view('customer-360.partials.timeline-section', [
                'viewModel' => $viewModel,
                'businessTimeline' => false,
                'loadMoreUrl' => $timelineUrl,
                'timelineRefreshUrl' => $timelineUrl,
                'timelineQuery' => null,
            ])->render(),
        ];
    }

    /**
     * @return array{html: string, workbench: AIWorkbenchDTO}
     */
    public function aiTabPayload(Incident $incident): array
    {
        $incident->loadMissing(['order.deviceModel', 'activeWaitingState', 'assignee']);
        $order = $incident->order;

        if ($order === null) {
            $aiBundle = $this->aiService->buildBundle($incident);
            $workbench = $this->aiWorkbenchService->buildFromBundle($incident, $aiBundle);

            return [
                'html' => view('customer-360.partials.ai-tab', [
                    'incident' => $incident,
                    'aiAssistant' => $aiBundle->response,
                    'operationsAdvisorInsights' => [],
                    'aiWorkbench' => $workbench,
                ])->render(),
                'workbench' => $workbench,
            ];
        }

        $intelligence = $this->caseIntelligenceSnapshot($incident);

        if ($intelligence !== null) {
            $workbench = $this->aiWorkbenchService->fromSnapshot($intelligence);

            return [
                'html' => view('customer-360.partials.ai-tab', [
                    'incident' => $incident,
                    'aiAssistant' => $intelligence->aiBundle->response,
                    'operationsAdvisorInsights' => $intelligence->operationsAdvisorInsights,
                    'aiWorkbench' => $workbench,
                ])->render(),
                'workbench' => $workbench,
            ];
        }

        return $this->legacyAiTabPayload($incident);
    }

    public function refreshAiWorkbench(Incident $incident): AIWorkbenchDTO
    {
        $incident->loadMissing(['order.deviceModel', 'activeWaitingState', 'assignee']);

        if ($this->caseIntelligenceEngine->enabled()) {
            $this->caseIntelligenceEngine->forget($incident);
            $snapshot = $this->caseIntelligenceEngine->build($incident, force: true);

            if ($snapshot !== null) {
                return $this->aiWorkbenchService->fromSnapshot($snapshot);
            }
        }

        $bundle = $this->aiService->buildBundle($incident);

        return $this->aiWorkbenchService->buildFromBundle($incident, $bundle);
    }

    /**
     * Shared request-scoped intelligence snapshot when the engine flag is enabled.
     */
    private function caseIntelligenceSnapshot(Incident $incident): ?CaseIntelligenceSnapshot
    {
        if (! $this->caseIntelligenceEngine->enabled()) {
            return null;
        }

        return $this->caseIntelligenceEngine->build($incident);
    }

    /**
     * @return array{html: string, workbench: AIWorkbenchDTO}
     */
    private function legacyAiTabPayload(Incident $incident): array
    {
        $order = $incident->order;
        $enrichmentMetadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $activeServices = $this->activeServices($incident, $order, $enrichmentMetadata);
        $scopeCache = new CustomerScopeQueryCache($order->customer_phone);
        $summary = $scopeCache->customerSummary();
        $timeline = $this->customer360TimelineService->forOrder($order);
        $waitingStateCard = $this->waitingStateService->customer360Card($incident);
        $supportAppointment = $this->scheduledSupportAppointmentContext->forIncident($incident);
        $customerJourney = $this->customerJourneyBuilder->forIncident($incident, new CustomerJourneyBuildContext(
            incident: $incident,
            waitingState: $waitingStateCard,
            supportAppointment: $supportAppointment,
            timeline: $timeline,
        ));
        $snapshot = new AIContextBuildSnapshot(
            customerSummary: $summary,
            activeServices: $activeServices,
            enrichmentMetadata: $enrichmentMetadata,
            timeline: $timeline,
            waitingStateCard: $waitingStateCard,
            supportAppointment: $supportAppointment,
            customerJourney: $customerJourney,
        );
        $aiBundle = $this->aiService->buildBundle($incident, $snapshot, $scopeCache);
        $operationsAdvisorInsights = $this->operationsAdvisorService->incidentInsightsFromBundle($incident, $aiBundle, $snapshot);
        $workbench = $this->aiWorkbenchService->buildFromBundle($incident, $aiBundle);

        return [
            'html' => view('customer-360.partials.ai-tab', [
                'incident' => $incident,
                'aiAssistant' => $aiBundle->response,
                'operationsAdvisorInsights' => $operationsAdvisorInsights,
                'aiWorkbench' => $workbench,
            ])->render(),
            'workbench' => $workbench,
        ];
    }

    /**
     * @return array{device: array<string, mixed>, sync_history: list<array<string, mixed>>}
     */
    public function devicePayload(Incident $incident): array
    {
        $incident->loadMissing('order.deviceModel');
        $order = $incident->order;

        if ($order === null) {
            return [
                'device' => [],
                'sync_history' => [],
            ];
        }

        return [
            'device' => $this->deviceSection($order, $order->displayDeviceModelName(), $incident),
            'sync_history' => $this->syncTimelineService->forOrder($order),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function customerSection(Order $order): array
    {
        return [
            'name' => $order->customer_name,
            'mobile' => $order->customer_phone,
            'email' => $order->customer_email,
            'city' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deviceSection(Order $order, ?string $fullModelName, Incident $incident): array
    {
        $syncStatus = $this->enrichmentSyncStore->status($order->id);
        $metadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $displaySerial = app(\App\Support\Orders\OrderCommerceDisplaySerialResolver::class)
            ->displaySerialForOrder($order);
        $hasSerial = filled($displaySerial);
        $lastAttemptAt = $this->resolveLastAttemptAt($order);

        $lastSyncedAt = $order->radiumbox_last_sync_at;

        return [
            'model_short' => DeviceModelFormatter::shortDisplay($fullModelName),
            'model_canonical' => $fullModelName,
            'product_name' => $order->isInquiryOrder()
                ? null
                : (filled($order->product_name) ? $order->product_name : $fullModelName),
            'service_plan' => $this->servicePlanLabel($order),
            'serial_number' => $displaySerial,
            'serial_sync_status' => $syncStatus->value,
            'sync_status_label' => $syncStatus->label(),
            'sync_attempts' => $this->enrichmentSyncStore->attemptCount($order->id),
            'last_sync_at' => AppDateFormatter::format($lastSyncedAt, 'd M Y h:i A'),
            'last_attempt_at' => $lastAttemptAt,
            'last_sync_error' => $this->syncErrorFormatter->friendlyMessage(
                $order->radiumbox_last_sync_error,
                metadata: $metadata,
            ),
            'show_sync_diagnostics' => ! $order->isInquiryOrder() && ! $hasSerial,
            'show_sync_freshness' => ! $order->isInquiryOrder()
                && $hasSerial
                && $syncStatus === RadiumBoxEnrichmentSyncStatus::Synced,
            'last_synced_label' => $this->resolveLastSyncedLabel($lastSyncedAt),
            'last_synced_relative' => AppDateFormatter::timelineRelative($lastSyncedAt),
            'last_synced_tooltip' => AppDateFormatter::datetime($lastSyncedAt),
            'should_poll_sync' => ! $order->isInquiryOrder()
                && ! $hasSerial
                && $syncStatus === RadiumBoxEnrichmentSyncStatus::Pending,
            'device_refresh_url' => route('dashboard.service-cases.customer-360.device', $incident),
            'can_manual_sync' => $this->canManualRadiumBoxSync($order, $syncStatus),
            'manual_sync_url' => route('dashboard.service-cases.customer-360.radiumbox-sync', $incident),
            'order_id' => $order->isInquiryOrder() ? null : $order->order_id,
            'is_inquiry' => $order->isInquiryOrder(),
            'case_reference' => $order->isInquiryOrder() ? $incident->display_reference : null,
            'is_legacy_imported' => $order->isLegacyImported(),
            'legacy_import_tooltip' => $order->legacyImportTooltipTitle(),
            'service_reference' => $order->transaction_id,
        ];
    }

    private function resolveLastSyncedLabel(?Carbon $lastSyncedAt): ?string
    {
        if ($lastSyncedAt === null) {
            return null;
        }

        $localized = AppDateFormatter::inAppTimezone($lastSyncedAt);

        if ($localized === null) {
            return null;
        }

        if ($localized->isToday()) {
            return 'Today at '.$localized->format('h:i A');
        }

        if ($localized->isYesterday()) {
            return 'Yesterday at '.$localized->format('h:i A');
        }

        return AppDateFormatter::format($lastSyncedAt, 'd M Y h:i A');
    }

    private function resolveLastAttemptAt(Order $order): ?string
    {
        $lastAttemptIso = $this->enrichmentSyncStore->lastAttemptAt($order->id);

        if (is_string($lastAttemptIso) && $lastAttemptIso !== '') {
            return AppDateFormatter::format(Carbon::parse($lastAttemptIso), 'd M Y h:i A');
        }

        return AppDateFormatter::format($order->radiumbox_last_sync_at, 'd M Y h:i A');
    }

    private function canManualRadiumBoxSync(Order $order, RadiumBoxEnrichmentSyncStatus $syncStatus): bool
    {
        if ($order->isInquiryOrder()) {
            return false;
        }

        if (filled($order->serial_number)) {
            return false;
        }

        if ($syncStatus === RadiumBoxEnrichmentSyncStatus::Pending) {
            return false;
        }

        return in_array($syncStatus, [
            RadiumBoxEnrichmentSyncStatus::Failed,
            RadiumBoxEnrichmentSyncStatus::NotSynced,
            RadiumBoxEnrichmentSyncStatus::Synced,
        ], true);
    }

    /**
     * @param  array<string, mixed>  $enrichmentMetadata
     * @return list<array{label: string, status: string, variant: string}>
     */
    private function activeServices(Incident $incident, Order $order, array $enrichmentMetadata): array
    {
        if ($order->isProductOrder()) {
            return [];
        }

        if ($order->isInquiryOrder()) {
            return [
                [
                    'label' => 'Enquiry',
                    'status' => 'Open',
                    'variant' => 'info',
                ],
            ];
        }

        $warranty = $this->normalizeServiceStatus($enrichmentMetadata['warranty'] ?? null);
        $amc = $this->normalizeServiceStatus($enrichmentMetadata['amc'] ?? null);
        $rdService = $this->rdServiceStatusResolver->resolve($incident, $order);
        $servicePlan = $this->servicePlanLabel($order);

        $services = [
            [
                'label' => 'RD Service',
                'status' => $rdService['status'],
                'variant' => $rdService['variant'],
            ],
        ];

        if ($servicePlan !== null) {
            $services[] = [
                'label' => 'Service Plan',
                'status' => $servicePlan,
                'variant' => 'info',
            ];
        }

        $services[] = [
            'label' => 'Warranty',
            'status' => $warranty,
            'variant' => $warranty === 'Not Available' ? 'neutral' : 'info',
        ];

        $services[] = [
            'label' => 'AMC',
            'status' => $amc,
            'variant' => $amc === 'Not Available' ? 'neutral' : 'info',
        ];

        return $services;
    }

    private function servicePlanLabel(Order $order): ?string
    {
        $history = $order->service_history;

        if (! is_array($history) || $history === []) {
            return null;
        }

        $first = $history[0] ?? null;

        if (! is_scalar($first)) {
            return null;
        }

        $label = trim((string) $first);

        return $label !== '' ? $label : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function customerHealthCardViewData(Incident $incident, ?Order $order): ?array
    {
        if ($order === null) {
            return null;
        }

        $enrichmentMetadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $scopeCache = new CustomerScopeQueryCache($order->customer_phone);
        $summary = $scopeCache->customerSummary();
        $healthCard = $this->healthCard(
            $order,
            $this->customerSection($order),
            $this->activeServices($incident, $order, $enrichmentMetadata),
            $summary,
        );

        return $this->healthCardPresenter->present($healthCard, $summary, $order->customer_phone);
    }

    /**
     * @param  array<string, mixed>|null  $healthCardViewModel
     * @return list<array{key: string, label: string, description: string, icon: string}>
     */
    private function customerInsightsViewData(Incident $incident, ?Order $order, ?array $healthCardViewModel): array
    {
        if ($order === null || $healthCardViewModel === null) {
            return [];
        }

        $scopeCache = new CustomerScopeQueryCache($order->customer_phone);

        return $this->insightsPresenter->present(
            $healthCardViewModel,
            $scopeCache->customerSummary(),
            $order->customer_phone,
        );
    }

    /**
     * @param  array<string, mixed>|null  $healthCardViewModel
     * @return array<string, mixed>|null
     */
    private function iraAdvisorViewData(
        Incident $incident,
        ?Order $order,
        ?array $healthCardViewModel,
    ): ?array {
        if ($order === null) {
            return null;
        }

        $incident->loadMissing(['activeWaitingState', 'assignee']);
        $enrichmentMetadata = $this->enrichmentSyncStore->metadata($order->id) ?? [];
        $activeServices = $this->activeServices($incident, $order, $enrichmentMetadata);
        $scopeCache = new CustomerScopeQueryCache($order->customer_phone);
        $summary = $scopeCache->customerSummary();
        $timeline = $this->customer360TimelineService->forOrder($order);
        $waitingStateCard = $this->waitingStateService->customer360Card($incident);
        $supportAppointment = $this->scheduledSupportAppointmentContext->forIncident($incident);
        $customerJourney = $this->customerJourneyBuilder->forIncident($incident, new CustomerJourneyBuildContext(
            incident: $incident,
            waitingState: $waitingStateCard,
            supportAppointment: $supportAppointment,
            timeline: $timeline,
        ));
        $snapshot = new AIContextBuildSnapshot(
            customerSummary: $summary,
            activeServices: $activeServices,
            enrichmentMetadata: $enrichmentMetadata,
            timeline: $timeline,
            waitingStateCard: $waitingStateCard,
            supportAppointment: $supportAppointment,
            customerJourney: $customerJourney,
        );
        $user = auth()->user();
        $canEscalate = $user !== null
            && app(ServiceCaseEscalationService::class)->canEscalate($incident, $user);

        return $this->iraAdvisorPresenter->present([
            'incident' => $incident,
            'order' => $order,
            'customerSummary' => $summary,
            'healthCardViewModel' => $healthCardViewModel ?? [],
            'waitingStateCard' => $waitingStateCard,
            'supportAppointment' => $supportAppointment,
            'customerJourney' => $customerJourney,
            'operationsAdvisorInsights' => $this->operationsAdvisorService->incidentInsights($incident, $snapshot),
            'actionVisibility' => $this->actionVisibilityService->forIncident($incident, $user),
            'canEscalate' => $canEscalate,
        ]);
    }

    /**
     * @param  array<string, string|null>  $customer
     * @param  list<array{label: string, status: string, variant: string}>  $activeServices
     * @param  array<string, int>  $summary
     * @return array<string, mixed>
     */
    private function healthCard(
        Order $order,
        array $customer,
        array $activeServices,
        array $summary,
    ): array {
        $warranty = collect($activeServices)->firstWhere('label', 'Warranty')['status'] ?? 'Not Available';
        $communication = $this->recentCommunicationService->includingExternalForOrder(
            $order,
            $this->recentCommunicationService->forCustomerPhone($order->customer_phone),
        );
        $repeatContact = $this->bonvoiceContactIntelligenceService->forCustomerPhone(
            $order->customer_phone,
            ($summary['open_cases'] ?? 0) > 0,
        );

        return [
            'name' => $customer['name'],
            'phone' => $customer['mobile'],
            'email' => $customer['email'],
            'warranty_status' => $warranty,
            'active_service_cases' => $summary['open_cases'] ?? 0,
            'last_payment' => $this->resolveLastPayment($order),
            'last_whatsapp' => $communication['whatsapp'],
            'last_email' => $communication['email'],
            'last_interaction_at' => null,
            'last_call' => $this->bonvoiceCustomerCallService->lastCallSummary($order->customer_phone),
            'repeat_contact' => $repeatContact === null ? null : [
                'summary' => $repeatContact->summaryLine,
                'total_today' => $repeatContact->totalToday,
                'missed_today' => $repeatContact->missedToday,
                'answered_today' => $repeatContact->answeredToday,
                'last_contact_at' => $repeatContact->lastContactAt,
                'contacts_last_24_hours' => $repeatContact->contactsLast24Hours,
                'high_urgency' => $repeatContact->highUrgency,
            ],
        ];
    }

    /**
     * @return array{label: string, occurred_at: Carbon}|null
     */
    private function resolveLastPayment(Order $order): ?array
    {
        if ($order->payment_date === null) {
            return null;
        }

        return [
            'label' => $this->formatPaymentSummary($order) ?? 'Payment received',
            'occurred_at' => $order->payment_date,
        ];
    }

    private function formatPaymentSummary(Order $order): ?string
    {
        $parts = [];

        if ($order->payment_amount !== null) {
            $parts[] = '₹'.number_format((float) $order->payment_amount, 2);
        }

        if (filled($order->payment_method)) {
            $parts[] = (string) $order->payment_method;
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function normalizeServiceStatus(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'Not Available';
        }

        return trim($value);
    }

    /**
     * @return array{
     *     requested: bool,
     *     requested_at: Carbon|null,
     *     requested_at_label: string|null,
     * }
     */
    private function serialRequestState(Order $order): array
    {
        if ($order->isProductOrder() || $order->isInquiryOrder()) {
            return [
                'requested' => false,
                'requested_at' => null,
                'requested_at_label' => null,
            ];
        }

        $history = $this->requestSerialCommunicationHistoryService->forOrder($order);
        $whatsappSent = ($history['whatsapp']['status'] ?? null) === 'sent';
        $emailSent = ($history['email']['status'] ?? null) === 'sent';

        if (! $whatsappSent && ! $emailSent) {
            return [
                'requested' => false,
                'requested_at' => null,
                'requested_at_label' => null,
            ];
        }

        $requestedAt = $this->latestSerialRequestTimestamp(
            $whatsappSent ? ($history['whatsapp']['last_sent_at'] ?? null) : null,
            $emailSent ? ($history['email']['last_sent_at'] ?? null) : null,
        );

        return [
            'requested' => true,
            'requested_at' => $requestedAt,
            'requested_at_label' => AppDateFormatter::format(
                $requestedAt,
                RequestSerialCommunicationHistoryService::LAST_SENT_DISPLAY_FORMAT,
            ),
        ];
    }

    private function latestSerialRequestTimestamp(?Carbon $whatsappAt, ?Carbon $emailAt): ?Carbon
    {
        if ($whatsappAt === null) {
            return $emailAt;
        }

        if ($emailAt === null) {
            return $whatsappAt;
        }

        return $whatsappAt->greaterThan($emailAt) ? $whatsappAt : $emailAt;
    }

    /**
     * @return array{
     *     requested: bool,
     *     requested_at: Carbon|null,
     *     requested_at_label: string|null,
     * }
     */
    private function correctSerialRequestState(Order $order): array
    {
        if ($order->isProductOrder() || $order->isInquiryOrder()) {
            return [
                'requested' => false,
                'requested_at' => null,
                'requested_at_label' => null,
            ];
        }

        $history = $this->requestCorrectSerialCommunicationHistoryService->forOrder($order);
        $whatsappSent = ($history['whatsapp']['status'] ?? null) === 'sent';
        $emailSent = ($history['email']['status'] ?? null) === 'sent';

        if (! $whatsappSent && ! $emailSent) {
            return [
                'requested' => false,
                'requested_at' => null,
                'requested_at_label' => null,
            ];
        }

        $requestedAt = $this->latestSerialRequestTimestamp(
            $whatsappSent ? ($history['whatsapp']['last_sent_at'] ?? null) : null,
            $emailSent ? ($history['email']['last_sent_at'] ?? null) : null,
        );

        return [
            'requested' => true,
            'requested_at' => $requestedAt,
            'requested_at_label' => AppDateFormatter::format(
                $requestedAt,
                RequestCorrectSerialCommunicationHistoryService::LAST_SENT_DISPLAY_FORMAT,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDrawerData(Incident $incident): array
    {
        $emptyCommunication = $this->recentCommunicationService->forCustomerPhone(null);

        return [
            'incident' => $incident,
            'order' => null,
            'customer' => [
                'name' => null,
                'mobile' => null,
                'email' => null,
                'city' => null,
            ],
            'device' => [
                'model_short' => null,
                'model_canonical' => null,
                'serial_number' => null,
                'serial_sync_status' => RadiumBoxEnrichmentSyncStatus::NotSynced->value,
                'sync_status_label' => RadiumBoxEnrichmentSyncStatus::NotSynced->label(),
                'sync_attempts' => 0,
                'last_sync_at' => null,
                'last_attempt_at' => null,
                'last_sync_error' => null,
                'show_sync_diagnostics' => false,
                'can_manual_sync' => false,
                'manual_sync_url' => null,
                'order_id' => null,
                'service_reference' => null,
            ],
            'sync_history' => [],
            'activeServices' => [],
            'summary' => [
                'total_orders' => 0,
                'total_devices' => 0,
                'open_cases' => 0,
                'closed_cases' => 0,
            ],
            'customerOrdersList' => [],
            'customerOrdersOverflow' => 0,
            'customerOrderHistory' => null,
            'healthCard' => [
                'name' => null,
                'phone' => null,
                'email' => null,
                'warranty_status' => 'Not Available',
                'active_service_cases' => 0,
                'last_payment' => null,
                'last_whatsapp' => $emptyCommunication['whatsapp'],
                'last_email' => $emptyCommunication['email'],
                'last_interaction_at' => null,
                'last_call' => null,
            ],
            'commercialState' => $this->commercialStateViewData($incident),
            'canRequestSerialNumber' => false,
            'canRequestCorrectSerial' => false,
            'canCustomerNotResponding' => false,
            'canLinkOrder' => false,
            'canCorrectCustomerDetails' => false,
            'canCorrectSerialNumber' => false,
            'canCorrectDeviceModel' => false,
            'canCorrectDeviceIdentity' => false,
            'correctCustomerDetailsEligibility' => [
                'allowed' => false,
                'reason' => 'This service case is not linked to an order.',
            ],
            'correctSerialNumberEligibility' => [
                'allowed' => false,
                'reason' => 'This service case is not linked to an order.',
            ],
            'correctDeviceModelEligibility' => [
                'allowed' => false,
                'reason' => 'This service case is not linked to an order.',
            ],
            'correctDeviceIdentityEligibility' => [
                'allowed' => false,
                'reason' => 'This service case is not linked to an order.',
            ],
            'showIdentityCorrectionActions' => false,
            'isWaitingForCustomer' => false,
            'hideWorkflowActions' => false,
            'hasRecommendedActions' => false,
            'serialRequestState' => [
                'requested' => false,
                'requested_at' => null,
                'requested_at_label' => null,
            ],
            'correctSerialRequestState' => [
                'requested' => false,
                'requested_at' => null,
                'requested_at_label' => null,
            ],
            'waitingStateCard' => null,
            'supportAppointments' => collect(),
            'hardwareFulfilment' => null,
            'shipmentJourney' => null,
            'isProductOrder' => false,
            'isHardwareOrder' => false,
            'statutoryInvoices' => [],
            'statutoryMintOutbox' => null,
            'timelineTabUrl' => route('dashboard.service-cases.customer-360.timeline', $incident).'?tab=1',
            'canViewWalletLedger' => WalletLedgerAccess::allows(auth()->user()),
            'walletTabUrl' => WalletLedgerAccess::allows(auth()->user())
                ? route('dashboard.service-cases.customer-360.wallet-ledger', $incident).'?tab=1'
                : null,
            'communicationActionStatuses' => [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function commercialStateViewData(Incident $incident): ?array
    {
        if (! $this->commercialStateResolver->enabled()) {
            return null;
        }

        $presented = $this->commercialStatePresenter->present(
            $this->commercialStateResolver->forIncident($incident),
        );

        $user = auth()->user();
        $canRestore = $user?->can(RolePermissionSeeder::PERMISSION_COMMERCIAL_SERVICE_RESTORE) ?? false;
        $refundId = $presented['refund_id'] ?? null;
        $isWalletRefundCompleted = ($presented['state'] ?? null) === CommercialState::RefundCompleted->value
            && ($presented['approved_refund_method'] ?? null) === ApprovedRefundMethod::Wallet->value
            && filled($refundId);
        $isServiceRestored = ($presented['state'] ?? null) === CommercialState::ServiceRestored->value
            && filled($presented['restoration_id'] ?? null);

        $presented['can_restore_commercial_service'] = $canRestore && $isWalletRefundCompleted;
        $presented['can_revoke_commercial_service_restoration'] = $canRestore && $isServiceRestored;
        $presented['restore_url'] = $isWalletRefundCompleted
            ? route('dashboard.service-cases.customer-360.commercial-service-restore', [
                'incident' => $incident,
                'refund' => $refundId,
            ])
            : null;
        $presented['revoke_url'] = $isServiceRestored
            ? route('dashboard.service-cases.customer-360.commercial-service-restore.revoke', [
                'incident' => $incident,
                'restoration' => $presented['restoration_id'],
            ])
            : null;

        return $presented;
    }

    /**
     * @return array{invoice_number: string, read_only: true, print_url: ?string}|null
     */
    private function historicalInvoiceCard(Incident $incident, ?string $requested, ?User $user): ?array
    {
        $number = null;

        if (is_string($requested) && HistoricalInvoiceLookupService::looksLikeHistoricalInvoiceNumber($requested)) {
            $number = HistoricalInvoiceLookupService::normalizeLookupQuery($requested);
        } elseif (HistoricalInvoiceLookupService::looksLikeHistoricalInvoiceNumber((string) $incident->order?->invoice_number)) {
            $number = HistoricalInvoiceLookupService::normalizeLookupQuery((string) $incident->order?->invoice_number);
        }

        if ($number === null) {
            return null;
        }

        return [
            'invoice_number' => $number,
            'read_only' => true,
            'print_url' => FinanceAccess::allowsInvoices($user)
                ? route('finance.invoices.historical.print', $number)
                : null,
        ];
    }

    private function whatsappCloudInboxUrlForIncident(Incident $incident, mixed $order): ?string
    {
        if (! config('whatsapp_cloud.enabled')) {
            return null;
        }

        $phone = trim((string) (($order instanceof Order ? $order->customer_phone : null) ?? $incident->order?->customer_phone ?? ''));
        if ($phone === '') {
            return null;
        }

        $normalized = app(WhatsAppCloudPhoneNormalizer::class)->customerPhoneFromWaId($phone);

        $linkedWaIds = WhatsAppCloudContact::query()
            ->whereNotNull('linked_order_id')
            ->where(function ($query) use ($incident, $normalized, $phone): void {
                $query->where('linked_incident_id', $incident->id);
                if ($normalized !== '') {
                    $query->orWhere('linked_customer_phone', $normalized);
                }
                if ($phone !== '' && $phone !== $normalized) {
                    $query->orWhere('linked_customer_phone', $phone);
                }
            })
            ->pluck('wa_id');

        $latest = WhatsAppCloudMessage::query()
            ->where(static function ($query) use ($normalized, $phone, $linkedWaIds): void {
                $query->where('customer_phone', $normalized)
                    ->orWhere('customer_phone', $phone);
                if ($linkedWaIds->isNotEmpty()) {
                    $query->orWhereIn('wa_id', $linkedWaIds->all());
                }
            })
            ->latest('id')
            ->first(['wa_id']);

        if ($latest === null) {
            return null;
        }

        return route('whatsapp-cloud.inbox', ['wa_id' => $latest->wa_id]);
    }
}
