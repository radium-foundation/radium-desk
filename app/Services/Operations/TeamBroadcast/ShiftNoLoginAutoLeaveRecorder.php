<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Enums\AttendanceDayStatus;
use App\Enums\WorkCalendarDayStatus;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records one Auto Leave incident per person per IST date and mirrors it onto
 * the attendance register without clearing session metrics that already exist.
 */
final class ShiftNoLoginAutoLeaveRecorder
{
    public function graceMinutes(int $priorIncidentsThisMonth): int
    {
        return match (true) {
            $priorIncidentsThisMonth <= 0 => 35,
            $priorIncidentsThisMonth === 1 => 25,
            $priorIncidentsThisMonth === 2 => 15,
            default => 5,
        };
    }

    /**
     * Prior Auto Leave incidents in the same calendar month, including days
     * HR later marked Present. Today's date is not included.
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public function priorIncidentCounts(array $userIds, Carbon $workDate): array
    {
        if ($userIds === []) {
            return [];
        }

        $start = $workDate->copy()->startOfMonth()->toDateString();
        $before = $workDate->toDateString();

        $counts = [];

        $rows = DB::table('workforce_auto_leave_incidents')
            ->selectRaw('user_id, COUNT(*) as incident_count')
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<', $before)
            ->groupBy('user_id')
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->user_id] = (int) $row->incident_count;
        }

        return $counts;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, true>
     */
    public function reversedUserIds(string $workDate, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $reversed = [];

        foreach (WorkforceAutoLeaveIncident::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $workDate)
            ->whereNotNull('reversed_at')
            ->pluck('user_id') as $userId) {
            $reversed[(int) $userId] = true;
        }

        return $reversed;
    }

    /**
     * Active incidents that still need their one group alert.
     *
     * @return list<array{id: int, name: string, shift: string, grace: int, prior: int}>
     */
    public function activePeople(string $workDate): array
    {
        $incidents = WorkforceAutoLeaveIncident::query()
            ->with('user')
            ->whereDate('work_date', $workDate)
            ->whereNull('reversed_at')
            ->orderBy('user_id')
            ->get();

        $people = [];

        foreach ($incidents as $incident) {
            if ($incident->user === null) {
                continue;
            }

            $people[] = [
                'id' => (int) $incident->user_id,
                'name' => (string) $incident->user->name,
                'shift' => (string) $incident->shift_start,
                'grace' => (int) $incident->grace_minutes,
                'prior' => (int) $incident->prior_incidents,
            ];
        }

        return $people;
    }

    public function ensureMarked(int $userId, string $workDate, string $shift, int $graceMinutes, int $priorIncidents): void
    {
        DB::transaction(function () use ($userId, $workDate, $shift, $graceMinutes, $priorIncidents): void {
            $existing = WorkforceAutoLeaveIncident::query()
                ->where('user_id', $userId)
                ->whereDate('work_date', $workDate)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->isReversed()) {
                    return;
                }

                $this->applyAutoLeaveStatus($userId, $workDate);

                return;
            }

            try {
                WorkforceAutoLeaveIncident::query()->create([
                    'user_id' => $userId,
                    'work_date' => $workDate,
                    'shift_start' => $shift,
                    'grace_minutes' => $graceMinutes,
                    'prior_incidents' => $priorIncidents,
                    'marked_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return;
            }

            $this->applyAutoLeaveStatus($userId, $workDate);
        });
    }

    private function applyAutoLeaveStatus(int $userId, string $workDate): void
    {
        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $workDate)
            ->first();

        if ($day !== null) {
            if ($day->status_reason === WorkforceAutoLeaveIncident::OVERRIDE_STATUS_REASON) {
                return;
            }

            $day->forceFill([
                'status' => AttendanceDayStatus::OnLeave,
                'status_reason' => WorkforceAutoLeaveIncident::STATUS_REASON,
                'is_on_leave' => true,
            ])->save();

            return;
        }

        WorkforceAttendanceDay::query()->create([
            'user_id' => $userId,
            'work_date' => $workDate,
            'status' => AttendanceDayStatus::OnLeave,
            'status_reason' => WorkforceAutoLeaveIncident::STATUS_REASON,
            'calendar_status' => WorkCalendarDayStatus::LeaveApproved,
            'is_working_day' => true,
            'is_company_holiday' => false,
            'is_on_leave' => true,
            'has_schedule' => true,
            'computed_at' => now(),
            'source_version' => 1,
        ]);
    }
}
