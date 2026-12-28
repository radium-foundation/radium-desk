<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\HardwareFulfilmentOperationalStage;
use App\Enums\HardwareFulfilmentShippingMethod;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareOperationsSection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\AllocateHardwareFulfilmentSerialsRequest;
use App\Http\Requests\Inventory\AssignHardwareFulfilmentAwbRequest;
use App\Http\Requests\Inventory\AttachHardwareFulfilmentMeasuredParcelRequest;
use App\Http\Requests\Inventory\AttachHardwareFulfilmentParcelRequest;
use App\Http\Requests\Inventory\ConfirmHardwareFulfilmentRecommendedCourierRequest;
use App\Http\Requests\Inventory\CorrectHardwareFulfilmentShippingCountryRequest;
use App\Http\Requests\Inventory\CreateHardwareFulfilmentShipmentRequest;
use App\Http\Requests\Inventory\DispatchHardwareExternalShipmentRequest;
use App\Http\Requests\Inventory\FetchHardwareFulfilmentCourierOptionsRequest;
use App\Http\Requests\Inventory\GenerateHardwareFulfilmentLabelRequest;
use App\Http\Requests\Inventory\GenerateHardwareFulfilmentManifestRequest;
use App\Http\Requests\Inventory\IssueHardwareFulfilmentInvoiceRequest;
use App\Http\Requests\Inventory\MarkHardwareFulfilmentReadyForPickupRequest;
use App\Http\Requests\Inventory\MarkHardwareFulfilmentReadyRequest;
use App\Http\Requests\Inventory\OpenHardwareFulfilmentRequest;
use App\Http\Requests\Inventory\ReconcileHardwareFulfilmentAwbRequest;
use App\Http\Requests\Inventory\ReconcileHardwareFulfilmentCourierReassignmentRequest;
use App\Http\Requests\Inventory\RecordHardwareExternalShipmentRequest;
use App\Http\Requests\Inventory\RequestHardwareFulfilmentPickupRequest;
use App\Http\Requests\Inventory\SearchHardwareFulfilmentSerialsRequest;
use App\Http\Requests\Inventory\SelectHardwareFulfilmentCourierRequest;
use App\Http\Requests\Inventory\SelectHardwareFulfilmentShippingMethodRequest;
use App\Http\Requests\Inventory\ShipAndGenerateHardwareFulfilmentLabelRequest;
use App\Http\Requests\Inventory\UploadHardwareExternalShipmentDocumentRequest;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\CustomerCorrection\CustomerCorrectionEligibilityService;
use App\Services\DashboardPersonalizationService;
use App\Services\Hardware\HardwarePrePickupCancellationService;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalClassifier;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentStepper;
use App\Services\HardwareFulfilment\HardwareAwaitingFulfilmentQueue;
use App\Services\HardwareFulfilment\HardwareExternalShipmentService;
use App\Services\HardwareFulfilment\HardwareFulfilmentCountryCorrectionService;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareFulfilmentInvoiceService;
use App\Services\HardwareFulfilment\HardwareFulfilmentIsolatedWorkflowService;
use App\Services\HardwareFulfilment\HardwareFulfilmentParcelSnapshotService;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkQueue;
use App\Services\HardwareFulfilment\HardwareOpenFulfilmentAssigneeFilter;
use App\Services\HardwareFulfilment\HardwareOpenFulfilmentQueue;
use App\Services\HardwareFulfilment\HardwareOpenFulfilmentWaitingReasonFilter;
use App\Services\HardwareFulfilment\HardwarePhysicalStockCommitment;
use App\Services\HardwareFulfilment\HardwarePostRtoActionEligibility;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseEligibility;
use App\Services\HardwareFulfilment\HardwareSerialAllocationService;
use App\Services\HardwareFulfilment\HardwareShipmentCourierOptionsService;
use App\Services\HardwareFulfilment\HardwareShipmentDocumentsService;
use App\Services\HardwareFulfilment\HardwareShipmentEligibility;
use App\Services\HardwareFulfilment\HardwareShipmentOperationalVisibilityBuilder;
use App\Services\HardwareFulfilment\HardwareShipmentOrchestrationService;
use App\Services\HardwareFulfilment\HardwareShipmentService;
use App\Services\Operations\OperationsRoleService;
use App\Services\StatutoryInvoice\BuyerGstin;
use App\Support\HardwareFulfilment\HardwareFulfilmentAccess;
use App\Support\HardwareFulfilment\HardwarePostRtoActionAccess;
use App\Support\HardwareFulfilment\HardwareReturnSerialReleaseAccess;
use App\Support\Inventory\InventoryBranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HardwareFulfilmentSerialController extends Controller
{
    public function __construct(
        private readonly HardwareSerialAllocationService $allocation,
        private readonly HardwareShipmentService $shipments,
        private readonly HardwareShipmentEligibility $shipmentEligibility,
        private readonly HardwareFulfilmentParcelSnapshotService $snapshots,
        private readonly HardwareFulfilmentCountryCorrectionService $countries,
        private readonly HardwareShipmentCourierOptionsService $couriers,
        private readonly HardwareShipmentDocumentsService $documents,
        private readonly HardwareAwaitingFulfilmentQueue $awaitingQueue,
        private readonly HardwareFulfilmentWorkQueue $workQueue,
        private readonly HardwareOpenFulfilmentQueue $openFulfilmentQueue,
        private readonly HardwareOpenFulfilmentAssigneeFilter $openAssigneeFilter,
        private readonly HardwareOpenFulfilmentWaitingReasonFilter $openWaitingReasonFilter,
        private readonly OperationsRoleService $operationsRoles,
        private readonly HardwareFulfilmentInvoiceService $invoices,
        private readonly HardwareFulfilmentOperationalClassifier $operationalClassifier,
        private readonly HardwareFulfilmentWorkflowService $workflow,
        private readonly HardwareFulfilmentIsolatedWorkflowService $isolated,
        private readonly HardwareShipmentOrchestrationService $orchestration,
        private readonly HardwareExternalShipmentService $externalShipments,
        private readonly HardwareShipmentOperationalVisibilityBuilder $shipmentVisibility,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(HardwareFulfilmentAccess::allows($request->user()), 403);

            return $next($request);
        })->except(['downloadLabel', 'downloadManifest', 'viewManifest', 'downloadExternalLabel', 'downloadExternalManifest']);

        $this->middleware(function ($request, $next) {
            abort_unless(HardwareFulfilmentAccess::allowsDocumentDownload($request->user()), 403);

            return $next($request);
        })->only(['downloadLabel', 'downloadManifest', 'viewManifest', 'downloadExternalLabel', 'downloadExternalManifest']);
    }

    public function index(Request $request): View
    {
        $queue = trim((string) $request->query('queue', ''));
        if ($queue === '') {
            $hasOpenFilters = $request->filled('serial')
                || $request->filled('state')
                || $request->filled('branch_id')
                || $request->filled('shipment_status');
            $queue = $hasOpenFilters ? 'open' : 'work';
        }
        if ($queue === 'awaiting') {
            return $this->awaitingIndex($request);
        }
        if ($queue === 'work') {
            return $this->workIndex($request);
        }

        $state = trim((string) $request->query('state', ''));
        $order = trim((string) $request->query('order', ''));
        $serial = trim((string) $request->query('serial', ''));
        $branchId = $request->integer('branch_id') ?: null;
        $shipmentStatus = trim((string) $request->query('shipment_status', ''));

        $showAdminOpenFilters = $this->canViewOpenFulfilmentAdminFilters($request->user());
        $rawAssigneeId = trim((string) $request->query('assignee_id', ''));
        $assigneeFilter = HardwareOpenFulfilmentAssigneeFilter::FILTER_ALL;
        if ($showAdminOpenFilters) {
            $normalized = $this->openAssigneeFilter->normalizeFilter($rawAssigneeId);
            if ($this->openAssigneeFilter->isValidFilter($normalized)) {
                $assigneeFilter = $normalized;
            }
        } elseif ($rawAssigneeId !== '') {
            abort(403);
        }

        $rawWaitingReason = trim((string) $request->query('waiting_reason', ''));
        $waitingReasonFilter = HardwareOpenFulfilmentWaitingReasonFilter::FILTER_ALL;
        if ($showAdminOpenFilters) {
            $normalizedReason = $this->openWaitingReasonFilter->normalizeFilter($rawWaitingReason);
            if ($this->openWaitingReasonFilter->isValidFilter($normalizedReason)) {
                $waitingReasonFilter = $normalizedReason;
            }
        } elseif ($rawWaitingReason !== '') {
            abort(403);
        }

        $filteredBase = $this->openFulfilmentQueue->applyShipmentStatusFilter(
            $this->openFulfilmentQueue->applyStateFilter(
                $this->openFulfilmentQueue->applySharedFilters(
                    $this->openFulfilmentQueue->baseQuery(),
                    $order,
                    $serial,
                    $branchId,
                ),
                $state,
            ),
            $shipmentStatus,
        );

        $reasonCountBase = clone $filteredBase;
        if ($showAdminOpenFilters && $assigneeFilter !== HardwareOpenFulfilmentAssigneeFilter::FILTER_ALL) {
            $reasonCountBase = $this->openAssigneeFilter->decorateOpenQuery($reasonCountBase, $assigneeFilter);
        }

        $assigneeCountBase = clone $filteredBase;
        if ($showAdminOpenFilters && $waitingReasonFilter !== HardwareOpenFulfilmentWaitingReasonFilter::FILTER_ALL) {
            $assigneeCountBase = $this->openWaitingReasonFilter->decorateOpenQuery(
                $assigneeCountBase,
                $waitingReasonFilter,
                $order,
            );
        }

        $assigneeChips = [];
        $waitingReasonChips = [];
        if ($showAdminOpenFilters) {
            $workload = $this->openAssigneeFilter->workloadCounts($assigneeCountBase);
            $operatorNames = User::query()
                ->whereIn('id', array_keys($workload['by_user']))
                ->pluck('name', 'id');
            $assigneeChips = $this->openAssigneeFilter->chipOptions($workload, $operatorNames);

            $reasonCounts = $this->openWaitingReasonFilter->reasonCounts($reasonCountBase, $order);
            $waitingReasonChips = $this->openWaitingReasonFilter->chipOptions($reasonCounts);
        }

        $query = (clone $filteredBase)
            ->select('hardware_fulfilments.*')
            ->with(['commerceOrder', 'fulfilmentBranch', 'serials'])
            ->orderByDesc('hardware_fulfilments.id');

        if ($showAdminOpenFilters) {
            $query = $this->openWaitingReasonFilter->decorateOpenQuery($query, $waitingReasonFilter, $order);
            $query = $this->openAssigneeFilter->decorateOpenQuery($query, $assigneeFilter);
        }

        $fulfilments = $query->paginate(40)->withQueryString();
        $assigneeLabels = [];
        if ($showAdminOpenFilters && $fulfilments->isNotEmpty()) {
            $ids = $fulfilments->getCollection()
                ->pluck('open_case_assignee_id')
                ->filter()
                ->unique()
                ->values()
                ->all();
            $assigneeLabels = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        }

        $openShipmentCounts = $this->openFulfilmentQueue->shipmentStatusCounts(
            $order,
            $serial,
            $branchId,
            $state,
        );

        $range = $this->workQueueRange($request);

        return view('inventory.hardware-fulfilments.index', [
            'queue' => 'open',
            'fulfilments' => $fulfilments,
            'awaiting' => null,
            'workRows' => null,
            'awaitingSummary' => $this->awaitingQueue->summary(),
            'workSummary' => $this->workQueue->summary($range['from'], $range['to']),
            'branches' => InventoryBranch::query()->where('is_active', true)->orderBy('code')->get(),
            'filters' => [
                'queue' => 'open',
                'order' => $order,
                'serial' => $serial,
                'branch_id' => $branchId,
                'shipment_status' => $shipmentStatus,
                'state' => $state,
                'assignee_id' => $showAdminOpenFilters ? $assigneeFilter : '',
                'waiting_reason' => $showAdminOpenFilters ? $waitingReasonFilter : '',
                'awaiting_reason' => HardwareAwaitingFulfilmentQueue::FILTER_REVIEW,
                'stage' => '',
                'section' => '',
                'payment' => '',
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
            ],
            'states' => HardwareFulfilmentState::cases(),
            'stages' => HardwareFulfilmentOperationalStage::cases(),
            'sections' => HardwareOperationsSection::cases(),
            'openShipmentCounts' => $openShipmentCounts,
            'showAssigneeFilter' => $showAdminOpenFilters,
            'showWaitingReasonFilter' => $showAdminOpenFilters,
            'assigneeChips' => $assigneeChips,
            'waitingReasonChips' => $waitingReasonChips,
            'assigneeLabels' => $assigneeLabels,
        ]);
    }

    private function canViewOpenFulfilmentAdminFilters(?User $user): bool
    {
        return $user !== null
            && $this->operationsRoles->usesAdminQueues($user)
            && $user->can(DashboardPersonalizationService::PERMISSION_HARDWARE_VIEW);
    }

    private function workIndex(Request $request): View
    {
        $range = $this->workQueueRange($request);
        $order = trim((string) $request->query('order', ''));
        $stage = trim((string) $request->query('stage', ''));
        $section = trim((string) $request->query('section', ''));
        $payment = trim((string) $request->query('payment', ''));
        $allowedPayments = ['', 'paid', 'unpaid'];
        if (! in_array($payment, $allowedPayments, true)) {
            $payment = '';
        }
        $allowedStages = array_map(
            static fn (HardwareFulfilmentOperationalStage $row): string => $row->value,
            HardwareFulfilmentOperationalStage::cases(),
        );
        if ($stage !== '' && ! in_array($stage, $allowedStages, true)) {
            $stage = '';
        }
        $allowedSections = array_map(
            static fn (HardwareOperationsSection $row): string => $row->value,
            HardwareOperationsSection::cases(),
        );
        if ($section !== '' && ! in_array($section, $allowedSections, true)) {
            $section = '';
        }

        return view('inventory.hardware-fulfilments.index', [
            'queue' => 'work',
            'fulfilments' => null,
            'awaiting' => null,
            'workRows' => $this->workQueue->paginate(
                $range['from'],
                $range['to'],
                $stage,
                $order,
                $payment,
                40,
                $section,
            ),
            'awaitingSummary' => $this->awaitingQueue->summary(),
            'workSummary' => $this->workQueue->summary($range['from'], $range['to']),
            'branches' => InventoryBranch::query()->where('is_active', true)->orderBy('code')->get(),
            'filters' => [
                'queue' => 'work',
                'order' => $order,
                'serial' => '',
                'branch_id' => null,
                'shipment_status' => '',
                'state' => '',
                'awaiting_reason' => HardwareAwaitingFulfilmentQueue::FILTER_REVIEW,
                'stage' => $stage,
                'section' => $section,
                'payment' => $payment,
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
            ],
            'states' => HardwareFulfilmentState::cases(),
            'stages' => HardwareFulfilmentOperationalStage::cases(),
            'sections' => HardwareOperationsSection::cases(),
        ]);
    }

    /**
     * @return array{from: Carbon, to: Carbon}
     */
    private function workQueueRange(Request $request): array
    {
        $timezone = HardwareFulfilmentEligibility::CUTOFF_TIMEZONE;
        $from = $request->filled('from')
            ? Carbon::parse((string) $request->query('from'), $timezone)->startOfDay()
            : HardwareFulfilmentEligibility::cutoffInstant();
        $to = $request->filled('to')
            ? Carbon::parse((string) $request->query('to'), $timezone)->endOfDay()
            : Carbon::now($timezone);
        $now = Carbon::now($timezone);
        if ($to->gt($now)) {
            $to = $now;
        }
        if ($from->gt($to)) {
            $from = $to->copy()->startOfDay();
        }

        return ['from' => $from, 'to' => $to];
    }

    private function awaitingIndex(Request $request): View
    {
        $order = trim((string) $request->query('order', ''));
        $reason = trim((string) $request->query('awaiting_reason', HardwareAwaitingFulfilmentQueue::FILTER_REVIEW));
        $allowed = [
            HardwareAwaitingFulfilmentQueue::FILTER_REVIEW,
            HardwareAwaitingFulfilmentQueue::FILTER_EXCLUDED,
            HardwareAwaitingFulfilmentQueue::FILTER_HISTORICAL,
            HardwareAwaitingFulfilmentQueue::FILTER_COMPLETED,
            HardwareAwaitingFulfilmentQueue::FILTER_UNPAID,
            HardwareAwaitingFulfilmentQueue::FILTER_ALL,
        ];
        if (! in_array($reason, $allowed, true)) {
            $reason = HardwareAwaitingFulfilmentQueue::FILTER_REVIEW;
        }

        $range = $this->workQueueRange($request);

        return view('inventory.hardware-fulfilments.index', [
            'queue' => 'awaiting',
            'fulfilments' => null,
            'awaiting' => $this->awaitingQueue->paginate($reason, $order),
            'workRows' => null,
            'awaitingSummary' => $this->awaitingQueue->summary(),
            'workSummary' => $this->workQueue->summary($range['from'], $range['to']),
            'branches' => InventoryBranch::query()->where('is_active', true)->orderBy('code')->get(),
            'filters' => [
                'queue' => 'awaiting',
                'order' => $order,
                'serial' => '',
                'branch_id' => null,
                'shipment_status' => '',
                'state' => '',
                'awaiting_reason' => $reason,
                'stage' => '',
                'section' => '',
                'payment' => '',
                'from' => $range['from']->toDateString(),
                'to' => $range['to']->toDateString(),
            ],
            'states' => HardwareFulfilmentState::cases(),
            'stages' => HardwareFulfilmentOperationalStage::cases(),
            'sections' => HardwareOperationsSection::cases(),
        ]);
    }

    public function show(
        Request $request,
        HardwareFulfilment $fulfilment,
        HardwareReturnSerialReleaseEligibility $returnRelease,
        HardwarePostRtoActionEligibility $postRto,
        HardwarePrePickupCancellationService $prePickupCancellation,
    ): View {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $fulfilment->load([
            'commerceOrder.items',
            'serials.inventorySerial.branch',
            'fulfilmentBranch',
            'shipment.events',
            'packageEvidences',
        ]);

        $requirements = $this->allocation->requirements($fulfilment);
        $canAllocate = $fulfilment->state === HardwareFulfilmentState::ReadyForFulfilment
            && ! HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)
            && collect($requirements)->every(fn (array $line): bool => $line['map_ready']);

        $shipment = $this->shipmentEligibility->inspect($fulfilment);
        $opsRow = $this->operationalClassifier->fromFulfilment($fulfilment, $shipment);
        $canIssueInvoice = $fulfilment->state === HardwareFulfilmentState::SerialsAllocated
            && ! HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)
            && ($shipment->invoice === null || $shipment->invoice === '');

        return view('inventory.hardware-fulfilments.show', [
            'fulfilment' => $fulfilment,
            'requirements' => $requirements,
            'allocated' => $fulfilment->serials,
            'canAllocate' => $canAllocate,
            'quantityOnlyAllocate' => $fulfilment->commerceOrder !== null
                && app(HardwarePhysicalStockCommitment::class)->isQuantityOnlyOrder($fulfilment->commerceOrder),
            'derivedBranch' => $fulfilment->fulfilmentBranch,
            'shipment' => $shipment,
            'opsRow' => $opsRow,
            'stepperMilestones' => HardwareFulfilmentStepper::milestones(),
            'stepperCurrentIndex' => HardwareFulfilmentStepper::currentIndex($opsRow, $shipment),
            'stepperCurrentCaption' => HardwareFulfilmentStepper::currentCaption($opsRow),
            'canIssueInvoice' => $canIssueInvoice,
            'canCorrectCountry' => false,
            'canViewInvoice' => $shipment->invoiceId !== null,
            'invoiceShowUrl' => $shipment->invoiceId !== null
                ? route('finance.invoices.show', $shipment->invoiceId)
                : null,
            'invoicePdfUrl' => $shipment->invoiceId !== null
                ? route('finance.invoices.pdf', $shipment->invoiceId)
                : null,
            'boundShipment' => $fulfilment->shipment,
            'shipmentVisibility' => $this->shipmentVisibility->build(
                $fulfilment->shipment,
                $shipment,
                $fulfilment,
            ),
            'canReceiveReturn' => HardwareReturnSerialReleaseAccess::allows($request->user())
                && $returnRelease->isEligible($fulfilment),
            'receiveReturnSerials' => $returnRelease->allocatedSerials($fulfilment),
            'canPostRtoActions' => HardwarePostRtoActionAccess::allows($request->user())
                && $postRto->isEligible($fulfilment),
            'postRtoSerialRequirements' => $postRto->isEligible($fulfilment) ? $requirements : [],
            'canCancelBeforePickup' => $prePickupCancellation->isEligible($fulfilment),
        ]);
    }

    public function actionDialog(Request $request, HardwareFulfilment $fulfilment): View
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $fulfilment->load([
            'commerceOrder.items',
            'supportOrder',
            'serials.inventorySerial.branch',
            'fulfilmentBranch',
            'shipment',
            'packageEvidences',
        ]);

        $ready = $this->shipmentEligibility->inspect($fulfilment);
        $row = $this->operationalClassifier->fromFulfilment($fulfilment, $ready);
        $prepError = null;
        if ($this->orchestration->shouldAutoPrepare($fulfilment, $ready)) {
            try {
                $fulfilment = $this->orchestration->preparePrerequisites($fulfilment, $request->user());
                $ready = $this->shipmentEligibility->inspect($fulfilment);
                $row = $this->operationalClassifier->fromFulfilment($fulfilment, $ready);
            } catch (ValidationException $exception) {
                $prepError = collect($exception->errors())->flatten()->first();
                $fulfilment = $fulfilment->fresh() ?? $fulfilment;
                $ready = $this->shipmentEligibility->inspect($fulfilment);
                $row = $this->operationalClassifier->fromFulfilment($fulfilment, $ready);
            }
        }
        $requirements = [];
        $canAllocate = false;
        $allocateUnavailableReason = null;
        if (in_array($row->nextAction, ['Allocate Serial', 'Allocate Stock'], true)) {
            try {
                $requirements = $this->allocation->requirements($fulfilment);
                $canAllocate = $fulfilment->state === HardwareFulfilmentState::ReadyForFulfilment
                    && ! HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)
                    && collect($requirements)->every(fn (array $line): bool => $line['map_ready']);
                if (! $canAllocate) {
                    $allocateUnavailableReason = $this->allocateUnavailableReason($fulfilment, $requirements, $row->nextAction);
                }
            } catch (ValidationException $exception) {
                $canAllocate = false;
                $allocateUnavailableReason = collect($exception->errors())->flatten()->first()
                    ?: ($row->nextAction === 'Allocate Stock'
                        ? 'Stock allocation is not available for this order yet.'
                        : 'Serial allocation is not available for this order yet.');
            }
        }

        $incidentId = $this->incidentIdFor($fulfilment);
        $fulfilment->loadMissing('commerceOrder');
        $storedBuyerGstin = $fulfilment->commerceOrder?->buyer_gstin;
        $storedBuyerGstin = is_string($storedBuyerGstin) ? trim($storedBuyerGstin) : '';
        $buyerGstinInvalid = $storedBuyerGstin !== '' && ! BuyerGstin::isValid($storedBuyerGstin);
        $buyerGstin = $storedBuyerGstin === ''
            ? null
            : ($buyerGstinInvalid ? $storedBuyerGstin : BuyerGstin::normalize($storedBuyerGstin));

        return view('inventory.hardware-fulfilments.fragments.action-dialog', [
            'fulfilment' => $fulfilment,
            'row' => $row,
            'ready' => $ready,
            'requirements' => $requirements,
            'canAllocate' => $canAllocate,
            'allocateUnavailableReason' => $allocateUnavailableReason,
            'quantityOnlyAllocate' => $fulfilment->commerceOrder !== null
                && app(HardwarePhysicalStockCommitment::class)->isQuantityOnlyOrder($fulfilment->commerceOrder),
            'searchUrl' => route('inventory.hardware-fulfilments.serials.search', $fulfilment),
            'showUrl' => route('inventory.hardware-fulfilments.show', $fulfilment),
            'incidentId' => $incidentId,
            'buyerGstin' => $buyerGstin,
            'buyerGstinInvalid' => $buyerGstinInvalid,
            'correctCustomerDetailsUrl' => $this->correctCustomerDetailsUrl($request, $incidentId),
            'prepError' => $prepError,
        ]);
    }

    public function awaitingActionDialog(Request $request, Order $order): View
    {
        $row = $this->operationalClassifier->fromAwaiting($order);
        if ($row->nextAction !== 'Open Fulfilment' || ! $row->mutatingAction) {
            throw ValidationException::withMessages([
                'fulfilment' => $row->blocker ?: 'This order cannot open fulfilment from the Dashboard.',
            ]);
        }

        $incidentId = Incident::query()
            ->where('order_id', $order->id)
            ->max('id');

        return view('inventory.hardware-fulfilments.fragments.action-dialog-awaiting', [
            'order' => $order,
            'row' => $row,
            'incidentId' => $incidentId !== null ? (int) $incidentId : null,
        ]);
    }

    public function storeOpen(OpenHardwareFulfilmentRequest $request, Order $order): RedirectResponse|JsonResponse
    {
        $row = $this->operationalClassifier->fromAwaiting($order);
        if ($row->nextAction !== 'Open Fulfilment' || ! $row->mutatingAction) {
            throw ValidationException::withMessages([
                'fulfilment' => $row->blocker ?: 'This order cannot open fulfilment from the Dashboard.',
            ]);
        }

        $this->isolated->run(
            identifier: (string) $order->order_id,
            step: HardwareFulfilmentIsolatedWorkflowService::STEP_INGEST,
            actor: $request->user(),
        );

        $fulfilment = HardwareFulfilment::query()
            ->where(function ($query) use ($order): void {
                $query->where('source_id', $order->order_id)
                    ->orWhere('support_order_id', $order->id);
            })
            ->first();

        if ($fulfilment === null) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Recovered fulfilment did not open a Hardware Fulfilment.',
            ]);
        }

        return $this->mutationResponse($request, $fulfilment, 'Hardware fulfilment opened.');
    }

    public function search(SearchHardwareFulfilmentSerialsRequest $request, HardwareFulfilment $fulfilment): JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);

        $branch = trim($request->string('branch')->toString());

        return response()->json([
            'serials' => $this->allocation->searchAvailable(
                $fulfilment,
                $request->integer('commerce_order_item_id'),
                $request->string('q')->toString(),
                20,
                $branch !== '' ? $branch : null,
                $request->user(),
            ),
        ]);
    }

    public function storeReady(MarkHardwareFulfilmentReadyRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->workflow->markReady(
            $fulfilment,
            actorType: 'user',
            actorId: $request->user()?->id,
        );

        return $this->mutationResponse($request, $fulfilment, 'Marked ready for fulfilment.');
    }

    public function store(AllocateHardwareFulfilmentSerialsRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);

        $order = $fulfilment->commerceOrder;
        if ($order !== null && app(HardwarePhysicalStockCommitment::class)->isQuantityOnlyOrder($order)) {
            $this->allocation->allocateQuantityStock($fulfilment, $request->user());

            return $this->mutationResponse($request, $fulfilment, 'Quantity stock allocated.');
        }

        $serials = $request->validated('serials') ?? [];
        if ($serials === []) {
            throw ValidationException::withMessages([
                'serials' => 'Serialized hardware requires explicit serial selection.',
            ]);
        }

        $this->allocation->allocate(
            $fulfilment,
            $serials,
            $request->user(),
        );

        return $this->mutationResponse($request, $fulfilment, 'Serial allocated.');
    }

    public function storeInvoice(IssueHardwareFulfilmentInvoiceRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $invoice = $this->invoices->issueInvoice($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Hardware invoice '.$invoice->invoice_number.' issued.');
    }

    public function storeShipment(CreateHardwareFulfilmentShipmentRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->shipments->createShipment($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Shipment created.');
    }

    public function storeParcelSnapshot(AttachHardwareFulfilmentParcelRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->snapshots->attachFromCatalog($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Parcel snapshot attached.');
    }

    public function storeMeasuredParcel(AttachHardwareFulfilmentMeasuredParcelRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $validated = $request->validated();
        $this->snapshots->attachMeasured(
            $fulfilment,
            [
                'length' => $validated['length'],
                'breadth' => $validated['breadth'],
                'height' => $validated['height'],
                'weight' => $validated['weight'],
            ],
            $request->user(),
            $request->boolean('save_for_future'),
        );

        return $this->mutationResponse($request, $fulfilment, 'Packed shipment dimensions saved.');
    }

    public function downloadLabel(Request $request, HardwareFulfilment $fulfilment): RedirectResponse
    {
        $this->assertCanDownloadFulfilmentDocuments($request, $fulfilment);
        $url = $this->persistedDocumentUrl($fulfilment, 'label_url');
        abort_unless($url !== null, 404);

        return redirect()->away($url);
    }

    public function downloadManifest(Request $request, HardwareFulfilment $fulfilment): RedirectResponse|StreamedResponse
    {
        $this->assertCanDownloadFulfilmentDocuments($request, $fulfilment);
        $streamed = $this->streamedProviderManifest($fulfilment, attachment: true);
        if ($streamed !== null) {
            return $streamed;
        }

        $url = $this->persistedDocumentUrl($fulfilment, 'manifest_url');
        abort_unless($url !== null, 404);

        return redirect()->away($url);
    }

    public function viewManifest(Request $request, HardwareFulfilment $fulfilment): RedirectResponse|StreamedResponse
    {
        $this->assertCanDownloadFulfilmentDocuments($request, $fulfilment);
        $streamed = $this->streamedProviderManifest($fulfilment, attachment: false);
        if ($streamed !== null) {
            return $streamed;
        }

        $url = $this->persistedDocumentUrl($fulfilment, 'manifest_url');
        abort_unless($url !== null, 404);

        return redirect()->away($url);
    }

    public function storeCountry(CorrectHardwareFulfilmentShippingCountryRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->countries->correct($fulfilment, $request->validated('country'), $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Shipping country recorded.');
    }

    public function storeCourierOptions(FetchHardwareFulfilmentCourierOptionsRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->couriers->fetch($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Courier options updated from Shiprocket.');
    }

    public function storeCourier(SelectHardwareFulfilmentCourierRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->couriers->select($fulfilment, $request->validated('courier_id'), $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Courier selected.');
    }

    public function storeConfirmRecommendedCourier(
        ConfirmHardwareFulfilmentRecommendedCourierRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->orchestration->confirmRecommendedCourier($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Recommended courier confirmed.');
    }

    public function storeShipAndLabel(
        ShipAndGenerateHardwareFulfilmentLabelRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $outcome = $this->orchestration->shipAndGenerateLabel($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, $outcome->flash());
    }

    public function storeAwb(AssignHardwareFulfilmentAwbRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->shipments->assignAwb($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'AWB assigned.');
    }

    public function storeAwbReconcile(ReconcileHardwareFulfilmentAwbRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $outcome = $this->shipments->reconcileAwbFromProviderSearch($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, $outcome->flash());
    }

    public function storeCourierReassignmentReconcile(
        ReconcileHardwareFulfilmentCourierReassignmentRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $outcome = $this->shipments->reconcileCourierReassignmentFromProviderSearch($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, $outcome->flash());
    }

    public function storeLabel(GenerateHardwareFulfilmentLabelRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->documents->generateLabel($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Shipping label generated.');
    }

    public function storePickup(RequestHardwareFulfilmentPickupRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $outcome = $this->documents->requestPickup($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, $outcome->flash());
    }

    public function storeManifest(GenerateHardwareFulfilmentManifestRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->documents->generateManifest($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Manifest generated.');
    }

    public function storeReadyForPickup(MarkHardwareFulfilmentReadyForPickupRequest $request, HardwareFulfilment $fulfilment): RedirectResponse|JsonResponse
    {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->documents->markReadyForPickup($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Fulfilment marked ready for pickup.');
    }

    public function storeShippingMethod(
        SelectHardwareFulfilmentShippingMethodRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $method = HardwareFulfilmentShippingMethod::from($request->validated('shipping_method'));
        $this->externalShipments->selectShippingMethod($fulfilment, $method, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'Shipping method recorded.');
    }

    public function storeExternalShipment(
        RecordHardwareExternalShipmentRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $validated = $request->validated();
        $this->externalShipments->recordShipment(
            $fulfilment,
            (string) $validated['courier_code'],
            $validated['courier_name'] ?? null,
            (string) $validated['awb'],
            $validated['tracking_url'] ?? null,
            $validated['notes'] ?? null,
            $request->user(),
        );

        $fresh = $fulfilment->fresh() ?? $fulfilment;
        if ($request->hasFile('label')) {
            $this->externalShipments->uploadLabel($fresh, $request->file('label'), $request->user());
        }
        if ($request->hasFile('manifest')) {
            $this->externalShipments->uploadManifest($fresh, $request->file('manifest'), $request->user());
        }

        return $this->mutationResponse($request, $fulfilment, 'External shipment recorded.');
    }

    public function storeExternalLabel(
        UploadHardwareExternalShipmentDocumentRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->externalShipments->uploadLabel($fulfilment, $request->file('document'), $request->user());

        return $this->mutationResponse($request, $fulfilment, 'External label uploaded.');
    }

    public function storeExternalManifest(
        UploadHardwareExternalShipmentDocumentRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->externalShipments->uploadManifest($fulfilment, $request->file('document'), $request->user());

        return $this->mutationResponse($request, $fulfilment, 'External manifest uploaded.');
    }

    public function downloadExternalLabel(Request $request, HardwareFulfilment $fulfilment): StreamedResponse
    {
        $this->assertCanDownloadFulfilmentDocuments($request, $fulfilment);
        $document = $this->externalShipments->downloadLabel($fulfilment);
        abort_unless(Storage::disk($document['disk'])->exists($document['path']), 404);

        return Storage::disk($document['disk'])->response(
            $document['path'],
            $document['filename'],
        );
    }

    public function downloadExternalManifest(Request $request, HardwareFulfilment $fulfilment): StreamedResponse
    {
        $this->assertCanDownloadFulfilmentDocuments($request, $fulfilment);
        $document = $this->externalShipments->downloadManifest($fulfilment);
        abort_unless(Storage::disk($document['disk'])->exists($document['path']), 404);

        return Storage::disk($document['disk'])->response(
            $document['path'],
            $document['filename'],
        );
    }

    public function storeExternalDispatch(
        DispatchHardwareExternalShipmentRequest $request,
        HardwareFulfilment $fulfilment,
    ): RedirectResponse|JsonResponse {
        $this->assertCanOperateFulfilment($request, $fulfilment);
        $this->externalShipments->dispatch($fulfilment, $request->user());

        return $this->mutationResponse($request, $fulfilment, 'External shipment dispatched.');
    }

    private function mutationResponse(Request $request, HardwareFulfilment $fulfilment, string $status): RedirectResponse|JsonResponse
    {
        if (! $request->wantsJson()) {
            return redirect()
                ->route('inventory.hardware-fulfilments.show', $fulfilment)
                ->with('status', $status);
        }

        $fulfilment->refresh()->load([
            'commerceOrder.items',
            'supportOrder',
            'serials.inventorySerial',
            'fulfilmentBranch',
            'shipment',
            'packageEvidences',
        ]);
        $ready = $this->shipmentEligibility->inspect($fulfilment);
        $row = $this->operationalClassifier->fromFulfilment($fulfilment, $ready);
        $incidentId = $this->incidentIdFor($fulfilment);

        return response()->json([
            'ok' => true,
            'status' => $status,
            'next_action' => $row->nextAction,
            'operator_status' => $row->operatorStatus(),
            'mutating' => $row->mutatingAction,
            'incident_id' => $incidentId,
            'refresh_customer360' => $incidentId !== null,
            'action_dialog_url' => $row->mutatingAction
                ? route('inventory.hardware-fulfilments.action-dialog', $fulfilment)
                : null,
            'manifest_url' => $ready->manifestUrl,
        ]);
    }

    private function correctCustomerDetailsUrl(Request $request, ?int $incidentId): ?string
    {
        if ($incidentId === null || $request->user() === null) {
            return null;
        }

        $incident = Incident::query()->find($incidentId);
        if ($incident === null) {
            return null;
        }

        if (! app(CustomerCorrectionEligibilityService::class)->canShowAction($incident, $request->user())) {
            return null;
        }

        return route('incidents.components.show', [
            'incident' => $incident,
            'component' => 'correct-customer-details',
            'context' => 'dashboard',
            'focus' => 'gstin',
        ]);
    }

    private function incidentIdFor(HardwareFulfilment $fulfilment): ?int
    {
        if ($fulfilment->support_order_id === null) {
            return null;
        }

        $id = Incident::query()
            ->where('order_id', $fulfilment->support_order_id)
            ->max('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * @param  list<array<string, mixed>>  $requirements
     */
    private function allocateUnavailableReason(
        HardwareFulfilment $fulfilment,
        array $requirements,
        string $nextAction = 'Allocate Serial',
    ): string {
        if (HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)) {
            return 'Frozen pending hardware orders cannot receive serial allocation.';
        }

        if ($fulfilment->state !== HardwareFulfilmentState::ReadyForFulfilment) {
            return $nextAction === 'Allocate Stock'
                ? 'Stock allocation requires READY_FOR_FULFILMENT. Payment success is not enough.'
                : 'Serial allocation requires READY_FOR_FULFILMENT. Payment success is not enough.';
        }

        if ($requirements === []) {
            return 'No allocatable hardware lines are on this fulfilment.';
        }

        if (collect($requirements)->contains(fn (array $line): bool => ! ($line['map_ready'] ?? false))) {
            return 'Owner SKU map is missing for a product on this order. Allocation is blocked.';
        }

        return $nextAction === 'Allocate Stock'
            ? 'Stock allocation is not available for this order yet.'
            : 'Serial allocation is not available for this order yet.';
    }

    private function assertCanDownloadFulfilmentDocuments(Request $request, HardwareFulfilment $fulfilment): void
    {
        abort_unless(HardwareFulfilmentAccess::allowsDocumentDownload($request->user()), 403);

        if (HardwareFulfilmentAccess::allows($request->user())) {
            $this->assertCanOperateFulfilment($request, $fulfilment);
        }
    }

    private function assertCanOperateFulfilment(Request $request, HardwareFulfilment $fulfilment): void
    {
        if ($fulfilment->fulfilment_branch_id === null) {
            return;
        }

        $branch = InventoryBranch::query()->find($fulfilment->fulfilment_branch_id);
        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch' => 'Hardware fulfilment branch is missing.',
            ]);
        }

        InventoryBranchScope::assertCanOperate($request->user(), $branch);
    }

    private function streamedProviderManifest(HardwareFulfilment $fulfilment, bool $attachment): ?StreamedResponse
    {
        $shipment = $this->resolveShipment($fulfilment);
        if ($shipment === null || ! $shipment->hasUploadedManifest()) {
            return null;
        }

        $disk = (string) $shipment->manifest_disk;
        $path = (string) $shipment->manifest_path;
        abort_unless(Storage::disk($disk)->exists($path), 404);

        $filename = 'shiprocket-manifest-'.($shipment->manifest_id ?: $shipment->external_shipment_id).'.pdf';
        $headers = ['Content-Type' => 'application/pdf'];
        if (! $attachment) {
            $headers['Content-Disposition'] = 'inline; filename="'.$filename.'"';
        }

        return Storage::disk($disk)->response($path, $filename, $headers);
    }

    private function resolveShipment(HardwareFulfilment $fulfilment): ?Shipment
    {
        $shipment = $fulfilment->shipment;
        if ($shipment === null && $fulfilment->shipment_id !== null) {
            $shipment = Shipment::query()->find($fulfilment->shipment_id);
        }
        if ($shipment === null) {
            $shipment = Shipment::query()->where('hardware_fulfilment_id', $fulfilment->id)->first();
        }

        return $shipment;
    }

    private function persistedDocumentUrl(HardwareFulfilment $fulfilment, string $column): ?string
    {
        $shipment = $this->resolveShipment($fulfilment);
        if ($shipment === null && $fulfilment->shipment_id !== null) {
            $shipment = Shipment::query()->find($fulfilment->shipment_id);
        }
        if ($shipment === null) {
            $shipment = Shipment::query()->where('hardware_fulfilment_id', $fulfilment->id)->first();
        }

        $url = trim((string) ($shipment?->{$column} ?? ''));

        return $url !== '' ? $url : null;
    }
}
