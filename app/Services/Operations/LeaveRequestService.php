<?php

namespace App\Services\Operations;

use App\Contracts\Workforce\WorkforceEventPublisher;
use App\Data\Operations\LeavePolicyEvaluation;
use App\Data\Workforce\WorkforceEvent;
use App\Enums\LeaveApprovalSource;
use App\Enums\LeaveDuration;
use App\Enums\LeavePayClass;
use App\Enums\LeaveRequestStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannelType;
use App\Enums\WorkforceAuditEvent;
use App\Enums\WorkforceEventType;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\LeaveRequestDecisionNotification;
use App\Notifications\LeaveRequestSubmittedNotification;
use App\Services\AuditLogService;
use App\Services\Notifications\NotificationAuthorityService;
use App\Services\Operations\LeavePolicy\LeaveAutoApprovalEvaluator;
use App\Services\Operations\LeavePolicy\LeaveCoverageGuard;
use App\Services\Operations\LeavePolicy\LeaveManualExceptionGuard;
use App\Services\Operations\LeavePolicy\LeavePolicyOrchestrator;
use App\Services\Telegram\TelegramBotService;
use App\Services\Workforce\ApprovedLeaveAutoLeaveReversal;
use App\Services\Workforce\PayrollMonthLockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveRequestService
{
    public function __construct(
        private readonly NotificationAuthorityService $notificationAuthority,
        private readonly TelegramBotService $telegramBot,
        private readonly AuditLogService $auditLogService,
        private readonly AttendanceRegisterService $attendanceRegisterService,
        private readonly WorkforceEventPublisher $workforceEventPublisher,
        private readonly PayrollMonthLockService $payrollMonthLockService,
        private readonly LeavePolicyOrchestrator $leavePolicyOrchestrator,
        private readonly LeaveCoverageGuard $leaveCoverageGuard,
        private readonly LeaveManualExceptionGuard $leaveManualExceptionGuard,
        private readonly LeaveAutoApprovalEvaluator $leaveAutoApprovalEvaluator,
        private readonly ApprovedLeaveAutoLeaveReversal $approvedLeaveAutoLeaveReversal,
    ) {}

    private const AUTO_APPROVAL_REVIEW_NOTES = 'Auto-approved by leave policy rules';

    public function earliestPermittedStartDate(?Carbon $at = null): Carbon
    {
        $at ??= now();

        $retroactiveDays = max(0, (int) config('workforce_calendar.retroactive_leave_days', 2));

        return $at->copy()->startOfDay()->subDays($retroactiveDays);
    }

    /**
     * @param  array{start_date: string, end_date: string, reason: string, duration?: string, pay_class?: string, manual_exception?: bool|int|string}  $data
     */
    public function submit(User $requester, array $data): LeaveRequest
    {
        $startDate = Carbon::parse($data['start_date'])->startOfDay();
        $endDate = Carbon::parse($data['end_date'])->startOfDay();
        $duration = LeaveDuration::tryFrom((string) ($data['duration'] ?? LeaveDuration::FullDay->value))
            ?? LeaveDuration::FullDay;
        $manualException = filter_var($data['manual_exception'] ?? false, FILTER_VALIDATE_BOOL);

        $autoApproved = false;

        $leaveRequest = DB::transaction(function () use ($requester, $data, $startDate, $endDate, $duration, $manualException, &$autoApproved): LeaveRequest {
            $this->lockSubmittingUserForUpdate($requester);
            $this->lockActiveLeaveRequestsFor($requester);
            $this->leaveCoverageGuard->lockCoverageGroupRows($requester);

            $this->leavePolicyOrchestrator->assertEmployeeDurationAllowed($duration);

            $submittedAt = now();
            $policy = $this->leavePolicyOrchestrator->evaluateSubmission(
                requester: $requester,
                requestedStart: $startDate,
                requestedEnd: $endDate,
                duration: $duration,
                manualException: $manualException,
                submittedAt: $submittedAt,
            );

            $this->payrollMonthLockService->assertLeaveWritable($policy->effectiveStart, $policy->effectiveEnd);
            $this->assertPermittedStartDate($startDate);
            $this->assertValidDateRange($startDate, $endDate);
            $this->assertDurationMatchesRange($duration, $startDate, $endDate);
            $this->assertNoOverlappingLeave($requester, $policy->effectiveStart, $policy->effectiveEnd);

            $autoSnapshot = $this->leavePolicyOrchestrator->autoApprovalSnapshot(
                $policy,
                $requester,
                $duration,
                $manualException,
            );

            $leaveRequest = LeaveRequest::query()->create([
                'user_id' => $requester->id,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'policy_effective_start_date' => $policy->effectiveStart->toDateString(),
                'policy_effective_end_date' => $policy->effectiveEnd->toDateString(),
                'reason' => $data['reason'],
                'duration' => $duration,
                'pay_class' => LeavePayClass::tryFrom((string) ($data['pay_class'] ?? LeavePayClass::Paid->value))
                    ?? LeavePayClass::Paid,
                'status' => LeaveRequestStatus::Pending,
                'approval_source' => LeaveApprovalSource::Manual,
                'policy_phase' => (string) config('leave_policy.auto_approval.phase', 'pilot_1'),
                'requires_manual_review' => $policy->requiresManualReview,
                'is_manual_exception' => $manualException,
                'notice_calendar_days' => $policy->noticeCalendarDays,
                'policy_metadata' => array_merge($policy->metadata, ['auto_approval' => $autoSnapshot]),
            ]);

            $leaveRequest = $leaveRequest->fresh(['user']);

            $this->auditLeaveEvent(
                event: WorkforceAuditEvent::LeaveSubmitted,
                userId: $requester->id,
                leaveRequest: $leaveRequest,
                newValues: [
                    'requester_id' => $requester->id,
                    'start_date' => $leaveRequest->start_date->toDateString(),
                    'end_date' => $leaveRequest->end_date->toDateString(),
                    'policy_effective_start_date' => $leaveRequest->policy_effective_start_date?->toDateString(),
                    'policy_effective_end_date' => $leaveRequest->policy_effective_end_date?->toDateString(),
                    'duration' => $leaveRequest->duration->value,
                    'status' => LeaveRequestStatus::Pending->value,
                    'is_manual_exception' => $manualException,
                    'requires_manual_review' => $policy->requiresManualReview,
                    'auto_approval' => $autoSnapshot,
                ],
            );

            $autoApproved = $this->attemptAutoApprovalWithinSubmitTransaction(
                leaveRequest: $leaveRequest,
                requester: $requester,
                policy: $policy,
                duration: $duration,
                manualException: $manualException,
            );

            if ($autoApproved) {
                $leaveRequest = $leaveRequest->fresh(['user', 'reviewer']);
            }

            return $leaveRequest;
        });

        if ($autoApproved) {
            $this->applyApprovedLeavePostCommitEffects($leaveRequest);
            $this->notifyRequesterOfDecision($leaveRequest);
        } else {
            $this->notifyApproversOfSubmission($leaveRequest);
        }

        return $leaveRequest;
    }

    /**
     * @param  array{start_date: string, end_date: string, reason: string, duration?: string}  $data
     */
    public function updatePending(User $requester, LeaveRequest $leaveRequest, array $data): LeaveRequest
    {
        $startDate = Carbon::parse($data['start_date'])->startOfDay();
        $endDate = Carbon::parse($data['end_date'])->startOfDay();
        $duration = LeaveDuration::tryFrom((string) ($data['duration'] ?? LeaveDuration::FullDay->value))
            ?? LeaveDuration::FullDay;

        $manualException = filter_var($data['manual_exception'] ?? $leaveRequest->is_manual_exception, FILTER_VALIDATE_BOOL);

        $leaveRequest = DB::transaction(function () use ($requester, $leaveRequest, $data, $startDate, $endDate, $duration, $manualException): LeaveRequest {
            $lockedLeaveRequest = $this->lockLeaveRequest($leaveRequest);

            if ((int) $lockedLeaveRequest->user_id !== (int) $requester->id) {
                throw ValidationException::withMessages([
                    'leave_request' => 'You can only edit your own leave requests.',
                ]);
            }

            if ($lockedLeaveRequest->status !== LeaveRequestStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => 'Only pending leave requests can be edited.',
                ]);
            }

            $this->lockSubmittingUserForUpdate($requester);
            $this->lockActiveLeaveRequestsFor($requester);
            $this->leaveCoverageGuard->lockCoverageGroupRows($requester);
            $this->leavePolicyOrchestrator->assertEmployeeDurationAllowed($duration);

            $submittedAt = $lockedLeaveRequest->created_at ?? now();
            $policy = $this->leavePolicyOrchestrator->evaluateSubmission(
                requester: $requester,
                requestedStart: $startDate,
                requestedEnd: $endDate,
                duration: $duration,
                manualException: $manualException,
                submittedAt: $submittedAt,
                excludeLeaveRequestId: $lockedLeaveRequest->id,
            );

            $this->payrollMonthLockService->assertLeaveWritable($policy->effectiveStart, $policy->effectiveEnd);
            $this->assertPermittedStartDate($startDate);
            $this->assertValidDateRange($startDate, $endDate);
            $this->assertDurationMatchesRange($duration, $startDate, $endDate);
            $this->assertNoOverlappingLeave(
                user: $requester,
                startDate: $policy->effectiveStart,
                endDate: $policy->effectiveEnd,
                excludeLeaveRequestId: $lockedLeaveRequest->id,
            );

            $autoSnapshot = $this->leavePolicyOrchestrator->autoApprovalSnapshot(
                $policy,
                $requester,
                $duration,
                $manualException,
            );

            $lockedLeaveRequest->fill([
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'policy_effective_start_date' => $policy->effectiveStart->toDateString(),
                'policy_effective_end_date' => $policy->effectiveEnd->toDateString(),
                'reason' => $data['reason'],
                'duration' => $duration,
                'requires_manual_review' => $policy->requiresManualReview,
                'is_manual_exception' => $manualException,
                'notice_calendar_days' => $policy->noticeCalendarDays,
                'policy_metadata' => array_merge($policy->metadata, ['auto_approval' => $autoSnapshot]),
            ])->save();

            $lockedLeaveRequest = $lockedLeaveRequest->fresh(['user']);

            $this->auditLeaveEvent(
                event: WorkforceAuditEvent::LeaveUpdated,
                userId: $requester->id,
                leaveRequest: $lockedLeaveRequest,
                newValues: [
                    'requester_id' => $requester->id,
                    'start_date' => $lockedLeaveRequest->start_date->toDateString(),
                    'end_date' => $lockedLeaveRequest->end_date->toDateString(),
                    'duration' => $lockedLeaveRequest->duration->value,
                    'status' => LeaveRequestStatus::Pending->value,
                    'reason' => $lockedLeaveRequest->reason,
                ],
            );

            return $lockedLeaveRequest;
        });

        return $leaveRequest;
    }

    public function canManage(User $user): bool
    {
        return $user->can('leave-requests.manage');
    }

    public function assertNoOverlappingLeaveForAmendment(
        User $user,
        Carbon $startDate,
        Carbon $endDate,
        ?int $excludeLeaveRequestId = null,
    ): void {
        $this->assertNoOverlappingLeave(
            user: $user,
            startDate: $startDate,
            endDate: $endDate,
            excludeLeaveRequestId: $excludeLeaveRequestId,
            statuses: [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved],
        );
    }

    /**
     * @param  array{authorized_override?: bool|int|string, authorized_override_reason?: string|null}  $approvalOptions
     */
    public function approve(
        LeaveRequest $leaveRequest,
        User $reviewer,
        ?string $reviewNotes = null,
        array $approvalOptions = [],
    ): LeaveRequest {
        $this->assertReviewNotesProvided($reviewNotes);

        $authorizedOverride = filter_var($approvalOptions['authorized_override'] ?? false, FILTER_VALIDATE_BOOL);
        $overrideReason = $authorizedOverride
            ? trim((string) ($approvalOptions['authorized_override_reason'] ?? ''))
            : '';

        if ($authorizedOverride && $overrideReason === '') {
            $overrideReason = trim((string) $reviewNotes);
        }

        if ($authorizedOverride && $overrideReason === '') {
            throw ValidationException::withMessages([
                'authorized_override_reason' => 'A reason is required for an authorized Management override.',
            ]);
        }

        if ($authorizedOverride && ! $reviewer->can('leave-requests.manage')) {
            throw ValidationException::withMessages([
                'authorized_override' => 'Authorized overrides require leave management permission.',
            ]);
        }

        $leaveRequest->loadMissing('user');
        $requester = $leaveRequest->user;

        $this->useInnoDbReadCommittedForConcurrency();

        $leaveRequest = DB::transaction(function () use ($leaveRequest, $reviewer, $reviewNotes, $authorizedOverride, $overrideReason, $requester): LeaveRequest {
            if ($requester !== null) {
                $this->leaveCoverageGuard->lockCoverageGroupRows($requester);
            }

            $lockedLeaveRequest = $this->lockLeaveRequest($leaveRequest);

            $this->assertCanReview($reviewer, $lockedLeaveRequest);

            $previousStatus = $lockedLeaveRequest->status;

            if ($authorizedOverride) {
                if (! in_array($previousStatus, [LeaveRequestStatus::Pending, LeaveRequestStatus::Rejected], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Only pending or rejected leave requests can be approved with an authorized override.',
                    ]);
                }
            } elseif ($previousStatus !== LeaveRequestStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => 'Only pending leave requests can be approved.',
                ]);
            }

            $effectiveStart = $lockedLeaveRequest->policyEffectiveStart();
            $effectiveEnd = $lockedLeaveRequest->policyEffectiveEnd();

            $this->payrollMonthLockService->assertLeaveWritable($effectiveStart, $effectiveEnd);

            $requester = $lockedLeaveRequest->user ?? $requester;

            if ($requester !== null) {
                $this->lockActiveLeaveRequestsFor($requester);

                $this->leaveManualExceptionGuard->assertManualExceptionAllowedOnApprove(
                    $lockedLeaveRequest,
                    $authorizedOverride,
                );

                if (! $authorizedOverride) {
                    $this->leaveCoverageGuard->assertCoverageAllows(
                        $requester,
                        $effectiveStart,
                        $effectiveEnd,
                        excludeLeaveRequestIds: [$lockedLeaveRequest->id],
                        countPendingPeerLeaves: false,
                    );
                }

                $this->assertNoOverlappingLeave(
                    user: $requester,
                    startDate: $effectiveStart,
                    endDate: $effectiveEnd,
                    excludeLeaveRequestId: $lockedLeaveRequest->id,
                    statuses: [LeaveRequestStatus::Approved],
                );
            }

            $approvalSource = $authorizedOverride
                ? LeaveApprovalSource::AuthorizedOverride
                : ($lockedLeaveRequest->is_manual_exception
                    ? LeaveApprovalSource::ManualException
                    : LeaveApprovalSource::Manual);

            $lockedLeaveRequest->fill([
                'status' => LeaveRequestStatus::Approved,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_notes' => $reviewNotes,
                'approval_source' => $approvalSource,
                'authorized_override' => $authorizedOverride,
                'authorized_override_by' => $authorizedOverride ? $reviewer->id : null,
                'authorized_override_reason' => $authorizedOverride ? $overrideReason : null,
            ])->save();

            $lockedLeaveRequest = $lockedLeaveRequest->fresh(['user', 'reviewer']);
            $selfApproved = (int) $lockedLeaveRequest->user_id === (int) $reviewer->id;

            $this->auditLeaveEvent(
                event: WorkforceAuditEvent::LeaveApproved,
                userId: $reviewer->id,
                leaveRequest: $lockedLeaveRequest,
                newValues: [
                    'reviewer_id' => $reviewer->id,
                    'approved_by' => $reviewer->id,
                    'actor' => $reviewer->id,
                    'self_approved' => $selfApproved,
                    'reviewed_at' => $lockedLeaveRequest->reviewed_at?->toIso8601String(),
                    'status' => $lockedLeaveRequest->status->value,
                    'previous_status' => $previousStatus->value,
                    'review_notes' => $lockedLeaveRequest->review_notes,
                    'authorized_override' => $authorizedOverride,
                    'authorized_override_reason' => $authorizedOverride ? $overrideReason : null,
                ],
            );

            $this->approvedLeaveAutoLeaveReversal->reverseForApprovedLeave($lockedLeaveRequest, $reviewer->id);

            return $lockedLeaveRequest;
        });

        $this->applyApprovedLeavePostCommitEffects($leaveRequest);
        $this->notifyRequesterOfDecision($leaveRequest);

        return $leaveRequest;
    }

    public function reject(LeaveRequest $leaveRequest, User $reviewer, ?string $reviewNotes = null): LeaveRequest
    {
        $this->assertReviewNotesProvided($reviewNotes);

        $leaveRequest = DB::transaction(function () use ($leaveRequest, $reviewer, $reviewNotes): LeaveRequest {
            $lockedLeaveRequest = $this->lockLeaveRequest($leaveRequest);

            $this->assertCanReview($reviewer, $lockedLeaveRequest);

            if ($lockedLeaveRequest->status !== LeaveRequestStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => 'Only pending leave requests can be rejected.',
                ]);
            }

            $this->payrollMonthLockService->assertLeaveWritable(
                $lockedLeaveRequest->start_date->copy()->startOfDay(),
                $lockedLeaveRequest->end_date->copy()->startOfDay(),
            );

            $lockedLeaveRequest->fill([
                'status' => LeaveRequestStatus::Rejected,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_notes' => $reviewNotes,
            ])->save();

            $lockedLeaveRequest = $lockedLeaveRequest->fresh(['user', 'reviewer']);
            $selfRejected = (int) $lockedLeaveRequest->user_id === (int) $reviewer->id;

            $this->auditLeaveEvent(
                event: WorkforceAuditEvent::LeaveRejected,
                userId: $reviewer->id,
                leaveRequest: $lockedLeaveRequest,
                newValues: [
                    'reviewer_id' => $reviewer->id,
                    'rejected_by' => $reviewer->id,
                    'actor' => $reviewer->id,
                    'self_rejected' => $selfRejected,
                    'reviewed_at' => $lockedLeaveRequest->reviewed_at?->toIso8601String(),
                    'status' => $lockedLeaveRequest->status->value,
                    'review_notes' => $lockedLeaveRequest->review_notes,
                ],
            );

            return $lockedLeaveRequest;
        });

        $this->publishLeaveEvent(WorkforceEventType::LeaveRejected, $leaveRequest);
        $this->notifyRequesterOfDecision($leaveRequest);

        return $leaveRequest;
    }

    public function canReview(User $reviewer, LeaveRequest $leaveRequest): bool
    {
        if (! $reviewer->can('leave-requests.review')) {
            return false;
        }

        if (! $this->isDesignatedApprover($reviewer)) {
            return false;
        }

        $requester = $leaveRequest->user;

        if ($requester === null) {
            return false;
        }

        // Leave Authority may review every request, including their own.
        // Self-approval remains blocked for every non-designated user (they never reach here).
        return true;
    }

    public function assertCanReview(User $reviewer, LeaveRequest $leaveRequest): void
    {
        if (! $this->canReview($reviewer, $leaveRequest)) {
            throw ValidationException::withMessages([
                'reviewer' => 'You are not allowed to review this leave request.',
            ]);
        }
    }

    public function designatedApproverEmail(): string
    {
        return strtolower(trim((string) config('workforce.leave_approver.email', '')));
    }

    public function isDesignatedApprover(User $user): bool
    {
        $email = $this->designatedApproverEmail();

        if ($email === '' || ! $user->is_active || $user->trashed()) {
            return false;
        }

        return strcasecmp((string) $user->email, $email) === 0;
    }

    public function designatedApprover(): ?User
    {
        $email = $this->designatedApproverEmail();

        if ($email === '') {
            return null;
        }

        return User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)
            ->first();
    }

    /**
     * Pending leave rows for the action-first approvals surfaces.
     *
     * @return Collection<int, LeaveRequest>
     */
    public function pendingApprovals(?Carbon $at = null): Collection
    {
        $at ??= now();

        return LeaveRequest::query()
            ->with(['user'])
            ->where('status', LeaveRequestStatus::Pending)
            ->orderBy('start_date')
            ->orderBy('id')
            ->get()
            ->sortBy(function (LeaveRequest $leaveRequest) use ($at): array {
                $coversToday = $this->pendingCoversDay($leaveRequest, $at) ? 0 : 1;

                return [
                    $coversToday,
                    $leaveRequest->start_date?->timestamp ?? 0,
                    $leaveRequest->id,
                ];
            })
            ->values();
    }

    /**
     * @return array{today: Collection<int, LeaveRequest>, upcoming: Collection<int, LeaveRequest>}
     */
    public function pendingApprovalsGrouped(?Carbon $at = null): array
    {
        $at ??= now();
        $pending = $this->pendingApprovals($at);

        return [
            'today' => $pending
                ->filter(fn (LeaveRequest $leaveRequest): bool => $this->pendingCoversDay($leaveRequest, $at))
                ->values(),
            'upcoming' => $pending
                ->reject(fn (LeaveRequest $leaveRequest): bool => $this->pendingCoversDay($leaveRequest, $at))
                ->values(),
        ];
    }

    public function pendingCoversDay(LeaveRequest $leaveRequest, ?Carbon $at = null): bool
    {
        $at ??= now();
        $day = $at->copy()->startOfDay();

        if ($leaveRequest->start_date === null || $leaveRequest->end_date === null) {
            return false;
        }

        return $leaveRequest->start_date->copy()->startOfDay()->lte($day)
            && $leaveRequest->end_date->copy()->startOfDay()->gte($day);
    }

    public function pendingAgeLabel(LeaveRequest $leaveRequest, ?Carbon $at = null): string
    {
        $at ??= now();
        $submittedAt = $leaveRequest->created_at;

        if ($submittedAt === null) {
            return 'Submitted recently';
        }

        $days = (int) $submittedAt->copy()->startOfDay()->diffInDays($at->copy()->startOfDay());

        return match (true) {
            $days <= 0 => 'Submitted today',
            $days === 1 => 'Submitted 1 day ago',
            default => "Submitted {$days} days ago",
        };
    }

    public function leaveDatesLabel(LeaveRequest $leaveRequest): string
    {
        $start = $leaveRequest->start_date;
        $end = $leaveRequest->end_date;

        if ($start === null || $end === null) {
            return '—';
        }

        if ($start->isSameDay($end)) {
            if ($start->isToday()) {
                return 'Today';
            }

            return $start->format('j M');
        }

        return $start->format('j M').'–'.$end->format('j M');
    }

    public function coversDate(LeaveRequest $leaveRequest, Carbon $date): bool
    {
        if ($leaveRequest->status !== LeaveRequestStatus::Approved) {
            return false;
        }

        $day = $date->copy()->startOfDay();

        return $day->gte($leaveRequest->start_date->startOfDay())
            && $day->lte($leaveRequest->end_date->endOfDay());
    }

    private function useInnoDbReadCommittedForConcurrency(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    private function lockLeaveRequest(LeaveRequest $leaveRequest): LeaveRequest
    {
        return LeaveRequest::query()
            ->whereKey($leaveRequest->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockActiveLeaveRequestsFor(User $user): void
    {
        LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                LeaveRequestStatus::Pending->value,
                LeaveRequestStatus::Approved->value,
            ])
            ->lockForUpdate()
            ->get();
    }

    /**
     * Serialize leave submissions per employee when no pending/approved rows exist yet.
     */
    private function lockSubmittingUserForUpdate(User $user): void
    {
        User::query()
            ->whereKey($user->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function applyApprovedLeavePostCommitEffects(LeaveRequest $leaveRequest): void
    {
        $requester = $leaveRequest->user;

        if ($requester !== null) {
            $this->attendanceRegisterService->refreshDateRange(
                user: $requester,
                startDate: $leaveRequest->policyEffectiveStart(),
                endDate: $leaveRequest->policyEffectiveEnd(),
            );
        }

        $this->publishLeaveEvent(WorkforceEventType::LeaveApproved, $leaveRequest);
    }

    private function attemptAutoApprovalWithinSubmitTransaction(
        LeaveRequest $leaveRequest,
        User $requester,
        LeavePolicyEvaluation $policy,
        LeaveDuration $duration,
        bool $manualException,
    ): bool {
        if (! $this->leaveAutoApprovalEvaluator->isEnabled()) {
            return false;
        }

        $structural = $this->leaveAutoApprovalEvaluator->evaluatePhaseStructure(
            $requester,
            $policy,
            $duration,
            $manualException,
        );

        if (! $structural['eligible']) {
            return false;
        }

        $lockedLeaveRequest = $this->lockLeaveRequest($leaveRequest);

        if ($lockedLeaveRequest->status !== LeaveRequestStatus::Pending) {
            return false;
        }

        $effectiveStart = $lockedLeaveRequest->policyEffectiveStart();
        $effectiveEnd = $lockedLeaveRequest->policyEffectiveEnd();

        try {
            $this->leaveCoverageGuard->assertCoverageAllows(
                $requester,
                $effectiveStart,
                $effectiveEnd,
                excludeLeaveRequestIds: [$lockedLeaveRequest->id],
                countPendingPeerLeaves: false,
            );
        } catch (ValidationException) {
            return false;
        }

        $this->assertNoOverlappingLeave(
            user: $requester,
            startDate: $effectiveStart,
            endDate: $effectiveEnd,
            excludeLeaveRequestId: $lockedLeaveRequest->id,
            statuses: [LeaveRequestStatus::Approved],
        );

        $lockedLeaveRequest->fill([
            'status' => LeaveRequestStatus::Approved,
            'reviewed_by' => null,
            'reviewed_at' => now(),
            'review_notes' => self::AUTO_APPROVAL_REVIEW_NOTES,
            'approval_source' => LeaveApprovalSource::Auto,
        ])->save();

        $lockedLeaveRequest = $lockedLeaveRequest->fresh(['user', 'reviewer']);

        $this->auditLeaveEvent(
            event: WorkforceAuditEvent::LeaveApproved,
            userId: $requester->id,
            leaveRequest: $lockedLeaveRequest,
            newValues: [
                'reviewer_id' => null,
                'approved_by' => null,
                'actor' => $requester->id,
                'self_approved' => false,
                'auto_approved' => true,
                'reviewed_at' => $lockedLeaveRequest->reviewed_at?->toIso8601String(),
                'status' => $lockedLeaveRequest->status->value,
                'review_notes' => $lockedLeaveRequest->review_notes,
                'approval_source' => LeaveApprovalSource::Auto->value,
                'auto_approval_phase' => $structural['phase'],
            ],
        );

        $this->approvedLeaveAutoLeaveReversal->reverseForApprovedLeave($lockedLeaveRequest, null);

        return true;
    }

    /**
     * @param  list<LeaveRequestStatus>  $statuses
     */
    private function assertNoOverlappingLeave(
        User $user,
        Carbon $startDate,
        Carbon $endDate,
        ?int $excludeLeaveRequestId = null,
        ?array $statuses = null,
    ): void {
        $statuses ??= [LeaveRequestStatus::Pending, LeaveRequestStatus::Approved];

        $statusValues = array_map(
            static fn (LeaveRequestStatus $status): string => $status->value,
            $statuses,
        );

        $overlapExists = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', $statusValues)
            ->when(
                $excludeLeaveRequestId !== null,
                fn ($query) => $query->where('id', '!=', $excludeLeaveRequestId),
            )
            ->where(function ($query) use ($startDate, $endDate): void {
                $startKey = $startDate->toDateString();
                $endKey = $endDate->toDateString();
                $query->where(function ($q) use ($startKey, $endKey): void {
                    $q->whereNotNull('policy_effective_start_date')
                        ->whereDate('policy_effective_start_date', '<=', $endKey)
                        ->whereDate('policy_effective_end_date', '>=', $startKey);
                })->orWhere(function ($q) use ($startKey, $endKey): void {
                    $q->whereNull('policy_effective_start_date')
                        ->whereDate('start_date', '<=', $endKey)
                        ->whereDate('end_date', '>=', $startKey);
                });
            })
            ->exists();

        if ($overlapExists) {
            throw ValidationException::withMessages([
                'start_date' => 'This leave request overlaps an existing pending or approved leave request.',
            ]);
        }
    }

    public function assertPermittedStartDate(Carbon $startDate): void
    {
        if ($startDate->lt($this->earliestPermittedStartDate())) {
            throw ValidationException::withMessages([
                'start_date' => 'Leave cannot start before '.$this->earliestPermittedStartDate()->toDateString().'.',
            ]);
        }
    }

    public function assertValidDateRange(Carbon $startDate, Carbon $endDate): void
    {
        if ($endDate->lt($startDate)) {
            throw ValidationException::withMessages([
                'end_date' => 'The end date must be on or after the start date.',
            ]);
        }
    }

    public function assertDurationMatchesRange(
        LeaveDuration $duration,
        Carbon $startDate,
        Carbon $endDate,
    ): void {
        if ($duration === LeaveDuration::HalfDay && ! $startDate->isSameDay($endDate)) {
            throw ValidationException::withMessages([
                'duration' => 'Half day leave must be for a single date.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $newValues
     */
    private function auditLeaveEvent(
        WorkforceAuditEvent $event,
        int $userId,
        LeaveRequest $leaveRequest,
        array $newValues,
    ): void {
        $this->auditLogService->log(
            userId: $userId,
            event: $event->value,
            auditable: $leaveRequest,
            newValues: [
                ...$newValues,
                'legacy_event' => $event->legacyEvent(),
            ],
        );
    }

    private function publishLeaveEvent(WorkforceEventType $type, LeaveRequest $leaveRequest): void
    {
        $this->workforceEventPublisher->publish(WorkforceEvent::make(
            type: $type,
            userId: (int) $leaveRequest->user_id,
            workDate: $leaveRequest->start_date->copy()->startOfDay(),
            payload: [
                'leave_request_id' => $leaveRequest->id,
                'start_date' => $leaveRequest->start_date->toDateString(),
                'end_date' => $leaveRequest->end_date->toDateString(),
                'status' => $leaveRequest->status->value,
                'reviewed_by' => $leaveRequest->reviewed_by,
            ],
        ));
    }

    private function notifyApproversOfSubmission(LeaveRequest $leaveRequest): void
    {
        foreach ($this->eligibleApprovers($leaveRequest) as $approver) {
            $this->dispatchLeaveNotification(
                recipient: $approver,
                leaveRequest: $leaveRequest,
                inAppNotification: new LeaveRequestSubmittedNotification($leaveRequest),
                telegramTitle: 'Leave Request Submitted',
                telegramMessage: $this->formatSubmittedTelegramMessage($leaveRequest),
            );
        }
    }

    private function notifyRequesterOfDecision(LeaveRequest $leaveRequest): void
    {
        $requester = $leaveRequest->user;

        if ($requester === null || ! $requester->is_active) {
            return;
        }

        $this->dispatchLeaveNotification(
            recipient: $requester,
            leaveRequest: $leaveRequest,
            inAppNotification: new LeaveRequestDecisionNotification($leaveRequest),
            telegramTitle: $this->decisionTelegramTitle($leaveRequest),
            telegramMessage: $this->formatDecisionTelegramMessage($leaveRequest),
        );
    }

    /**
     * @return Collection<int, User>
     */
    private function eligibleApprovers(LeaveRequest $leaveRequest): Collection
    {
        $approver = $this->designatedApprover();

        if ($approver === null || ! $this->canReview($approver, $leaveRequest)) {
            return collect();
        }

        // Do not notify the Leave Authority about her own submission.
        if ((int) $leaveRequest->user_id === (int) $approver->id) {
            return collect();
        }

        return collect([$approver]);
    }

    private function assertReviewNotesProvided(?string $reviewNotes): void
    {
        if (blank($reviewNotes)) {
            throw ValidationException::withMessages([
                'review_notes' => 'A review note is required when approving or rejecting leave.',
            ]);
        }
    }

    private function dispatchLeaveNotification(
        User $recipient,
        LeaveRequest $leaveRequest,
        LeaveRequestSubmittedNotification|LeaveRequestDecisionNotification $inAppNotification,
        string $telegramTitle,
        string $telegramMessage,
    ): void {
        if ($this->notificationAuthority->shouldDeliver(
            $recipient,
            NotificationCategory::LeaveApprovals,
            NotificationChannelType::InApp,
        )) {
            $recipient->notify($inAppNotification);
        }

        $this->dispatchTelegramNotification(
            recipient: $recipient,
            leaveRequest: $leaveRequest,
            title: $telegramTitle,
            message: $telegramMessage,
        );
    }

    private function dispatchTelegramNotification(
        User $recipient,
        LeaveRequest $leaveRequest,
        string $title,
        string $message,
    ): void {
        if (! $this->notificationAuthority->shouldDeliver(
            $recipient,
            NotificationCategory::LeaveApprovals,
            NotificationChannelType::Telegram,
        )) {
            $this->auditLeaveEvent(
                event: WorkforceAuditEvent::LeaveNotificationDispatched,
                userId: $leaveRequest->user_id,
                leaveRequest: $leaveRequest,
                newValues: [
                    'recipient_id' => $recipient->id,
                    'channel' => NotificationChannelType::Telegram->value,
                    'status' => 'skipped',
                    'title' => $title,
                    'message' => 'Telegram delivery blocked by notification authority.',
                ],
            );

            return;
        }

        if (! $this->telegramBot->isConfigured()) {
            $this->auditLeaveEvent(
                event: WorkforceAuditEvent::LeaveNotificationDispatched,
                userId: $leaveRequest->user_id,
                leaveRequest: $leaveRequest,
                newValues: [
                    'recipient_id' => $recipient->id,
                    'channel' => NotificationChannelType::Telegram->value,
                    'status' => 'failed',
                    'title' => $title,
                    'message' => 'Telegram bot token is not configured.',
                ],
            );

            return;
        }

        $sendResult = $this->telegramBot->sendMessage(
            chatId: (string) $recipient->telegram_chat_id,
            text: $message,
        );

        $this->auditLeaveEvent(
            event: WorkforceAuditEvent::LeaveNotificationDispatched,
            userId: $leaveRequest->user_id,
            leaveRequest: $leaveRequest,
            newValues: [
                'recipient_id' => $recipient->id,
                'channel' => NotificationChannelType::Telegram->value,
                'status' => $sendResult->success ? 'sent' : 'failed',
                'title' => $title,
                'message' => $sendResult->success ? null : $sendResult->error,
            ],
        );
    }

    private function formatSubmittedTelegramMessage(LeaveRequest $leaveRequest): string
    {
        $requester = $leaveRequest->user;
        $requesterName = $requester?->firstName() ?: 'A team member';
        $startDate = $leaveRequest->start_date->toDateString();
        $endDate = $leaveRequest->end_date->toDateString();
        $durationLabel = $leaveRequest->duration?->label() ?? 'Full Day';
        $datesLabel = $startDate === $endDate
            ? $startDate
            : "{$startDate} to {$endDate}";

        return implode("\n", [
            'Leave Request Submitted',
            '',
            "New leave request from {$requesterName}.",
            "Type: {$durationLabel}",
            "Dates: {$datesLabel}",
            'Reason: '.$leaveRequest->reason,
            '',
            'Review in Radium Desk.',
        ]);
    }

    private function formatDecisionTelegramMessage(LeaveRequest $leaveRequest): string
    {
        $reviewer = $leaveRequest->reviewer;
        $reviewerName = $reviewer?->firstName() ?: 'Operations';
        $startDate = $leaveRequest->start_date->toDateString();
        $endDate = $leaveRequest->end_date->toDateString();
        $durationLabel = $leaveRequest->duration?->label() ?? 'Full Day';
        $datesLabel = $startDate === $endDate
            ? $startDate
            : "{$startDate} to {$endDate}";
        $decision = match ($leaveRequest->status) {
            LeaveRequestStatus::Approved => 'approved',
            LeaveRequestStatus::Rejected => 'rejected',
            default => 'updated',
        };

        $lines = [
            'Leave Request '.ucfirst($decision),
            '',
            "Your {$durationLabel} leave request ({$datesLabel}) was {$decision} by {$reviewerName}.",
        ];

        if (
            $leaveRequest->status === LeaveRequestStatus::Rejected
            && filled($leaveRequest->review_notes)
        ) {
            $lines[] = 'Reason: '.$leaveRequest->review_notes;
        }

        $lines[] = '';
        $lines[] = 'View in Radium Desk.';

        return implode("\n", $lines);
    }

    private function decisionTelegramTitle(LeaveRequest $leaveRequest): string
    {
        return match ($leaveRequest->status) {
            LeaveRequestStatus::Approved => 'Leave Request Approved',
            LeaveRequestStatus::Rejected => 'Leave Request Rejected',
            default => 'Leave Request Updated',
        };
    }
}
