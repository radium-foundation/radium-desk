<?php

namespace App\Services\Operations;

use App\Contracts\Workforce\CalendarPolicy;
use App\Data\Operations\AttendanceDayResult;
use App\Enums\AttendanceDayStatus;
use App\Enums\LeaveDuration;
use App\Enums\WorkCalendarDayStatus;
use App\Enums\WorkSessionEndReason;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AttendanceDayCalculator
{
    public function __construct(
        private readonly CalendarPolicy $workCalendarService,
        private readonly OperationsRoleService $roleService,
    ) {}

    public function compute(
        User $user,
        Carbon $workDate,
        ?Carbon $referenceAt = null,
        bool $allowPreShiftSkip = true,
    ): ?AttendanceDayResult {
        if (! $this->roleService->isAttendanceTracked($user)) {
            return null;
        }

        $user->loadMissing('workSchedule');

        $workDate = $workDate->copy()->startOfDay();
        $referenceAt ??= now();
        $computedAt = $referenceAt->copy();
        $schedule = $this->workCalendarService->scheduleFor($user, $workDate);
        $sessions = $this->sessionsFor($user, $workDate);
        $this->flushOpenSessionMetrics($sessions, $referenceAt);
        $isCompanyHoliday = $this->workCalendarService->isCompanyHoliday($workDate);
        $hasSchedule = $schedule !== null;
        $isWeeklyOff = $hasSchedule && ! $this->workCalendarService->isWorkingDay($schedule, $workDate);
        $isWorkingDay = ! $isCompanyHoliday && ! $isWeeklyOff;
        $leaveDuration = $this->workCalendarService->approvedLeaveDuration($user, $workDate);
        $isOnLeave = $leaveDuration !== null;
        $isHalfDayLeave = $leaveDuration === LeaveDuration::HalfDay;
        $calendarStatus = WorkCalendarDayStatus::from(
            (string) ($this->workCalendarService->todayStatusFor($user, $this->referenceInstant($workDate, $referenceAt))['status'] ?? WorkCalendarDayStatus::NoSchedule->value),
        );
        $expectedWorkingMinutes = $schedule !== null
            ? $this->workCalendarService->expectedWorkingMinutes($schedule)
            : null;
        $sessionMetrics = $this->aggregateSessions($user, $sessions, $workDate);
        $openSession = $sessions->first(
            fn (WorkSession $session): bool => $session->isOpen() && $session->is_attributable !== false,
        );
        $hasSessions = $sessionMetrics['session_count'] > 0 || $openSession !== null;

        if (! $hasSessions) {
            if ($allowPreShiftSkip
                && $isWorkingDay
                && ! $isOnLeave
                && $workDate->isSameDay($referenceAt)
                && $schedule !== null
                && $referenceAt->lt($this->workCalendarService->expectedWorkStartAt($schedule, $workDate))
            ) {
                return null;
            }

            $status = match (true) {
                $isHalfDayLeave && $isWorkingDay => AttendanceDayStatus::HalfDay,
                $isOnLeave && $isWorkingDay => AttendanceDayStatus::OnLeave,
                $isCompanyHoliday || ! $isWorkingDay => AttendanceDayStatus::ScheduledOff,
                default => AttendanceDayStatus::NotStarted,
            };

            return $this->buildResult(
                user: $user,
                workDate: $workDate,
                status: $status,
                calendarStatus: $calendarStatus,
                isWorkingDay: $isWorkingDay,
                isCompanyHoliday: $isCompanyHoliday,
                isOnLeave: $isOnLeave,
                hasSchedule: $hasSchedule,
                sessionMetrics: $sessionMetrics,
                expectedWorkingMinutes: $expectedWorkingMinutes,
                openSession: null,
                referenceAt: $referenceAt,
                computedAt: $computedAt,
            );
        }

        if (! $isWorkingDay || $isCompanyHoliday) {
            return $this->buildResult(
                user: $user,
                workDate: $workDate,
                status: AttendanceDayStatus::Extra,
                calendarStatus: $calendarStatus,
                isWorkingDay: $isWorkingDay,
                isCompanyHoliday: $isCompanyHoliday,
                isOnLeave: $isOnLeave,
                hasSchedule: $hasSchedule,
                sessionMetrics: $sessionMetrics,
                expectedWorkingMinutes: $expectedWorkingMinutes,
                openSession: $openSession,
                referenceAt: $referenceAt,
                computedAt: $computedAt,
            );
        }

        if ($isHalfDayLeave) {
            return $this->buildResult(
                user: $user,
                workDate: $workDate,
                status: AttendanceDayStatus::HalfDay,
                calendarStatus: $calendarStatus,
                isWorkingDay: $isWorkingDay,
                isCompanyHoliday: $isCompanyHoliday,
                isOnLeave: $isOnLeave,
                hasSchedule: $hasSchedule,
                sessionMetrics: $sessionMetrics,
                expectedWorkingMinutes: $expectedWorkingMinutes,
                openSession: $openSession,
                referenceAt: $referenceAt,
                computedAt: $computedAt,
            );
        }

        if ($isOnLeave) {
            return $this->buildResult(
                user: $user,
                workDate: $workDate,
                status: AttendanceDayStatus::OnLeave,
                calendarStatus: $calendarStatus,
                isWorkingDay: $isWorkingDay,
                isCompanyHoliday: $isCompanyHoliday,
                isOnLeave: $isOnLeave,
                hasSchedule: $hasSchedule,
                sessionMetrics: $sessionMetrics,
                expectedWorkingMinutes: $expectedWorkingMinutes,
                openSession: $openSession,
                referenceAt: $referenceAt,
                computedAt: $computedAt,
            );
        }

        $shiftSnapshot = $schedule !== null
            ? app(PresenceEngineService::class)->shiftWorkSnapshot($user, $workDate)
            : null;

        if ($shiftSnapshot !== null
            && $shiftSnapshot['manual_logout_gap']
            && ! $shiftSnapshot['requirement_met']
        ) {
            $sessionMetrics['overtime_seconds'] = 0;
        }

        $status = $this->resolveWorkingDayStatus(
            user: $user,
            workDate: $workDate,
            sessions: $sessions,
            openSession: $openSession,
            referenceAt: $referenceAt,
            sessionMetrics: $sessionMetrics,
            schedule: $schedule,
            shiftSnapshot: $shiftSnapshot,
        );

        return $this->buildResult(
            user: $user,
            workDate: $workDate,
            status: $status,
            calendarStatus: $calendarStatus,
            isWorkingDay: $isWorkingDay,
            isCompanyHoliday: $isCompanyHoliday,
            isOnLeave: $isOnLeave,
            hasSchedule: $hasSchedule,
            sessionMetrics: $sessionMetrics,
            expectedWorkingMinutes: $expectedWorkingMinutes,
            openSession: $openSession,
            referenceAt: $referenceAt,
            computedAt: $computedAt,
        );
    }

    /**
     * @return Collection<int, WorkSession>
     */
    private function sessionsFor(User $user, Carbon $workDate): Collection
    {
        $dayStart = $workDate->copy()->startOfDay();

        $daySessions = WorkSession::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate->toDateString())
            ->orderBy('login_at')
            ->get();

        if ($daySessions->contains(fn (WorkSession $session): bool => $session->isOpen())) {
            return $daySessions;
        }

        $carryOverSession = WorkSession::query()
            ->where('user_id', $user->id)
            ->whereNull('logout_at')
            ->where('login_at', '<', $dayStart)
            ->latest('login_at')
            ->first();

        if ($carryOverSession === null) {
            return $daySessions;
        }

        return $daySessions
            ->push($carryOverSession)
            ->sortBy('login_at')
            ->values();
    }

    /**
     * @param  Collection<int, WorkSession>  $sessions
     */
    private function flushOpenSessionMetrics(Collection $sessions, Carbon $referenceAt): void
    {
        $now = now();
        $tickAt = $referenceAt->gt($now) ? $now->copy() : $referenceAt->copy();

        foreach ($sessions as $session) {
            if (! $session->isOpen()) {
                continue;
            }

            app(PresenceEngineService::class)->tickSession($session, $tickAt, hasActivity: false);
            $session->refresh();
        }
    }

    /**
     * @param  Collection<int, WorkSession>  $sessions
     * @return array{
     *     first_login_at: ?Carbon,
     *     last_logout_at: ?Carbon,
     *     on_time_login: ?bool,
     *     minutes_late: ?int,
     *     session_count: int,
     *     session_duration_seconds: int,
     *     active_duration_seconds: int,
     *     idle_duration_seconds: int,
     *     lunch_duration_seconds: int,
     *     break_duration_seconds: int,
     *     extra_idle_duration_seconds: int,
     *     overtime_seconds: int,
     *     away_timeout_count: int,
     *     manual_logout_count: int,
     * }
     */
    private function aggregateSessions(User $user, Collection $sessions, Carbon $workDate): array
    {
        $attributableSessions = $sessions->filter(
            fn (WorkSession $session): bool => $session->work_date->isSameDay($workDate)
                && $session->is_attributable !== false,
        );

        $firstSession = $attributableSessions->first() ?? $sessions->first();
        $lastClosedSession = $attributableSessions
            ->filter(fn (WorkSession $session): bool => $session->logout_at !== null)
            ->sortByDesc('logout_at')
            ->first();

        $firstLoginAt = $firstSession?->login_at;
        $onTimeLogin = $firstSession?->on_time_login;
        $minutesLate = null;

        if ($firstLoginAt !== null && $onTimeLogin === false) {
            $comparison = $this->workCalendarService->compareLoginToSchedule(
                $user,
                $firstLoginAt,
            );
            $minutesLate = $comparison['minutes_late'];
        }

        return [
            'first_login_at' => $firstLoginAt,
            'last_logout_at' => $lastClosedSession?->logout_at,
            'on_time_login' => $onTimeLogin,
            'minutes_late' => $minutesLate,
            'session_count' => $attributableSessions->count(),
            'session_duration_seconds' => (int) $attributableSessions->sum('session_duration_seconds'),
            'active_duration_seconds' => (int) $attributableSessions->sum('active_duration_seconds'),
            'idle_duration_seconds' => (int) $attributableSessions->sum('idle_duration_seconds'),
            'lunch_duration_seconds' => (int) $attributableSessions->sum('lunch_duration_seconds'),
            'break_duration_seconds' => (int) $attributableSessions->sum('break_duration_seconds'),
            'extra_idle_duration_seconds' => (int) $attributableSessions->sum('extra_idle_duration_seconds'),
            'overtime_seconds' => (int) $attributableSessions->sum('overtime_seconds'),
            'away_timeout_count' => $attributableSessions
                ->where('ended_reason', WorkSessionEndReason::AwayTimeout)
                ->count(),
            'manual_logout_count' => $attributableSessions
                ->where('ended_reason', WorkSessionEndReason::ManualLogout)
                ->count(),
        ];
    }

    /**
     * @param  Collection<int, WorkSession>  $sessions
     * @param  array<string, mixed>  $sessionMetrics
     * @param  array<string, mixed>|null  $shiftSnapshot
     */
    private function resolveWorkingDayStatus(
        User $user,
        Carbon $workDate,
        Collection $sessions,
        ?WorkSession $openSession,
        Carbon $referenceAt,
        array $sessionMetrics,
        ?TeamMemberWorkSchedule $schedule,
        ?array $shiftSnapshot = null,
    ): AttendanceDayStatus {
        if ($openSession !== null) {
            if ($this->isAwayDuringOpenSession($openSession, $referenceAt)) {
                return AttendanceDayStatus::Away;
            }

            return AttendanceDayStatus::Active;
        }

        // A manual logout that leaves the scheduled shift unfinished cannot be
        // repaired by an after-hours login. In-shift active time is what counts.
        if ($shiftSnapshot !== null
            && $shiftSnapshot['manual_logout_gap']
            && ! $shiftSnapshot['requirement_met']
            && (int) $shiftSnapshot['after_hours_active_seconds'] > 0
        ) {
            return AttendanceDayStatus::ShortAttendance;
        }

        // Phase 1: finalize closed days from effective worked time.
        // Auto-logout alone must never produce Present — only worked minutes do.
        $workedMinutes = intdiv(max(0, (int) $sessionMetrics['active_duration_seconds']), 60);

        if ($workedMinutes === 0) {
            return AttendanceDayStatus::NotStarted;
        }

        if ($workedMinutes < $this->shortAttendanceThresholdMinutes()) {
            return AttendanceDayStatus::ShortAttendance;
        }

        if ($sessionMetrics['on_time_login'] === false) {
            return AttendanceDayStatus::Late;
        }

        if ($sessionMetrics['on_time_login'] === true) {
            return AttendanceDayStatus::Completed;
        }

        if ($schedule !== null
            && $workDate->isSameDay($referenceAt)
            && $referenceAt->lt($this->workCalendarService->expectedWorkStartAt($schedule, $workDate))
        ) {
            return AttendanceDayStatus::OnTime;
        }

        return AttendanceDayStatus::Completed;
    }

    private function shortAttendanceThresholdMinutes(): int
    {
        return max(1, (int) config('workforce_calendar.short_attendance_minutes', 30));
    }

    private function isAwayDuringOpenSession(WorkSession $session, Carbon $referenceAt): bool
    {
        if (! $session->isOpen() || $session->last_activity_at === null) {
            return false;
        }

        $awayTimeoutMinutes = max(
            1,
            (int) config('presence.away_timeout_minutes', 15),
        );

        return $session->last_activity_at->lte(
            $referenceAt->copy()->subMinutes($awayTimeoutMinutes),
        );
    }

    /**
     * @param  array<string, mixed>  $sessionMetrics
     */
    private function buildResult(
        User $user,
        Carbon $workDate,
        AttendanceDayStatus $status,
        WorkCalendarDayStatus $calendarStatus,
        bool $isWorkingDay,
        bool $isCompanyHoliday,
        bool $isOnLeave,
        bool $hasSchedule,
        array $sessionMetrics,
        ?int $expectedWorkingMinutes,
        ?WorkSession $openSession,
        Carbon $referenceAt,
        Carbon $computedAt,
    ): AttendanceDayResult {
        return new AttendanceDayResult(
            userId: $user->id,
            workDate: $workDate,
            status: $status,
            calendarStatus: $calendarStatus,
            isWorkingDay: $isWorkingDay,
            isCompanyHoliday: $isCompanyHoliday,
            isOnLeave: $isOnLeave,
            hasSchedule: $hasSchedule,
            firstLoginAt: $sessionMetrics['first_login_at'],
            lastLogoutAt: $sessionMetrics['last_logout_at'],
            onTimeLogin: $sessionMetrics['on_time_login'],
            minutesLate: $sessionMetrics['minutes_late'],
            sessionCount: (int) $sessionMetrics['session_count'],
            sessionDurationSeconds: (int) $sessionMetrics['session_duration_seconds'],
            activeDurationSeconds: (int) $sessionMetrics['active_duration_seconds'],
            idleDurationSeconds: (int) $sessionMetrics['idle_duration_seconds'],
            lunchDurationSeconds: (int) $sessionMetrics['lunch_duration_seconds'],
            breakDurationSeconds: (int) $sessionMetrics['break_duration_seconds'],
            extraIdleDurationSeconds: (int) $sessionMetrics['extra_idle_duration_seconds'],
            overtimeSeconds: (int) $sessionMetrics['overtime_seconds'],
            awayTimeoutCount: (int) $sessionMetrics['away_timeout_count'],
            manualLogoutCount: (int) $sessionMetrics['manual_logout_count'],
            expectedWorkingMinutes: $expectedWorkingMinutes,
            finalizedAt: $this->resolveFinalizedAt(
                workDate: $workDate,
                openSession: $openSession,
                referenceAt: $referenceAt,
                computedAt: $computedAt,
                schedule: $this->workCalendarService->scheduleFor($user, $workDate),
            ),
            computedAt: $computedAt,
            sourceVersion: $this->sourceVersion(),
            statusReason: $status === AttendanceDayStatus::ShortAttendance
                ? 'short_attendance'
                : null,
        );
    }

    private function resolveFinalizedAt(
        Carbon $workDate,
        ?WorkSession $openSession,
        Carbon $referenceAt,
        Carbon $computedAt,
        ?TeamMemberWorkSchedule $schedule,
    ): ?Carbon {
        if ($openSession !== null) {
            return null;
        }

        if (! $workDate->isSameDay($referenceAt)) {
            return $computedAt;
        }

        if ($schedule === null) {
            return $workDate->copy()->endOfDay()->lte($referenceAt) ? $computedAt : null;
        }

        $shiftEnd = $this->workCalendarService->expectedWorkEndAt($schedule, $workDate);

        return $referenceAt->gte($shiftEnd) ? $computedAt : null;
    }

    private function referenceInstant(Carbon $workDate, Carbon $referenceAt): Carbon
    {
        if ($workDate->isSameDay($referenceAt)) {
            return $referenceAt->copy();
        }

        return $workDate->copy()->endOfDay();
    }

    private function sourceVersion(): int
    {
        return max(1, (int) config('workforce_calendar.attendance_calculator_version', 1));
    }
}
