<?php

namespace App\Services\Workforce;

use App\Enums\AttendanceDayStatus;
use App\Enums\WorkforceAuditEvent;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\AuditLogService;
use App\Services\Operations\WorkCalendarService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
final class AutoLeaveAutoResolver
{
    public const TIMEZONE = 'Asia/Kolkata';

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly PayrollMonthLockService $payrollMonthLockService,
        private readonly WorkCalendarService $workCalendarService,
    ) {}

    public function resolveIfActive(
        User $employee,
        Carbon $workDate,
        string $reason = 'auto_resolved_on_login',
        ?User $actor = null,
        ?Carbon $loginAt = null,
    ): ?WorkforceAutoLeaveIncident {
        $day = $workDate->copy()->timezone(self::TIMEZONE)->startOfDay();

        if ($this->payrollMonthLockService->isMonthLocked($day)) {
            return null;
        }

        $dateKey = $day->toDateString();

        return DB::transaction(function () use ($employee, $dateKey, $reason, $actor, $loginAt): ?WorkforceAutoLeaveIncident {
            $incident = WorkforceAutoLeaveIncident::query()
                ->where('user_id', $employee->id)
                ->whereDate('work_date', $dateKey)
                ->lockForUpdate()
                ->first();

            if ($incident === null || $incident->isReversed()) {
                return null;
            }

            $incident->forceFill([
                'reversed_at' => now(),
                'reversed_by_user_id' => $actor?->id,
                'reversal_reason' => $reason,
            ])->save();

            $attendance = WorkforceAttendanceDay::query()
                ->where('user_id', $employee->id)
                ->whereDate('work_date', $dateKey)
                ->lockForUpdate()
                ->first();

            $loginAtIst = ($loginAt ?? now())->copy()->timezone(self::TIMEZONE);
            $minutesLate = $this->resolveMinutesLate($employee, $attendance, $loginAtIst);

            if ($attendance !== null) {
                $attendance->forceFill([
                    'is_on_leave' => false,
                    'status' => AttendanceDayStatus::Late,
                    'on_time_login' => false,
                    'minutes_late' => $minutesLate,
                    'status_reason' => $reason,
                ])->save();
            }

            $this->auditLogService->log(
                userId: $actor?->id,
                event: WorkforceAuditEvent::AutoLeaveMarkedPresent->value,
                auditable: $incident,
                oldValues: [
                    'status' => 'auto_leave',
                    'reversed_at' => null,
                ],
                newValues: [
                    'user_id' => $employee->id,
                    'work_date' => $dateKey,
                    'previous_status' => 'auto_leave',
                    'new_status' => 'late',
                    'auto_resolved' => true,
                    'reason' => $reason,
                    'minutes_late' => $minutesLate,
                    'reversed_by_user_id' => $actor?->id,
                    'reversed_at' => $incident->reversed_at?->toIso8601String(),
                ],
            );

            return $incident->fresh() ?? $incident;
        });
    }

    private function resolveMinutesLate(User $employee, ?WorkforceAttendanceDay $attendance, Carbon $loginAt): int
    {
        $existing = (int) ($attendance?->minutes_late ?? 0);

        if ($existing > 0) {
            return $existing;
        }

        $comparison = $this->workCalendarService->compareLoginToSchedule($employee, $loginAt);
        $computed = (int) ($comparison['minutes_late'] ?? 0);

        return max(1, $computed);
    }
}