<?php

namespace App\Services\Operations;

use App\Data\Operations\PerformancePeriodRange;
use App\Data\Operations\TeamMemberPerformanceMetrics;
use App\Enums\IncidentStatus;
use App\Enums\PerformancePeriod;
use App\Enums\ServiceCaseSlaStatus;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\ServiceCaseCloseException;
use App\Models\SupportAppointment;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkSession;
use App\Services\Dashboard\DashboardSnapshotStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TeamPerformanceMetricsService
{
    /** @var array<string, list<TeamMemberPerformanceMetrics>> */
    private array $teamMetricsCache = [];

    /** @var array<int, array{cases_handled: int, communications: int}>|null */
    private ?array $preloadedSessionTotals = null;

    /** @var array<int, int>|null */
    private ?array $overdueCasesByUser = null;

    /**
     * Request-scoped operationally-active incidents for quality/overdue scans.
     * Eager-loaded once so teamMetrics() does not N+1 order/waiting per member.
     *
     * @var Collection<int, Incident>|null
     */
    private ?Collection $activeIncidentsForQuality = null;

    public function __construct(
        private readonly PerformancePeriodService $periodService,
        private readonly WorkCalendarService $workCalendarService,
        private readonly OperationsRoleService $roleService,
        private readonly PresenceEngineService $presenceEngineService,
        private readonly AttendanceRegisterService $attendanceRegisterService,
    ) {}

    public function metricsFor(
        User $user,
        PerformancePeriod|string|null $period = null,
        ?Carbon $customStart = null,
        ?Carbon $customEnd = null,
        ?Carbon $at = null,
    ): TeamMemberPerformanceMetrics {
        $range = $this->periodService->resolve($period, $customStart, $customEnd, $at);
        $user->loadMissing(['workSchedule', 'roles']);
        $at ??= now();

        $sessionTotals = $this->sessionTotalsForUser((int) $user->id, $range);
        $schedule = $this->workCalendarService->scheduleFor($user, $at);
        $attendanceDays = $this->attendanceDaysFor($user, $range, $at);
        $dayBreakdown = $this->dayBreakdown($attendanceDays);

        return new TeamMemberPerformanceMetrics(
            userId: $user->id,
            name: $user->name,
            roleLabel: $this->roleService->displayLabel($user->roles->first()?->name),
            range: $range,
            attendance: $this->buildAttendanceMetrics($dayBreakdown),
            login: $this->buildLoginMetrics($attendanceDays),
            presence: $this->buildPresenceMetrics($attendanceDays, $dayBreakdown, $schedule),
            customerWork: $this->buildCustomerWorkMetrics($user, $sessionTotals, $range),
            quality: $this->buildQualityMetrics($user, $range),
        );
    }

    /**
     * @return list<TeamMemberPerformanceMetrics>
     */
    public function teamMetrics(
        PerformancePeriod|string|null $period = null,
        ?Carbon $customStart = null,
        ?Carbon $customEnd = null,
        ?Carbon $at = null,
    ): array {
        $cacheKey = implode('|', [
            $period instanceof PerformancePeriod ? $period->value : (string) $period,
            $customStart?->toDateString() ?? '',
            $customEnd?->toDateString() ?? '',
            $at?->toIso8601String() ?? '',
        ]);

        if (array_key_exists($cacheKey, $this->teamMetricsCache)) {
            return $this->teamMetricsCache[$cacheKey];
        }

        $range = $this->periodService->resolve($period, $customStart, $customEnd, $at);
        $users = User::query()
            ->with(['roles', 'workSchedule'])
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $this->roleService->attendanceTrackedRoleSlugs()))
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $this->roleService->isAttendanceTracked($user))
            ->values();

        $this->preloadedSessionTotals = $this->sessionTotalsByUser(
            $users->map(fn (User $user): int => (int) $user->id)->all(),
            $range,
        );
        $this->overdueCasesByUser = $this->overdueCountsByAssignee();

        try {
            $metrics = $users
                ->map(fn (User $user): TeamMemberPerformanceMetrics => $this->metricsFor(
                    $user,
                    $period,
                    $customStart,
                    $customEnd,
                    $at,
                ))
                ->all();
        } finally {
            $this->preloadedSessionTotals = null;
            $this->overdueCasesByUser = null;
            $this->activeIncidentsForQuality = null;
        }

        return $this->teamMetricsCache[$cacheKey] = $metrics;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, array{cases_handled: int, communications: int}>
     */
    private function sessionTotalsByUser(array $userIds, PerformancePeriodRange $range): array
    {
        if ($userIds === []) {
            return [];
        }

        $totals = [];

        foreach (WorkSession::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', $range->start->toDateString())
            ->whereDate('work_date', '<=', $range->end->toDateString())
            ->groupBy('user_id')
            ->selectRaw('user_id, COALESCE(SUM(cases_handled_count), 0) as cases_handled_count, COALESCE(SUM(communication_events_count), 0) as communication_events_count')
            ->get() as $row) {
            $totals[(int) $row->user_id] = [
                'cases_handled' => (int) $row->cases_handled_count,
                'communications' => (int) $row->communication_events_count,
            ];
        }

        return $totals;
    }

    /**
     * @return array{cases_handled: int, communications: int}
     */
    private function sessionTotalsForUser(int $userId, PerformancePeriodRange $range): array
    {
        if ($this->preloadedSessionTotals !== null) {
            return $this->preloadedSessionTotals[$userId] ?? [
                'cases_handled' => 0,
                'communications' => 0,
            ];
        }

        $totals = $this->sessionTotalsByUser([$userId], $range);

        return $totals[$userId] ?? [
            'cases_handled' => 0,
            'communications' => 0,
        ];
    }

    /**
     * @return Collection<int, WorkforceAttendanceDay>
     */
    private function attendanceDaysFor(
        User $user,
        PerformancePeriodRange $range,
        ?Carbon $at,
    ): Collection {
        return $this->attendanceRegisterService->resolveDaysForRange(
            user: $user,
            startDate: $range->start,
            endDate: $range->end,
            referenceAt: $at ?? $range->end,
        );
    }

    /**
     * @return list<array{
     *     date: Carbon,
     *     is_working_day: bool,
     *     is_holiday: bool,
     *     is_leave: bool,
     *     is_present: bool
     * }>
     */
    private function dayBreakdown(Collection $attendanceDays): array
    {
        return $attendanceDays
            ->sortBy(fn (WorkforceAttendanceDay $day): string => $day->work_date->toDateString())
            ->map(fn (WorkforceAttendanceDay $day): array => [
                'date' => $day->work_date->copy()->startOfDay(),
                'is_working_day' => $day->is_working_day,
                'is_holiday' => $day->is_company_holiday,
                'is_leave' => $day->is_on_leave && $day->is_working_day,
                'is_present' => $day->is_working_day
                    && ! $day->is_on_leave
                    && $day->session_count > 0,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{date: Carbon, is_working_day: bool, is_holiday: bool, is_leave: bool, is_present: bool}>  $dayBreakdown
     * @return array<string, int|string>
     */
    private function buildAttendanceMetrics(array $dayBreakdown): array
    {
        $workingDays = collect($dayBreakdown)->where('is_working_day', true)->count();
        $presentDays = collect($dayBreakdown)->where('is_present', true)->count();
        $leaveDays = collect($dayBreakdown)->where('is_leave', true)->count();

        return [
            'working_days' => $workingDays,
            'present_days' => $presentDays,
            'leave_days' => $leaveDays,
            'attendance_label' => $workingDays > 0
                ? "{$presentDays}/{$workingDays} days"
                : '—',
        ];
    }

    /**
     * @param  Collection<int, WorkforceAttendanceDay>  $attendanceDays
     * @return array<string, int|float|string|null>
     */
    private function buildLoginMetrics(Collection $attendanceDays): array
    {
        $evaluated = $attendanceDays->filter(
            fn (WorkforceAttendanceDay $day): bool => $day->on_time_login !== null,
        );
        $onTimeCount = $evaluated->where('on_time_login', true)->count();
        $lateDays = $evaluated->where('on_time_login', false)->count();
        $evaluatedCount = $evaluated->count();

        $loginMinutes = $evaluated
            ->map(fn (WorkforceAttendanceDay $day): int => $day->first_login_at !== null
                ? ((int) $day->first_login_at->format('H')) * 60 + (int) $day->first_login_at->format('i')
                : -1)
            ->filter(fn (int $minutes): bool => $minutes >= 0);

        $averageLoginTime = null;
        if ($loginMinutes->isNotEmpty()) {
            $averageMinutes = (int) round($loginMinutes->avg());
            $averageLoginTime = sprintf('%02d:%02d', intdiv($averageMinutes, 60), $averageMinutes % 60);
        }

        return [
            'on_time_percentage' => $evaluatedCount > 0
                ? round(($onTimeCount / $evaluatedCount) * 100, 1)
                : null,
            'on_time_label' => $evaluatedCount > 0
                ? round(($onTimeCount / $evaluatedCount) * 100).'%'
                : '—',
            'average_login_time' => $averageLoginTime,
            'late_days' => $lateDays,
            'evaluated_days' => $evaluatedCount,
        ];
    }

    /**
     * @param  Collection<int, WorkforceAttendanceDay>  $attendanceDays
     * @param  list<array{date: Carbon, is_working_day: bool, is_holiday: bool, is_leave: bool, is_present: bool}>  $dayBreakdown
     * @return array<string, int|string>
     */
    private function buildPresenceMetrics(
        Collection $attendanceDays,
        array $dayBreakdown,
        ?TeamMemberWorkSchedule $schedule,
    ): array {
        $expectedWorkingSeconds = (int) $attendanceDays->sum(
            fn (WorkforceAttendanceDay $day): int => ((int) $day->expected_working_minutes) * 60,
        );

        if ($expectedWorkingSeconds === 0 && $schedule !== null) {
            $expectedMinutesPerDay = $this->workCalendarService->expectedWorkingMinutes($schedule);
            $expectedWorkingDays = collect($dayBreakdown)
                ->where('is_working_day', true)
                ->where('is_leave', false)
                ->count();
            $expectedWorkingSeconds = $expectedMinutesPerDay * $expectedWorkingDays * 60;
        }

        $activeSeconds = (int) $attendanceDays->sum('active_duration_seconds');
        $breakSeconds = (int) $attendanceDays->sum('break_duration_seconds');
        $lunchSeconds = (int) $attendanceDays->sum('lunch_duration_seconds');
        $extraIdleSeconds = (int) $attendanceDays->sum('extra_idle_duration_seconds');
        $overtimeSeconds = (int) $attendanceDays->sum('overtime_seconds');
        $presentDays = collect($dayBreakdown)->where('is_present', true)->count();

        return [
            'expected_working_seconds' => $expectedWorkingSeconds,
            'expected_working_label' => $this->presenceEngineService->formatDuration($expectedWorkingSeconds),
            'active_desk_seconds' => $activeSeconds,
            'active_desk_label' => $this->presenceEngineService->formatDuration($activeSeconds),
            'active_desk_average_label' => $presentDays > 0
                ? $this->presenceEngineService->formatDuration((int) round($activeSeconds / $presentDays))
                : '—',
            'break_seconds' => $breakSeconds,
            'break_label' => $this->presenceEngineService->formatDuration($breakSeconds),
            'lunch_seconds' => $lunchSeconds,
            'lunch_label' => $this->presenceEngineService->formatDuration($lunchSeconds),
            'extra_idle_seconds' => $extraIdleSeconds,
            'extra_idle_label' => $this->presenceEngineService->formatDuration($extraIdleSeconds),
            'overtime_seconds' => $overtimeSeconds,
            'overtime_label' => $this->presenceEngineService->formatDuration($overtimeSeconds),
        ];
    }

    /**
     * @param  array{cases_handled: int, communications: int}  $sessionTotals
     * @return array<string, int|string|null>
     */
    private function buildCustomerWorkMetrics(
        User $user,
        array $sessionTotals,
        PerformancePeriodRange $range,
    ): array {
        $casesHandled = $sessionTotals['cases_handled'];
        $communications = $sessionTotals['communications'];
        $casesCompleted = $this->completedCasesQuery($user, $range)->count();
        $appointmentsHandled = SupportAppointment::query()
            ->whereHas('incident', fn ($query) => $query->where('assigned_to_user_id', $user->id))
            ->whereBetween('created_at', [$range->start, $range->end])
            ->count();

        $resolutionMinutes = $this->averageResolutionMinutes($user, $range);

        return [
            'cases_handled' => $casesHandled,
            'cases_completed' => $casesCompleted,
            'customer_communications' => $communications,
            'support_appointments_handled' => $appointmentsHandled,
            'average_resolution_minutes' => $resolutionMinutes,
            'average_resolution_label' => $resolutionMinutes !== null
                ? $this->formatMinutesLabel((int) round($resolutionMinutes))
                : '—',
        ];
    }

    /**
     * @return array<string, int|float|string|null>
     */
    private function buildQualityMetrics(User $user, PerformancePeriodRange $range): array
    {
        // slaStatus()/hasSlaPaused()/isPendingAdmin() touch order + activeWaitingState.
        // Eager-load once per collection — avoids per-incident N+1 on ops/live IRA path.
        $completedCases = $this->completedCasesQuery($user, $range)
            ->select([
                'id',
                'order_record_id',
                'status',
                'assigned_to_user_id',
                'high_priority',
                'created_at',
                'updated_at',
                'updated_by',
            ])
            ->with([
                'order' => fn ($query) => $query->select(['id', 'transaction_id']),
                'activeWaitingState' => fn ($query) => $query->select([
                    'id',
                    'incident_id',
                    'sla_paused',
                    'cleared_at',
                    'started_at',
                    'next_action_at',
                ]),
                'assignee' => fn ($query) => $query->select(['id', 'name']),
                'assignee.workSchedule',
            ])
            ->get();
        $slaEvaluated = 0;
        $slaSuccessful = 0;

        foreach ($completedCases as $incident) {
            if ($incident->created_at === null || $incident->updated_at === null) {
                continue;
            }

            $slaStatus = $incident->slaStatus($incident->updated_at);

            if ($slaStatus === ServiceCaseSlaStatus::Paused) {
                continue;
            }

            $slaEvaluated++;
            if ($slaStatus === ServiceCaseSlaStatus::WithinSla) {
                $slaSuccessful++;
            }
        }

        $overdueCases = $this->overdueCasesByUser !== null
            ? (int) ($this->overdueCasesByUser[(int) $user->id] ?? 0)
            : $this->activeIncidentsForQuality()
                ->filter(fn (Incident $incident): bool => (int) $incident->assigned_to_user_id === (int) $user->id
                    && $incident->slaStatus() === ServiceCaseSlaStatus::Overdue)
                ->count();

        $reopenedCases = AuditLog::query()
            ->where('user_id', $user->id)
            ->where('event', 'service_case.status_changed')
            ->where('auditable_type', Incident::class)
            ->whereBetween('created_at', [$range->start, $range->end])
            ->where('old_values->status', IncidentStatus::Closed->value)
            ->where('new_values->status', IncidentStatus::Open->value)
            ->count();

        $escalationCount = Incident::query()
            ->where('assigned_to_user_id', $user->id)
            ->where('high_priority', true)
            ->whereBetween('created_at', [$range->start, $range->end])
            ->count()
            + ServiceCaseCloseException::query()
                ->where('created_by', $user->id)
                ->whereBetween('created_at', [$range->start, $range->end])
                ->count();

        return [
            'sla_success_percentage' => $slaEvaluated > 0
                ? round(($slaSuccessful / $slaEvaluated) * 100, 1)
                : null,
            'sla_label' => $slaEvaluated > 0
                ? round(($slaSuccessful / $slaEvaluated) * 100).'%'
                : '—',
            'overdue_cases' => $overdueCases,
            'reopened_cases' => $reopenedCases,
            'escalation_count' => $escalationCount,
            'sla_evaluated_cases' => $slaEvaluated,
        ];
    }

    public function averageResolutionMinutes(User $user, PerformancePeriodRange $range): ?float
    {
        $durations = $this->completedCasesQuery($user, $range)
            ->get(['created_at', 'updated_at'])
            ->map(function (Incident $incident): ?int {
                if ($incident->created_at === null || $incident->updated_at === null) {
                    return null;
                }

                return max(0, (int) $incident->created_at->diffInMinutes($incident->updated_at));
            })
            ->filter(fn (?int $minutes): bool => $minutes !== null);

        if ($durations->isEmpty()) {
            return null;
        }

        return round((float) $durations->avg(), 1);
    }

    /**
     * @return Builder<Incident>
     */
    private function completedCasesQuery(User $user, PerformancePeriodRange $range)
    {
        return Incident::query()
            ->where('updated_by', $user->id)
            ->whereIn('status', [IncidentStatus::Closed, IncidentStatus::Resolved])
            ->whereBetween('updated_at', [$range->start, $range->end]);
    }

    /**
     * @return array<int, int>
     */
    private function overdueCountsByAssignee(): array
    {
        $counts = [];

        foreach ($this->loadLeanActiveIncidentsForQuality() as $incident) {
            $assigneeId = (int) $incident->assigned_to_user_id;

            if ($assigneeId === 0 || $incident->slaStatus() !== ServiceCaseSlaStatus::Overdue) {
                continue;
            }

            $counts[$assigneeId] = ($counts[$assigneeId] ?? 0) + 1;
        }

        $this->activeIncidentsForQuality = null;

        return $counts;
    }

    private function activeIncidentsForQuality(): Collection
    {
        return $this->activeIncidentsForQuality ??= $this->loadLeanActiveIncidentsForQuality();
    }

    /**
     * @return Collection<int, Incident>
     */
    private function loadLeanActiveIncidentsForQuality(): Collection
    {
        app(DashboardSnapshotStore::class)->releaseLoadedModels();
        gc_collect_cycles();

        return Incident::query()
            ->select([
                'id',
                'order_record_id',
                'status',
                'assigned_to_user_id',
                'high_priority',
                'created_at',
                'updated_at',
            ])
            ->with([
                'order' => fn ($query) => $query->select(['id', 'transaction_id']),
                'activeWaitingState' => fn ($query) => $query->select([
                    'id',
                    'incident_id',
                    'sla_paused',
                    'cleared_at',
                    'started_at',
                    'next_action_at',
                ]),
                'assignee' => fn ($query) => $query->select(['id', 'name']),
                'assignee.workSchedule',
            ])
            ->whereIn('status', IncidentStatus::operationallyActive())
            ->get();
    }

    private function formatMinutesLabel(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }

        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        if ($remaining === 0) {
            return $hours.'h';
        }

        return sprintf('%dh %dm', $hours, $remaining);
    }
}
