<?php

namespace App\Services\Workforce;

use App\Enums\AttendanceDayStatus;
use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkforceAuditEvent;
use App\Models\LeaveRequest;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\AuditLogService;
use Illuminate\Support\Carbon;

/**
 * Reverses an active missed-login Auto Leave once an approved leave covers that day.
 *
 * HR "Mark Present" and login auto-resolve stay on the grace ladder. A reversal
 * recorded here is excused: the explanation gate and unexcused repeat counts
 * ignore reversed incidents, and the grace ladder skips this reason prefix.
 */
final class ApprovedLeaveAutoLeaveReversal
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly PayrollMonthLockService $payrollMonthLockService,
    ) {}

    /**
     * Active Auto Leave rows covered by an approved leave request.
     *
     * @return list<array{incident: WorkforceAutoLeaveIncident, leave: LeaveRequest}>
     */
    public function unreversedOverlaps(?int $userId = null, ?string $workDate = null): array
    {
        $query = WorkforceAutoLeaveIncident::query()
            ->whereNull('reversed_at')
            ->orderBy('id');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($workDate !== null && $workDate !== '') {
            $query->whereDate('work_date', $workDate);
        }

        $matches = [];

        foreach ($query->get() as $incident) {
            $leave = $this->coveringApprovedLeave($incident);

            if ($leave === null) {
                continue;
            }

            $matches[] = [
                'incident' => $incident,
                'leave' => $leave,
            ];
        }

        return $matches;
    }

    /**
     * Reverse every active Auto Leave inside this approved request's covered dates.
     *
     * @return list<WorkforceAutoLeaveIncident>
     */
    public function reverseForApprovedLeave(LeaveRequest $leave, ?int $actorUserId): array
    {
        if ($leave->status !== LeaveRequestStatus::Approved) {
            return [];
        }

        [$start, $end] = $this->coveredRange($leave);

        $incidents = WorkforceAutoLeaveIncident::query()
            ->where('user_id', $leave->user_id)
            ->whereNull('reversed_at')
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $reversed = [];

        foreach ($incidents as $incident) {
            if ($this->reverseLockedIncident($incident, $leave, $actorUserId)) {
                $reversed[] = $incident;
            }
        }

        return $reversed;
    }

    public function reverseOne(int $incidentId, int $leaveRequestId, ?int $actorUserId): bool
    {
        $incident = WorkforceAutoLeaveIncident::query()
            ->whereKey($incidentId)
            ->lockForUpdate()
            ->first();

        if ($incident === null || $incident->isReversed()) {
            return false;
        }

        $leave = LeaveRequest::query()->find($leaveRequestId);

        if (! $leave instanceof LeaveRequest || ! $this->leaveCoversIncident($leave, $incident)) {
            return false;
        }

        return $this->reverseLockedIncident($incident, $leave, $actorUserId);
    }

    private function reverseLockedIncident(
        WorkforceAutoLeaveIncident $incident,
        LeaveRequest $leave,
        ?int $actorUserId,
    ): bool {
        if ($incident->isReversed()) {
            return false;
        }

        $workDate = $incident->work_date?->copy()->startOfDay();

        if ($workDate !== null && $this->payrollMonthLockService->isMonthLocked($workDate)) {
            return false;
        }

        $reason = WorkforceAutoLeaveIncident::approvedLeaveReversalReason((int) $leave->id);
        $dateKey = $incident->work_date?->toDateString();

        $incident->forceFill([
            'reversed_at' => now(),
            'reversed_by_user_id' => $actorUserId,
            'reversal_reason' => $reason,
        ])->save();

        $attendanceStatus = $this->reconcileAttendance($incident, $leave);

        $this->auditLogService->log(
            userId: $actorUserId,
            event: WorkforceAuditEvent::AutoLeaveReversedByApprovedLeave->value,
            auditable: $incident,
            oldValues: [
                'status' => 'auto_leave',
                'reversed_at' => null,
            ],
            newValues: [
                'user_id' => (int) $incident->user_id,
                'work_date' => $dateKey,
                'leave_request_id' => (int) $leave->id,
                'previous_status' => 'auto_leave',
                'new_status' => $attendanceStatus,
                'reason' => $reason,
                'reversed_by_user_id' => $actorUserId,
                'reversed_at' => $incident->reversed_at?->toIso8601String(),
                'legacy_event' => WorkforceAuditEvent::AutoLeaveReversedByApprovedLeave->legacyEvent(),
            ],
        );

        return true;
    }

    private function reconcileAttendance(WorkforceAutoLeaveIncident $incident, LeaveRequest $leave): string
    {
        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $incident->user_id)
            ->whereDate('work_date', $incident->work_date?->toDateString())
            ->lockForUpdate()
            ->first();

        if ($day === null || $day->status_reason !== WorkforceAutoLeaveIncident::STATUS_REASON) {
            return $day?->status?->value ?? AttendanceDayStatus::OnLeave->value;
        }

        $status = $leave->duration === LeaveDuration::HalfDay
            ? AttendanceDayStatus::HalfDay
            : AttendanceDayStatus::OnLeave;

        $day->forceFill([
            'status' => $status,
            'status_reason' => null,
            'is_on_leave' => true,
        ])->save();

        return $status->value;
    }

    private function coveringApprovedLeave(WorkforceAutoLeaveIncident $incident): ?LeaveRequest
    {
        $dateKey = $incident->work_date?->toDateString();

        if ($dateKey === null) {
            return null;
        }

        return LeaveRequest::query()
            ->where('user_id', $incident->user_id)
            ->where('status', LeaveRequestStatus::Approved)
            ->where(function ($query) use ($dateKey): void {
                $query->where(function ($requested) use ($dateKey): void {
                    $requested->whereDate('start_date', '<=', $dateKey)
                        ->whereDate('end_date', '>=', $dateKey);
                })->orWhere(function ($effective) use ($dateKey): void {
                    $effective->whereNotNull('policy_effective_start_date')
                        ->whereDate('policy_effective_start_date', '<=', $dateKey)
                        ->whereDate('policy_effective_end_date', '>=', $dateKey);
                });
            })
            ->orderByDesc('id')
            ->first();
    }

    private function leaveCoversIncident(LeaveRequest $leave, WorkforceAutoLeaveIncident $incident): bool
    {
        if ($leave->status !== LeaveRequestStatus::Approved) {
            return false;
        }

        if ((int) $leave->user_id !== (int) $incident->user_id) {
            return false;
        }

        $date = $incident->work_date?->copy()->startOfDay();

        if ($date === null) {
            return false;
        }

        [$start, $end] = $this->coveredRange($leave);

        return $date->gte($start) && $date->lte($end);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function coveredRange(LeaveRequest $leave): array
    {
        $start = $leave->start_date->copy()->startOfDay();
        $end = $leave->end_date->copy()->startOfDay();
        $policyStart = $leave->policyEffectiveStart();
        $policyEnd = $leave->policyEffectiveEnd();

        if ($policyStart->lt($start)) {
            $start = $policyStart;
        }

        if ($policyEnd->gt($end)) {
            $end = $policyEnd;
        }

        return [$start, $end];
    }
}
