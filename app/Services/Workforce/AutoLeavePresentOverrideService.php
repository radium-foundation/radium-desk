<?php

namespace App\Services\Workforce;

use App\Enums\AttendanceDayStatus;
use App\Enums\WorkforceAuditEvent;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\AuditLogService;
use App\Support\Workforce\AutoLeaveOverrideAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AutoLeavePresentOverrideService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly PayrollMonthLockService $payrollMonthLockService,
    ) {}

    public function markPresent(User $actor, int $userId, string $workDate, ?string $reason): WorkforceAutoLeaveIncident
    {
        if (! AutoLeaveOverrideAccess::allows($actor)) {
            throw new AuthorizationException('You cannot override Auto Leave.');
        }

        $day = Carbon::parse($workDate)->startOfDay();
        $dateKey = $day->toDateString();
        $cleanReason = trim((string) ($reason ?? ''));
        $cleanReason = $cleanReason === '' ? null : $cleanReason;

        if ($this->payrollMonthLockService->isMonthLocked($day)) {
            throw ValidationException::withMessages([
                'auto_leave' => 'This month is payroll locked. Auto Leave cannot be overridden.',
            ]);
        }

        return DB::transaction(function () use ($actor, $userId, $dateKey, $cleanReason): WorkforceAutoLeaveIncident {
            $incident = WorkforceAutoLeaveIncident::query()
                ->where('user_id', $userId)
                ->whereDate('work_date', $dateKey)
                ->lockForUpdate()
                ->first();

            if ($incident === null || $incident->isReversed()) {
                throw ValidationException::withMessages([
                    'auto_leave' => 'This day is not an active Auto Leave.',
                ]);
            }

            $incident->forceFill([
                'reversed_at' => now(),
                'reversed_by_user_id' => $actor->id,
                'reversal_reason' => $cleanReason,
            ])->save();

            $attendance = WorkforceAttendanceDay::query()
                ->where('user_id', $userId)
                ->whereDate('work_date', $dateKey)
                ->lockForUpdate()
                ->first();

            if ($attendance !== null) {
                $attendance->forceFill([
                    'status' => AttendanceDayStatus::OnTime,
                    'status_reason' => WorkforceAutoLeaveIncident::OVERRIDE_STATUS_REASON,
                    'is_on_leave' => false,
                    'on_time_login' => true,
                    'minutes_late' => 0,
                ])->save();
            }

            $this->auditLogService->log(
                userId: $actor->id,
                event: WorkforceAuditEvent::AutoLeaveMarkedPresent->value,
                auditable: $incident,
                oldValues: [
                    'status' => 'auto_leave',
                    'reversed_at' => null,
                ],
                newValues: [
                    'user_id' => $userId,
                    'work_date' => $dateKey,
                    'previous_status' => 'auto_leave',
                    'new_status' => 'present',
                    'reason' => $cleanReason,
                    'reversed_by_user_id' => $actor->id,
                    'reversed_at' => $incident->reversed_at?->toIso8601String(),
                ],
            );

            return $incident->fresh() ?? $incident;
        });
    }
}
