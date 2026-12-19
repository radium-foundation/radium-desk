<?php

namespace App\Http\Controllers;

use App\Enums\ApprovedRefundMethod;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\RefundDeductionProfile;
use App\Enums\RefundDifferenceReason;
use App\Enums\RefundRevokeCustomerOutcome;
use App\Http\Requests\ApproveRefundRequestRequest;
use App\Http\Requests\CompleteRefundRequestRequest;
use App\Http\Requests\RejectRefundRequestRequest;
use App\Http\Requests\RerouteRefundExecutionMethodRequest;
use App\Http\Requests\RevokeRefundRequestRequest;
use App\Http\Requests\StoreRefundRequestRequest;
use App\Models\Incident;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\ReturnExchangeCase;
use App\Services\RefundCalculationService;
use App\Services\RefundProfileRegistry;
use App\Services\RefundReferenceService;
use App\Services\RefundRequestService;
use App\Services\Refunds\HardwareOrderRefundCaseGate;
use App\Services\Refunds\RefundExecutionMethodRerouteService;
use App\Services\Refunds\RefundListingQuery;
use App\Services\Refunds\RefundRevokeService;
use App\Services\RemarkTimelineService;
use App\Support\Refunds\DeskFirstWalletRefundRecoveryInspector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RefundRequestController extends Controller
{
    public function __construct(
        private readonly RefundRequestService $refundRequestService,
        private readonly RemarkTimelineService $remarkTimelineService,
        private readonly RefundCalculationService $calculationService,
        private readonly RefundProfileRegistry $profileRegistry,
        private readonly RefundListingQuery $refundListingQuery,
        private readonly RefundRevokeService $refundRevokeService,
        private readonly RefundExecutionMethodRerouteService $refundExecutionMethodRerouteService,
        private readonly DeskFirstWalletRefundRecoveryInspector $deskFirstRecoveryInspector,
    ) {
        $this->authorizeResource(RefundRequest::class, 'refund', [
            'except' => ['edit', 'update'],
        ]);
    }

    public function index(Request $request): RedirectResponse
    {
        $preserved = array_filter(
            $request->only([
                'queue',
                'status',
                'q',
                'reference_no',
                'order_id',
                'incident_reference_no',
                'requested_by',
                'date_from',
                'date_to',
                'page',
            ]),
            static fn ($value) => $value !== null && $value !== '',
        );

        $hasQueue = array_key_exists('queue', $preserved);
        $hasStatus = array_key_exists('status', $preserved);

        if (! $hasQueue && ! $hasStatus) {
            $preserved['status'] = 'pending';
        }

        return redirect()->route('dashboard', array_merge(
            ['workspace' => 'refunds'],
            $preserved,
        ));
    }

    public function create(Request $request): View
    {
        $selectedOrder = null;
        $selectedIncident = null;
        $calculation = null;

        if ($request->filled('order')) {
            $selectedOrder = Order::query()->find($request->integer('order'));
        }

        if ($request->filled('incident')) {
            $selectedIncident = Incident::query()->with('order')->find($request->integer('incident'));
            $selectedOrder ??= $selectedIncident?->order;
        }

        $hardwareRefundBlocked = false;
        $returnCasesForOrder = collect();

        if ($selectedOrder instanceof Order) {
            $calculation = $this->calculationService->calculate($selectedOrder);
            $hardwareGate = app(HardwareOrderRefundCaseGate::class);
            $hardwareRefundBlocked = $hardwareGate->isHardwareRefundOrder($selectedOrder);
            $returnCasesForOrder = ReturnExchangeCase::query()
                ->where('order_id', $selectedOrder->id)
                ->orWhereHas('hardwareFulfilment', fn ($q) => $q->where('support_order_id', $selectedOrder->id))
                ->orderByDesc('id')
                ->limit(5)
                ->get();
        }

        $nextRefundReference = app(RefundReferenceService::class)->peekNext();

        return view('refunds.create', [
            'refund' => new RefundRequest,
            'selectedOrder' => $selectedOrder,
            'selectedIncident' => $selectedIncident,
            'calculation' => $calculation,
            'hardwareRefundBlocked' => $hardwareRefundBlocked,
            'returnCasesForOrder' => $returnCasesForOrder,
            'paymentBreakdown' => null,
            'profiles' => $this->profileRegistry->all(),
            'preferredMethods' => CustomerPreferredRefundMethod::cases(),
            'differenceReasons' => RefundDifferenceReason::cases(),
            'nextRefundReferencePreview' => 'REF-'.$nextRefundReference,
        ]);
    }

    public function store(StoreRefundRequestRequest $request): RedirectResponse
    {
        $refund = $this->refundRequestService->create(
            user: $request->user(),
            data: $request->validated(),
            request: $request,
        );

        return redirect()
            ->route('refunds.show', $refund)
            ->with('status', 'refund-created');
    }

    public function show(Request $request, RefundRequest $refund): View
    {
        $refund->load([
            'order',
            'incident',
            'requester',
            'reviewer',
            'executor',
            'revoker',
            'returnExchangeCase',
            'statutoryAdjustment.statutoryInvoice',
        ]);

        $calculation = $refund->order instanceof Order
            ? $this->calculationService->calculate($refund->order, [
                'deduction_profile_key' => $refund->deduction_profile_key?->value,
                'cancellation_charges' => $refund->cancellation_charges,
                'gst_on_cancellation' => $refund->gst_on_cancellation,
                'other_deduction' => $refund->other_deduction,
                'refund_amount' => $refund->refund_amount ?? $refund->amount,
                'partial_difference_reason' => $refund->partial_difference_reason?->value,
                'partial_difference_notes' => $refund->partial_difference_notes,
            ], $refund)
            : null;

        $viewData = [
            'refund' => $refund,
            'timelineRemarks' => $this->remarkTimelineService->forRemarkable($refund),
            'calculation' => $calculation,
            'profiles' => $this->profileRegistry->all(),
            'approvedMethods' => ApprovedRefundMethod::cases(),
            'differenceReasons' => RefundDifferenceReason::cases(),
            'deductionProfiles' => RefundDeductionProfile::cases(),
            'canRevokeRefund' => $this->refundRevokeService->canRevoke($refund),
            'canRerouteExecutionMethod' => $this->refundExecutionMethodRerouteService->canReroute($refund),
            'revokeOutcomes' => RefundRevokeCustomerOutcome::cases(),
            'deskFirstCompletionRecoveryNotice' => $this->deskFirstRecoveryInspector->completionRecoveryNotice($refund),
            'deskFirstRevocationRecoveryNotice' => $this->deskFirstRecoveryInspector->revocationRecoveryNotice($refund),
            'hardwareOrderContext' => $refund->order instanceof Order
                && app(HardwareOrderRefundCaseGate::class)->isHardwareRefundOrder($refund->order),
        ];

        if ($request->boolean('drawer')) {
            return view('refunds.partials.drawer-content', $viewData);
        }

        return view('refunds.show', $viewData);
    }

    public function destroy(Request $request, RefundRequest $refund): RedirectResponse
    {
        $this->refundRequestService->delete(
            refund: $refund,
            user: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('refunds.index')
            ->with('status', 'refund-deleted');
    }

    public function lookupIncidents(Request $request): JsonResponse
    {
        $this->authorize('create', RefundRequest::class);

        $orderId = $request->integer('order_id');
        $term = $request->string('q')->trim()->toString();

        if ($orderId <= 0) {
            return response()->json([]);
        }

        $incidents = Incident::query()
            ->where('order_id', $orderId)
            ->when($term !== '', function ($query) use ($term) {
                $query->where(function ($builder) use ($term) {
                    $builder->where('reference_no', 'like', "%{$term}%")
                        ->orWhere('title', 'like', "%{$term}%");
                });
            })
            ->orderBy('reference_no')
            ->limit(15)
            ->get(['id', 'reference_no', 'title', 'status']);

        return response()->json($incidents->map(fn (Incident $incident) => [
            'id' => $incident->id,
            'reference_no' => $incident->reference_no,
            'title' => $incident->title,
            'status' => $incident->status->label(),
        ]));
    }

    public function calculationPreview(Request $request): JsonResponse
    {
        $this->authorize('create', RefundRequest::class);

        $order = Order::query()->findOrFail($request->integer('order_id'));
        $exclude = $request->filled('refund_id')
            ? RefundRequest::query()->find($request->integer('refund_id'))
            : null;

        $calculation = $this->calculationService->calculate($order, $request->only([
            'deduction_profile_key',
            'cancellation_charges',
            'gst_on_cancellation',
            'other_deduction',
            'refund_amount',
            'partial_difference_reason',
            'partial_difference_notes',
        ]), $exclude);

        return response()->json($calculation->toArray());
    }

    public function approve(ApproveRefundRequestRequest $request, RefundRequest $refund): RedirectResponse
    {
        $this->authorize('review', $refund);

        $this->refundRequestService->approve(
            refund: $refund,
            user: $request->user(),
            data: $request->validated(),
            request: $request,
        );

        return redirect()
            ->route('refunds.show', $refund)
            ->with('status', 'refund-approved');
    }

    public function reject(RejectRefundRequestRequest $request, RefundRequest $refund): RedirectResponse
    {
        $this->authorize('review', $refund);

        $this->refundRequestService->reject(
            refund: $refund,
            user: $request->user(),
            reviewNotes: $request->string('review_notes')->trim()->toString(),
            request: $request,
        );

        return redirect()
            ->route('refunds.show', $refund)
            ->with('status', 'refund-rejected');
    }

    /**
     * Browser addresses and post-login intended URLs arrive as GET.
     * Completion stays on the POST route and is not invoked here.
     */
    public function redirectBrowserCompletion(RefundRequest $refund): RedirectResponse
    {
        $this->authorize('view', $refund);

        return redirect()
            ->route('refunds.show', $refund)
            ->with(
                'refund_completion_notice',
                'Refund completion must be submitted from this page. Opening the completion address does not complete the refund.',
            );
    }

    public function complete(CompleteRefundRequestRequest $request, RefundRequest $refund): RedirectResponse
    {
        $this->authorize('execute', $refund);

        $this->refundRequestService->complete(
            refund: $refund,
            user: $request->user(),
            data: $request->validated(),
            request: $request,
        );

        return redirect()
            ->route('refunds.show', $refund)
            ->with('status', 'refund-completed');
    }

    public function revoke(RevokeRefundRequestRequest $request, RefundRequest $refund): RedirectResponse
    {
        $this->authorize('revoke', $refund);

        $this->refundRevokeService->revoke(
            refund: $refund,
            actor: $request->user(),
            data: $request->validated(),
            request: $request,
        );

        return redirect()
            ->route('refunds.show', $refund)
            ->with('status', 'refund-revoked');
    }

    public function rerouteExecutionMethod(
        RerouteRefundExecutionMethodRequest $request,
        RefundRequest $refund,
    ): RedirectResponse {
        $this->authorize('rerouteExecutionMethod', $refund);

        $this->refundExecutionMethodRerouteService->reroute(
            refund: $refund,
            actor: $request->user(),
            reason: $request->string('reroute_reason')->trim()->toString(),
            request: $request,
        );

        return redirect()
            ->route('refunds.show', $refund)
            ->with('status', 'refund-execution-method-rerouted');
    }
}
