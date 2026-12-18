<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Enums\AttendanceDayStatus;
use App\Enums\WorkCalendarDayStatus;
use App\Models\CompanyHoliday;
use App\Models\TeamMemberWorkSchedule;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Models\WorkSession;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\WorkCalendarService;
use App\Services\Workforce\AutoLeaveCaseRedistributionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records one Auto Leave incident per person per IST date and mirrors it onto
 * the attendance register without clearing session metrics that already exist.
 *
 * The monthly incident ladder is 20, 15, 10, then 5 minutes past shift start.
 * Three earlier desktop logins that were more than 10 minutes late tighten
 * every later day in the month to 10 minutes when that is stricter.
 */
final class ShiftNoLoginAutoLeaveRecorder
{
    public const LATE_LOGIN_FREE_DAYS = 3;

    public const LATE_LOGIN_LIMIT_MINUTES = 10;

    public function __construct(
        private readonly WorkCalendarService $calendar,
        private readonly ApprovedLeaveCoverage $leave,
    ) {}

    public function graceMinutes(int $priorIncidentsThisMonth): int
    {
        return match (true) {
            $priorIncidentsThisMonth <= 0 => 20,
            $priorIncidentsThisMonth === 1 => 15,
            $priorIncidentsThisMonth === 2 => 10,
            default => 5,
        };
    }

    /**
     * Incident ladder, capped at 10 minutes once three late desktop logins
     * have already been used this month. The cap never loosens a tighter rung.
     */
    public function effectiveGraceMinutes(int $priorIncidentsThisMonth, int $priorLateLoginDaysThisMonth): int
    {
        return min(
            $this->graceMinutes($priorIncidentsThisMonth),
            $priorLateLoginDaysThisMonth >= self::LATE_LOGIN_FREE_DAYS
                ? self::LATE_LOGIN_LIMIT_MINUTES
                : PHP_INT_MAX,
        );
    }

    public function usesLateLoginLimit(int $priorIncidentsThisMonth, int $appliedGraceMinutes): bool
    {
        return $appliedGraceMinutes < $this->graceMinutes($priorIncidentsThisMonth);
    }

    /**
     * Prior Auto Leave incidents in the same calendar month, including days
     * HR later marked Present or auto-resolved to Late. Days reversed because
     * an approved leave already covered them are excused and do not tighten
     * the grace ladder. Today's date is not included.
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
            ->where(function ($query): void {
                $query->whereNull('reversal_reason')
                    ->orWhere('reversal_reason', 'not like', WorkforceAutoLeaveIncident::REVERSAL_REASON_APPROVED_LEAVE.'%');
            })
            ->groupBy('user_id')
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->user_id] = (int) $row->incident_count;
        }

        return $counts;
    }

    /**
     * Working days this IST month, strictly before today, whose first
     * attributable desktop login was more than 10 minutes after shift start.
     *
     * Approved leave, weekly off, company holiday, and days already stored in
     * workforce_auto_leave_incidents are left out so one day is not counted twice.
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public function priorLateLoginDayCounts(array $userIds, Carbon $workDate): array
    {
        if ($userIds === []) {
            return [];
        }

        $today = $workDate->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $monthStart = $today->copy()->startOfMonth();

        if ($today->lte($monthStart)) {
            return [];
        }

        $startKey = $monthStart->toDateString();
        $todayKey = $today->toDateString();
        $incidentDays = $this->incidentDayKeys($userIds, $startKey, $todayKey);
        $firstLogin = $this->firstDesktopLogins($userIds, $startKey, $todayKey, $incidentDays);

        if ($firstLogin === []) {
            return [];
        }

        $schedules = $this->schedulesByUser($userIds);
        $holidays = $this->holidayKeys($startKey, $todayKey);
        $leaveByDate = [];
        $counts = [];

        foreach ($firstLogin as $key => $loginAt) {
            [$userId, $dateKey] = array_map('strval', explode('|', $key, 2));
            $userId = (int) $userId;

            if (isset($holidays[$dateKey])) {
                continue;
            }

            $covering = array_values(array_filter(
                $schedules[$userId] ?? [],
                fn (TeamMemberWorkSchedule $schedule): bool => $this->coversDate($schedule, $dateKey),
            ));

            if (count($covering) !== 1) {
                continue;
            }

            $day = Carbon::parse($dateKey.' 00:00:00', AgentPerformanceWindow::TIMEZONE);

            if (! $this->calendar->isWorkingDay($covering[0], $day)) {
                continue;
            }

            if (! array_key_exists($dateKey, $leaveByDate)) {
                $leaveByDate[$dateKey] = $this->leave->forDate($day);
            }

            if (isset($leaveByDate[$dateKey][$userId])) {
                continue;
            }

            $shiftStart = $this->calendar->expectedWorkStartAt($covering[0], $day);

            if ($loginAt->lte($shiftStart->copy()->addMinutes(self::LATE_LOGIN_LIMIT_MINUTES))) {
                continue;
            }

            $counts[$userId] = ($counts[$userId] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<string, true>
     */
    private function incidentDayKeys(array $userIds, string $startKey, string $todayKey): array
    {
        $keys = [];

        $rows = DB::table('workforce_auto_leave_incidents')
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', $startKey)
            ->whereDate('work_date', '<', $todayKey)
            ->get(['user_id', 'work_date']);

        foreach ($rows as $row) {
            $keys[(int) $row->user_id.'|'.$this->plainDate($row->work_date)] = true;
        }

        return $keys;
    }

    /**
     * Earliest attributable desktop login on each prior working date.
     *
     * @param  list<int>  $userIds
     * @param  array<string, true>  $incidentDays
     * @return array<string, Carbon>
     */
    private function firstDesktopLogins(array $userIds, string $startKey, string $todayKey, array $incidentDays): array
    {
        $sessions = WorkSession::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', $startKey)
            ->whereDate('work_date', '<', $todayKey)
            ->where(function ($query): void {
                $query->where('is_attributable', true)
                    ->orWhereNull('is_attributable');
            })
            ->whereNotNull('login_at')
            ->orderBy('login_at')
            ->get(['user_id', 'work_date', 'login_at', 'is_attributable']);

        $first = [];

        foreach ($sessions as $session) {
            if ($session->is_attributable === false || $session->login_at === null || $session->work_date === null) {
                continue;
            }

            $key = (int) $session->user_id.'|'.$session->work_date->toDateString();

            if (isset($incidentDays[$key]) || isset($first[$key])) {
                continue;
            }

            $first[$key] = $session->login_at->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        }

        return $first;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, list<TeamMemberWorkSchedule>>
     */
    private function schedulesByUser(array $userIds): array
    {
        $grouped = [];

        foreach (TeamMemberWorkSchedule::query()->whereIn('user_id', $userIds)->orderBy('id')->get() as $schedule) {
            $grouped[(int) $schedule->user_id][] = $schedule;
        }

        return $grouped;
    }

    /**
     * @return array<string, true>
     */
    private function holidayKeys(string $startKey, string $todayKey): array
    {
        $keys = [];

        foreach (CompanyHoliday::query()
            ->whereDate('holiday_date', '>=', $startKey)
            ->whereDate('holiday_date', '<', $todayKey)
            ->pluck('holiday_date') as $holiday) {
            $keys[$this->plainDate($holiday)] = true;
        }

        return $keys;
    }

    private function coversDate(TeamMemberWorkSchedule $schedule, string $dateKey): bool
    {
        $from = $schedule->effective_from?->toDateString();

        if ($from !== null && $from > $dateKey) {
            return false;
        }

        $to = $schedule->effective_to?->toDateString();

        return $to === null || $to >= $dateKey;
    }

    private function plainDate(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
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
        $created = false;

        DB::transaction(function () use ($userId, $workDate, $shift, $graceMinutes, $priorIncidents, &$created): void {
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

            $created = true;
            $this->applyAutoLeaveStatus($userId, $workDate);
        });

        if (! $created) {
            return;
        }

        try {
            app(AutoLeaveCaseRedistributionService::class)->redistribute($userId);
        } catch (\Throwable $exception) {
            Log::error('workforce.auto_leave.redistribute_failed', [
                'user_id' => $userId,
                'work_date' => $workDate,
                'message' => $exception->getMessage(),
            ]);
        }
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
