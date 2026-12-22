<?php

namespace App\Services;

use App\Data\Refunds\RefundCalculationResult;
use App\Enums\ApprovedRefundMethod;
use App\Enums\BusinessHoldType;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\RefundDeductionProfile;
use App\Enums\RefundDifferenceReason;
use App\Enums\RefundStatus;
use App\Events\Finance\RefundCompleted;
use App\Jobs\Refunds\RefundCompletionFollowUpJob;
use App\Models\Incident;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Operations\TeamMemberActivityService;
use App\Services\Refunds\DeskFirstWalletRefundCompletionGate;
use App\Services\Refunds\DeskFirstWalletRefundInterruptedCompletionRecorder;
use App\Services\Refunds\HardwareOrderRefundCaseGate;
use App\Services\Refunds\RefundExecutionInputGuard;
use App\Services\Refunds\RefundExecutorResolver;
use App\Services\Refunds\RefundWalletAutoApprovalEvaluator;
use App\Services\Refunds\WalletRefundDestinationResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RefundRequestService
{
    public function __construct(
        private readonly RefundReferenceService $referenceService,
        private readonly AuditLogService $auditLogService,
        private readonly RefundCalculationService $calculationService,
        private readonly RefundNotificationService $notificationService,
        private readonly RefundExecutorResolver $executorResolver,
        private readonly RefundCaseCloseService $caseCloseService,
        private readonly BusinessHoldService $businessHoldService,
        private readonly DashboardBroadcastService $dashboardBroadcastService,
        private readonly WalletRefundDestinationResolver $walletRefundDestinations,
        private readonly DeskFirstWalletRefundCompletionGate $deskFirstWalletRefundCompletionGate,
        private readonly DeskFirstWalletRefundInterruptedCompletionRecorder $deskFirstInterruptedCompletionRecorder,
        private readonly HardwareOrderRefundCaseGate $hardwareRefundCaseGate,
        private readonly RefundWalletAutoApprovalEvaluator $walletAutoApprovalEvaluator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, array $data, Request $request): RefundRequest
    {
        $referenceNo = $this->referenceService->generate();

        $autoApproved = false;

        $refund = DB::transaction(function () use ($user, $data, $referenceNo, $request, &$autoApproved): RefundRequest {
            $order = Order::query()->lockForUpdate()->findOrFail($data['order_id']);
            $this->hardwareRefundCaseGate->assertMayCreateRefund($order, $data);

            if (! empty($data['incident_id'])) {
                $incident = Incident::query()->lockForUpdate()->findOrFail($data['incident_id']);

                if ($this->businessHoldService->hasActiveHold($incident)) {
                    throw ValidationException::withMessages([
                        'refund' => 'This service case already has an active business hold.',
                    ]);
                }
            }

            $preferredMethod = CustomerPreferredRefundMethod::from(
                (string) ($data['customer_preferred_method'] ?? CustomerPreferredRefundMethod::Opm->value),
            );

            $profileKey = (string) ($data['deduction_profile_key'] ?? RefundDeductionProfile::FullRefund->value);

            $calculationInput = [
                'deduction_profile_key' => $profileKey,
                'cancellation_charges' => $data['cancellation_charges'] ?? null,
                'gst_on_cancellation' => $data['gst_on_cancellation'] ?? null,
                'other_deduction' => $data['other_deduction'] ?? null,
                'partial_difference_reason' => $data['partial_difference_reason'] ?? null,
                'partial_difference_notes' => $data['partial_difference_notes'] ?? null,
            ];

            if (array_key_exists('amount', $data) && $data['amount'] !== null && $data['amount'] !== '') {
                $calculationInput['refund_amount'] = $data['amount'];
            }

            $calculation = $this->calculationService->calculate($order, $calculationInput);
            $this->calculationService->assertValid($calculation);
            if ($preferredMethod === CustomerPreferredRefundMethod::Opm) {
                $this->calculationService->assertExternalRefundWithinCashfreeLeg($order, $calculation->refundAmount);
            }

            $channels = $this->normalizeChannels($data['communication_channels'] ?? ['email', 'whatsapp']);

            $refund = RefundRequest::query()->create([
                'order_id' => $order->id,
                'incident_id' => $data['incident_id'] ?? null,
                'reference_no' => $referenceNo,
                'amount' => $calculation->refundAmount,
                'refund_amount' => $calculation->refundAmount,
                'reason' => $data['reason'],
                'requester_remarks' => $data['remarks'],
                'customer_preferred_method' => $preferredMethod,
                'status' => RefundStatus::Pending,
                'total_paid_amount' => $calculation->totalPaidAmount,
                'already_refunded_amount' => $calculation->alreadyRefundedAmount,
                'maximum_refundable' => $calculation->maximumRefundable,
                'cancellation_charges' => $calculation->cancellationCharges,
                'gst_on_cancellation' => $calculation->gstOnCancellation,
                'other_deduction' => $calculation->otherDeduction,
                'total_deduction' => $calculation->totalDeduction,
                'deduction_profile_key' => $calculation->deductionProfileKey,
                'partial_difference_reason' => $calculation->partialDifferenceReason,
                'partial_difference_notes' => $calculation->partialDifferenceNotes,
                'communication_channels' => $channels,
                'deduction_snapshot' => $calculation->toArray(),
                'requested_by' => $user->id,
            ]);

            $autoApproved = $this->attemptAutoWalletApprovalWithinCreateTransaction(
                refund: $refund,
                order: $order,
                user: $user,
                calculation: $calculation,
                request: $request,
            );

            return $refund->fresh() ?? $refund;
        });

        if ($refund->incident_id !== null) {
            $incident = Incident::query()->find($refund->incident_id);

            if ($incident !== null) {
                $this->businessHoldService->activateRefundHold($incident, $refund, $user);
            }
        }

        $this->auditLogService->log(
            userId: $user->id,
            event: 'refund.requested',
            auditable: $refund,
            newValues: array_merge($this->financialSnapshot($refund), [
                'reference_no' => $refund->reference_no,
                'order_id' => $refund->order_id,
                'incident_id' => $refund->incident_id,
                'reason' => $refund->reason,
                'requester_remarks' => $refund->requester_remarks,
                'customer_preferred_method' => $refund->customer_preferred_method?->value,
                'communication_channels' => $refund->communication_channels,
                'status' => $refund->status->value,
            ]),
            request: $request,
        );

        // Preserve legacy audit event name for existing timeline consumers.
        $this->auditLogService->log(
            userId: $user->id,
            event: 'created',
            auditable: $refund,
            newValues: [
                'reference_no' => $refund->reference_no,
                'order_id' => $refund->order_id,
                'incident_id' => $refund->incident_id,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
                'requester_remarks' => $refund->requester_remarks,
                'status' => $refund->status->value,
            ],
            request: $request,
        );

        if (! $autoApproved) {
            $this->notificationService->notifyApproversOfSubmission($refund->fresh(['requester']) ?? $refund);
        }

        if ($refund->incident_id === null) {
            $this->dashboardBroadcastService->kpisUpdated($user);
        }

        if (
            $autoApproved
            && (bool) config('refunds.wallet_auto_approval.auto_execute', false)
            && $refund->status === RefundStatus::PendingExecution
            && $refund->approved_refund_method === ApprovedRefundMethod::Wallet
        ) {
            try {
                $refund = $this->complete($refund, $user, [
                    'execution_remarks' => 'Auto-executed by wallet refund policy',
                    'execution_source' => 'auto',
                ], $request);
            } catch (\Throwable $exception) {
                Log::warning('[Refunds] Wallet auto-execution failed after auto-approval; refund remains pending execution.', [
                    'refund_id' => $refund->id,
                    'reference_no' => $refund->reference_no,
                    'message' => $exception->getMessage(),
                ]);

                $this->auditLogService->log(
                    userId: $user->id,
                    event: 'refund.auto_execute_failed',
                    auditable: $refund,
                    newValues: [
                        'reference_no' => $refund->reference_no,
                        'status' => $refund->status->value,
                        'approved_refund_method' => $refund->approved_refund_method?->value,
                        'error' => $exception->getMessage(),
                    ],
                    request: $request,
                );

                $refund = $refund->fresh() ?? $refund;
            }
        }

        return $refund;
    }

    /**
     * Approve a pending refund and move it to pending execution.
     *
     * @param  array<string, mixed>  $data
     */
    public function approve(
        RefundRequest $refund,
        User $user,
        array $data,
        Request $request,
    ): RefundRequest {
        $approved = DB::transaction(function () use ($refund, $user, $data, $request): RefundRequest {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($refund->id);
            $this->ensurePendingApproval($locked);

            $order = Order::query()->lockForUpdate()->findOrFail($locked->order_id);

            $method = ApprovedRefundMethod::from((string) $data['approved_refund_method']);

            if ($method === ApprovedRefundMethod::Wallet) {
                $this->walletRefundDestinations->assertWalletApprovalAllowed($order->order_id);
            }

            $calculation = $this->calculationService->calculate($order, [
                'deduction_profile_key' => $data['deduction_profile_key']
                    ?? $locked->deduction_profile_key?->value
                    ?? RefundDeductionProfile::Custom->value,
                'cancellation_charges' => array_key_exists('cancellation_charges', $data)
                    ? $data['cancellation_charges']
                    : null,
                'gst_on_cancellation' => array_key_exists('gst_on_cancellation', $data)
                    ? $data['gst_on_cancellation']
                    : null,
                'other_deduction' => array_key_exists('other_deduction', $data)
                    ? $data['other_deduction']
                    : null,
                'refund_amount' => array_key_exists('refund_amount', $data)
                    ? $data['refund_amount']
                    : (array_key_exists('amount', $data) ? $data['amount'] : null),
                'partial_difference_reason' => $data['partial_difference_reason']
                    ?? $locked->partial_difference_reason?->value,
                'partial_difference_notes' => $data['partial_difference_notes']
                    ?? $locked->partial_difference_notes,
            ], $locked);

            if ($calculation->partialDifferenceReason === null
                && $calculation->refundAmount < $calculation->maximumRefundable - 0.001) {
                $inferredReason = match (true) {
                    $calculation->otherDeduction > 0
                        && $calculation->cancellationCharges <= 0 => RefundDifferenceReason::EngineerVisit->value,
                    $calculation->totalDeduction > 0 => RefundDifferenceReason::CancellationCharges->value,
                    default => RefundDifferenceReason::PartialRefund->value,
                };

                $calculation = new RefundCalculationResult(
                    totalPaidAmount: $calculation->totalPaidAmount,
                    alreadyRefundedAmount: $calculation->alreadyRefundedAmount,
                    maximumRefundable: $calculation->maximumRefundable,
                    cancellationCharges: $calculation->cancellationCharges,
                    gstOnCancellation: $calculation->gstOnCancellation,
                    otherDeduction: $calculation->otherDeduction,
                    totalDeduction: $calculation->totalDeduction,
                    refundAmount: $calculation->refundAmount,
                    deductionProfileKey: $calculation->deductionProfileKey,
                    partialDifferenceReason: $inferredReason,
                    partialDifferenceNotes: $calculation->partialDifferenceNotes,
                );
            }

            $this->calculationService->assertValid($calculation);
            if ($this->calculationService->isExternalRefundMethod($method)) {
                $this->calculationService->assertExternalRefundWithinCashfreeLeg(
                    $order,
                    $calculation->refundAmount,
                    $locked,
                );
            }

            return $this->promoteRefundToPendingExecution(
                locked: $locked,
                user: $user,
                method: $method,
                calculation: $calculation,
                request: $request,
                automatic: false,
                manualReviewNotes: $data['review_notes'] ?? null,
            );
        });

        $this->dashboardBroadcastService->kpisUpdated($user);

        return $approved;
    }

    public function reject(
        RefundRequest $refund,
        User $user,
        string $reviewNotes,
        Request $request,
    ): RefundRequest {
        $updated = DB::transaction(function () use ($refund, $user, $reviewNotes, $request): RefundRequest {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($refund->id);
            $this->ensurePendingApproval($locked);

            $oldValues = $this->reviewSnapshot($locked);

            $locked->update([
                'status' => RefundStatus::Rejected,
                'review_notes' => $reviewNotes,
                'reject_reason' => $reviewNotes,
                'refund_transaction_id' => null,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            $fresh = $locked->fresh();

            $this->auditLogService->log(
                userId: $user->id,
                event: 'refund.rejected',
                auditable: $fresh,
                oldValues: $oldValues,
                newValues: array_merge($this->reviewSnapshot($fresh), [
                    'reject_reason' => $fresh->reject_reason,
                    'reference_no' => $fresh->reference_no,
                ]),
                request: $request,
            );

            $this->auditLogService->log(
                userId: $user->id,
                event: 'rejected',
                auditable: $fresh,
                oldValues: $oldValues,
                newValues: $this->reviewSnapshot($fresh),
                request: $request,
            );

            app(TeamMemberActivityService::class)
                ->recordCaseAction($user);

            return $fresh;
        });

        $updated->loadMissing('incident');

        if ($updated->incident !== null) {
            $this->businessHoldService->clearActiveHold(
                incident: $updated->incident,
                actor: $user,
                source: 'refund_rejected',
                type: BusinessHoldType::Refund,
            );

            $this->businessHoldService->restoreToRequestingAgentAfterRefundRejected($updated, $user);
        }

        $this->notificationService->notifyRequesterOfDecision(
            $updated->fresh(['requester']) ?? $updated,
            'rejected',
        );

        $this->dashboardBroadcastService->kpisUpdated($user);

        return $updated;
    }

    /**
     * @param  array{
     *     execution_reference_no?: string|null,
     *     execution_transaction_id?: string|null,
     *     execution_remarks?: string|null,
     * }  $data
     */
    public function complete(
        RefundRequest $refund,
        User $user,
        array $data,
        Request $request,
    ): RefundRequest {
        $existing = $refund->fresh(['requester']);

        if ($existing !== null && $existing->status === RefundStatus::Closed) {
            throw ValidationException::withMessages([
                'refund' => 'This refund is already closed and cannot be completed again.',
            ]);
        }

        if ($existing !== null && $existing->status === RefundStatus::Completed) {
            $this->dispatchCompletionFollowUp($existing, $user);

            return $existing;
        }

        DB::transaction(function () use ($refund): void {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($refund->id);

            if ($locked->status !== RefundStatus::PendingExecution) {
                throw ValidationException::withMessages([
                    'refund' => 'Only refunds pending execution can be completed.',
                ]);
            }
        });

        $lockedForExecution = $refund->fresh(['order']);
        if ($lockedForExecution === null) {
            throw ValidationException::withMessages([
                'refund' => 'Refund could not be loaded for execution.',
            ]);
        }

        $executionSource = isset($data['execution_source']) && is_string($data['execution_source'])
            ? $data['execution_source']
            : null;

        $data = RefundExecutionInputGuard::sanitizeForCompletion($lockedForExecution, $data);

        $executionOrder = $lockedForExecution->order ?? $lockedForExecution->order()->first();
        if ($executionOrder !== null
            && $this->calculationService->isExternalRefundMethod($lockedForExecution->approved_refund_method)) {
            $this->calculationService->assertExternalRefundWithinCashfreeLeg(
                $executionOrder,
                (float) ($lockedForExecution->refund_amount ?? $lockedForExecution->amount),
                $lockedForExecution,
            );
        }

        try {
            $execution = $this->executorResolver->execute($lockedForExecution, $user, [
                'reference_number' => $data['execution_reference_no'] ?? null,
                'transaction_id' => $data['execution_transaction_id'] ?? null,
                'remarks' => $data['execution_remarks'] ?? null,
            ]);
        } catch (ValidationException $exception) {
            $this->deskFirstInterruptedCompletionRecorder->recordIfApplicable(
                $lockedForExecution,
                $user,
                $request,
                $exception,
            );

            throw $exception;
        }

        $this->deskFirstWalletRefundCompletionGate->assertMayComplete($lockedForExecution, $execution);

        $completed = DB::transaction(function () use ($lockedForExecution, $user, $execution, $request, $executionSource): RefundRequest {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($lockedForExecution->id);

            if ($locked->status !== RefundStatus::PendingExecution) {
                throw ValidationException::withMessages([
                    'refund' => 'Only refunds pending execution can be completed.',
                ]);
            }

            $oldValues = $this->executionSnapshot($locked);

            $locked->update([
                'status' => RefundStatus::Completed,
                'execution_reference_no' => $execution['reference_number'],
                'execution_transaction_id' => $execution['transaction_id'],
                'execution_remarks' => $execution['remarks'],
                'refund_transaction_id' => $execution['transaction_id'] ?? $locked->refund_transaction_id,
                'executed_by' => $user->id,
                'executed_at' => now(),
            ]);

            $fresh = $locked->fresh();

            $this->auditLogService->log(
                userId: $user->id,
                event: 'refund.completed',
                auditable: $fresh,
                oldValues: $oldValues,
                newValues: array_merge($this->executionSnapshot($fresh), [
                    'provider' => $execution['provider'],
                    'reference_no' => $fresh->reference_no,
                ], $executionSource !== null ? ['execution_source' => $executionSource] : []),
                request: $request,
            );

            app(TeamMemberActivityService::class)
                ->recordCaseAction($user);

            return $fresh;
        });

        RefundCompleted::dispatch($completed, $user);

        // Case close, holds, and customer comms run after the HTTP response so payout
        // completion is not lost to PHP max_execution_time on heavy post-commit work.
        $this->dispatchCompletionFollowUp($completed, $user);

        return $completed->fresh(['requester']) ?? $completed;
    }

    private function dispatchCompletionFollowUp(RefundRequest $refund, User $user): void
    {
        RefundCompletionFollowUpJob::dispatch($refund->id, $user->id)->afterResponse();
    }

    public function delete(RefundRequest $refund, User $user, Request $request): void
    {
        DB::transaction(function () use ($refund, $user, $request): void {
            $this->auditLogService->log(
                userId: $user->id,
                event: 'deleted',
                auditable: $refund,
                oldValues: [
                    'reference_no' => $refund->reference_no,
                    'status' => $refund->status->value,
                    'order_id' => $refund->order_id,
                ],
                request: $request,
            );

            $refund->delete();
        });
    }

    public function calculationPreview(Order $order, array $input = [], ?RefundRequest $exclude = null): RefundCalculationResult
    {
        return $this->calculationService->calculate($order, $input, $exclude);
    }

    private function attemptAutoWalletApprovalWithinCreateTransaction(
        RefundRequest $refund,
        Order $order,
        User $user,
        RefundCalculationResult $calculation,
        Request $request,
    ): bool {
        $evaluation = $this->walletAutoApprovalEvaluator->evaluate($refund, $order, $calculation);

        if (! $evaluation['eligible']) {
            return false;
        }

        $locked = RefundRequest::query()->lockForUpdate()->findOrFail($refund->id);
        $this->ensurePendingApproval($locked);

        $this->walletRefundDestinations->assertWalletApprovalAllowed($order->order_id);

        $approvalCalculation = $this->calculationService->calculate($order, [
            'deduction_profile_key' => RefundDeductionProfile::FullRefund->value,
            'refund_amount' => $locked->refund_amount ?? $locked->amount,
        ], $locked);

        $this->calculationService->assertValid($approvalCalculation);

        $this->promoteRefundToPendingExecution(
            locked: $locked,
            user: $user,
            method: ApprovedRefundMethod::Wallet,
            calculation: $approvalCalculation,
            request: $request,
            automatic: true,
        );

        return true;
    }

    private function promoteRefundToPendingExecution(
        RefundRequest $locked,
        User $user,
        ApprovedRefundMethod $method,
        RefundCalculationResult $calculation,
        Request $request,
        bool $automatic,
        ?string $manualReviewNotes = null,
    ): RefundRequest {
        $oldValues = $this->reviewSnapshot($locked);

        $locked->update([
            'status' => RefundStatus::PendingExecution,
            'approved_refund_method' => $method,
            'amount' => $calculation->refundAmount,
            'refund_amount' => $calculation->refundAmount,
            'total_paid_amount' => $calculation->totalPaidAmount,
            'already_refunded_amount' => $calculation->alreadyRefundedAmount,
            'maximum_refundable' => $calculation->maximumRefundable,
            'cancellation_charges' => $calculation->cancellationCharges,
            'gst_on_cancellation' => $calculation->gstOnCancellation,
            'other_deduction' => $calculation->otherDeduction,
            'total_deduction' => $calculation->totalDeduction,
            'deduction_profile_key' => $calculation->deductionProfileKey,
            'partial_difference_reason' => $calculation->partialDifferenceReason,
            'partial_difference_notes' => $calculation->partialDifferenceNotes,
            'deduction_snapshot' => $calculation->toArray(),
            'review_notes' => $automatic
                ? RefundWalletAutoApprovalEvaluator::REVIEW_NOTES
                : $manualReviewNotes,
            'reviewed_by' => $automatic ? null : $user->id,
            'reviewed_at' => now(),
        ]);

        $fresh = $locked->fresh();

        $approvalAudit = array_merge($this->reviewSnapshot($fresh), $this->financialSnapshot($fresh), [
            'approved_refund_method' => $method->value,
            'reference_no' => $fresh->reference_no,
        ]);

        if ($automatic) {
            $approvalAudit['approval_source'] = 'auto';
        }

        $this->auditLogService->log(
            userId: $user->id,
            event: 'refund.approved',
            auditable: $fresh,
            oldValues: $oldValues,
            newValues: $approvalAudit,
            request: $request,
        );

        $this->auditLogService->log(
            userId: $user->id,
            event: 'refund.execution_started',
            auditable: $fresh,
            newValues: array_merge([
                'status' => $fresh->status->value,
                'approved_refund_method' => $method->value,
                'reference_no' => $fresh->reference_no,
            ], $automatic ? ['approval_source' => 'auto'] : []),
            request: $request,
        );

        $this->auditLogService->log(
            userId: $user->id,
            event: 'approved',
            auditable: $fresh,
            oldValues: $oldValues,
            newValues: array_merge(
                $this->reviewSnapshot($fresh),
                $automatic ? ['approval_source' => 'auto'] : [],
            ),
            request: $request,
        );

        if (! $automatic) {
            app(TeamMemberActivityService::class)
                ->recordCaseAction($user);
        }

        return $fresh;
    }

    private function ensurePendingApproval(RefundRequest $refund): void
    {
        if ($refund->status !== RefundStatus::Pending) {
            throw ValidationException::withMessages([
                'refund' => 'Only pending refund requests can be reviewed.',
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeChannels(mixed $channels): array
    {
        if (! is_array($channels)) {
            return ['email', 'whatsapp'];
        }

        $normalized = [];

        foreach ($channels as $channel) {
            $value = strtolower(trim((string) $channel));
            if (in_array($value, ['email', 'whatsapp'], true)) {
                $normalized[] = $value;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewSnapshot(RefundRequest $refund): array
    {
        return [
            'status' => $refund->status->value,
            'review_notes' => $refund->review_notes,
            'reject_reason' => $refund->reject_reason,
            'refund_transaction_id' => $refund->refund_transaction_id,
            'approved_refund_method' => $refund->approved_refund_method?->value,
            'reviewed_by' => $refund->reviewed_by,
            'reviewed_at' => $refund->reviewed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function executionSnapshot(RefundRequest $refund): array
    {
        return [
            'status' => $refund->status->value,
            'execution_reference_no' => $refund->execution_reference_no,
            'execution_transaction_id' => $refund->execution_transaction_id,
            'execution_remarks' => $refund->execution_remarks,
            'executed_by' => $refund->executed_by,
            'executed_at' => $refund->executed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function financialSnapshot(RefundRequest $refund): array
    {
        return [
            'amount' => $refund->amount,
            'refund_amount' => $refund->refund_amount,
            'total_paid_amount' => $refund->total_paid_amount,
            'already_refunded_amount' => $refund->already_refunded_amount,
            'maximum_refundable' => $refund->maximum_refundable,
            'cancellation_charges' => $refund->cancellation_charges,
            'gst_on_cancellation' => $refund->gst_on_cancellation,
            'other_deduction' => $refund->other_deduction,
            'total_deduction' => $refund->total_deduction,
            'deduction_profile_key' => $refund->deduction_profile_key?->value,
            'partial_difference_reason' => $refund->partial_difference_reason?->value,
            'partial_difference_notes' => $refund->partial_difference_notes,
            'deduction_snapshot' => $refund->deduction_snapshot,
        ];
    }
}
