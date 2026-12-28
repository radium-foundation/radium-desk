<?php

namespace App\Services\Operations;

use App\Data\Operations\HumanEffortOutcomeMetrics;
use App\Data\Operations\IraMorningBriefing;
use App\Data\Operations\IraOwnerReportData;
use App\Data\Operations\TeamMemberPerformanceMetrics;
use App\Enums\IncidentStatus;
use App\Enums\LeaveRequestStatus;
use App\Enums\OperationQueue;
use App\Enums\OperationsKpiProfile;
use App\Enums\PerformancePeriod;
use App\Enums\RefundStatus;
use App\Enums\ServiceCaseSlaStatus;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\LeaveRequest;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkSession;
use App\ReadModels\Cases\CaseQueueReadModel;
use App\Services\Dashboard\DashboardSnapshot;
use App\Services\Dashboard\DashboardSnapshotStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class IraOwnerIntelligenceService
{
    public function __construct(
        private readonly IraOperationsBrainService $brainService,
        private readonly IraMemoryService $memoryService,
        private readonly TeamAvailabilityOverviewService $availabilityOverviewService,
        private readonly TeamPerformanceMetricsService $performanceMetricsService,
        private readonly WorkCalendarService $workCalendarService,
        private readonly OperationsRoleService $roleService,
        private readonly ProductionEveningHealthService $eveningHealthService,
        private readonly AttendanceRegisterService $attendanceRegisterService,
        private readonly CaseQueueReadModel $caseQueueReadModel,
        private readonly RoleAwareKpiMetricsService $roleAwareKpiMetricsService,
        private readonly AwOrderDailyCountService $awOrderDailyCountService,
        private readonly EveningBriefOrderPrefixBreakdownService $eveningOrderPrefixBreakdownService,
        private readonly PresenceEngineService $presenceEngineService,
    ) {}

    public function buildMorningReport(?Carbon $at = null): IraOwnerReportData
    {
        $at ??= now();
        $briefing = $this->brainService->briefing($at, useCache: false);
        $snapshot = $briefing->snapshot;

        return new IraOwnerReportData(
            date: $snapshot->date,
            period: 'morning',
            team: $this->buildMorningTeamSection($at),
            operations: $this->buildMorningOperationsSection($briefing, $at),
            previousDay: $this->buildPreviousDaySection($briefing, $at),
            attendance: $this->emptyAttendanceSection(),
            people: $this->emptyPeopleSection(),
            snapshot: $snapshot,
        );
    }

    public function buildEveningReport(?Carbon $at = null): IraOwnerReportData
    {
        $at ??= now();
        $this->memoryService->ensureTodaySnapshot($at);
        $snapshot = $this->memoryService->collectSnapshotData($at);

        return new IraOwnerReportData(
            date: $snapshot->date,
            period: 'evening',
            team: $this->buildEveningTeamSection($at),
            operations: $this->buildEveningOperationsSection($at),
            previousDay: $this->emptyPreviousDaySection(),
            attendance: $this->buildAttendanceSection($at),
            people: $this->buildPeopleSection($at),
            snapshot: $snapshot,
            systemHealth: $this->eveningHealthService->build($at),
        );
    }

    /**
     * @return array{
     *     present: list<string>,
     *     absent: list<string>,
     *     on_leave: list<string>,
     *     late_arrivals: list<string>,
     *     pending_leave_approvals: int,
     *     pending_leave_requesters: list<string>,
     * }
     */
    private function buildMorningTeamSection(Carbon $at): array
    {
        $overview = $this->availabilityOverviewService->overview();
        $onLeaveNames = $this->onLeaveMemberNames($at);
        $lateArrivals = $this->lateArrivalNames($at);
        $pendingLeave = LeaveRequest::query()
            ->with('user')
            ->where('status', LeaveRequestStatus::Pending)
            ->orderBy('start_date')
            ->get();

        $present = $this->mergeUniqueMemberNames(
            array_map(
                fn (array $member): string => (string) $member['name'],
                $overview['on_duty'],
            ),
            $this->workSessionPresentNames($at),
            exclude: $onLeaveNames,
        );

        $loggedInToday = $this->loggedInTodayNames($at);
        $neverAbsent = array_fill_keys([...$present, ...$lateArrivals, ...$loggedInToday], true);

        $absent = array_values(array_filter(
            array_map(
                fn (array $member): string => (string) $member['name'],
                $overview['unavailable'],
            ),
            fn (string $name): bool => ! in_array($name, $onLeaveNames, true)
                && ! isset($neverAbsent[$name]),
        ));

        return [
            'present' => $present,
            'absent' => $absent,
            'on_leave' => $onLeaveNames,
            'late_arrivals' => $lateArrivals,
            'pending_leave_approvals' => $pendingLeave->count(),
            'pending_leave_requesters' => $pendingLeave
                ->map(fn (LeaveRequest $request): string => $request->user?->name ?? 'Unknown')
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{
     *     present: list<string>,
     *     absent: list<string>,
     *     on_leave: list<string>,
     *     late_arrivals: list<string>,
     *     pending_leave_approvals: int,
     *     pending_leave_requesters: list<string>,
     * }
     */
    private function buildEveningTeamSection(Carbon $at): array
    {
        $team = $this->buildMorningTeamSection($at);
        // Morning "Present" is who is online now. At 20:00 that list is empty
        // even when the day had on-time and late logins. Evening lists everyone
        // who actually logged in today.
        $team['present'] = $this->mergeUniqueMemberNames(
            $this->loggedInTodayNames($at),
            $this->workSessionPresentNames($at),
            exclude: $team['on_leave'],
        );

        return $team;
    }

    /**
     * @return array{
     *     open_cases: int,
     *     sla_overdue: int,
     *     sla_warning: int,
     *     overdue_cases: int,
     *     escalations_pending: int,
     *     unassigned_important: int,
     *     waiting_customers: int,
     *     cases_created: int,
     *     cases_closed: int,
     *     escalated_today: int,
     *     refunds_pending_approval: int,
     *     refunds_pending_execution: int,
     *     refunds_submitted_today: int,
     * }
     */
    private function buildMorningOperationsSection(IraMorningBriefing $briefing, Carbon $at): array
    {
        $operations = $briefing->snapshot->operations;
        $dashboard = DashboardSnapshot::load();
        $openSla = $this->openCaseSla($dashboard, $at);
        $refunds = $this->buildRefundSummarySection($at);
        $unassignedImportant = $this->unassignedImportantCount($dashboard);
        unset($dashboard);
        $this->releaseDashboardModels();

        return [
            'open_cases' => $openSla['open_cases'],
            'sla_overdue' => $openSla['sla_overdue'],
            'sla_warning' => $openSla['sla_warning'],
            'overdue_cases' => $openSla['overdue_cases'],
            'escalations_pending' => $this->pendingEscalationCount(),
            // Same queue membership as DashboardSnapshot::incidentsForQueue (H4-6C).
            'unassigned_important' => $unassignedImportant,
            'waiting_customers' => (int) ($operations['waiting'] ?? 0),
            'cases_created' => 0,
            'cases_closed' => 0,
            'escalated_today' => 0,
            'refunds_pending_approval' => $refunds['pending_approval'],
            'refunds_pending_execution' => $refunds['pending_execution'],
            'refunds_submitted_today' => $refunds['submitted_today'],
            ...$this->awOrderCountsForBriefWindow($at, isEveningBrief: false),
            'load_flag' => $this->topOverloadLoadFlag($briefing),
        ];
    }

    /**
     * @return array{
     *     open_cases: int,
     *     sla_overdue: int,
     *     sla_warning: int,
     *     overdue_cases: int,
     *     escalations_pending: int,
     *     unassigned_important: int,
     *     waiting_customers: int,
     *     cases_created: int,
     *     cases_closed: int,
     *     escalated_today: int,
     *     refunds_pending_approval: int,
     *     refunds_pending_execution: int,
     *     refunds_submitted_today: int,
     * }
     */
    private function buildEveningOperationsSection(Carbon $at): array
    {
        $dashboard = DashboardSnapshot::load();
        $openSla = $this->openCaseSla($dashboard, $at);
        $rangeStart = $at->copy()->startOfDay();
        $rangeEnd = $at->copy()->endOfDay();
        $refunds = $this->buildRefundSummarySection($at);
        $unassignedImportant = $this->unassignedImportantCount($dashboard);
        $waitingCustomers = $this->caseQueueReadModel->queueCount(OperationQueue::WaitingCustomer);
        unset($dashboard);
        $this->releaseDashboardModels();

        return [
            'open_cases' => $openSla['open_cases'],
            'sla_overdue' => $openSla['sla_overdue'],
            'sla_warning' => $openSla['sla_warning'],
            'overdue_cases' => $openSla['overdue_cases'],
            'escalations_pending' => $this->pendingEscalationCount(),
            // Same queue membership as DashboardSnapshot::incidentsForQueue (H4-6C).
            'unassigned_important' => $unassignedImportant,
            'waiting_customers' => $waitingCustomers,
            'cases_created' => Incident::query()
                ->whereBetween('created_at', [$rangeStart, $rangeEnd])
                ->count(),
            'cases_closed' => Incident::query()
                ->whereIn('status', [IncidentStatus::Closed, IncidentStatus::Resolved])
                ->whereBetween('updated_at', [$rangeStart, $rangeEnd])
                ->count(),
            'escalated_today' => AuditLog::query()
                ->where('event', 'service_case.escalated')
                ->where('auditable_type', Incident::class)
                ->whereBetween('created_at', [$rangeStart, $rangeEnd])
                ->count(),
            'refunds_pending_approval' => $refunds['pending_approval'],
            'refunds_pending_execution' => $refunds['pending_execution'],
            'refunds_submitted_today' => $refunds['submitted_today'],
            ...$this->awOrderCountsForBriefWindow($at, isEveningBrief: true),
            'order_prefix_breakdown' => $this->eveningOrderPrefixBreakdownService->breakdownForReportDate(
                $at->copy()->timezone($this->awOrderDailyCountService->reportingTimezone())->startOfDay(),
            ),
        ];
    }

    /**
     * @return array{awo_count: int, awoc_count: int, awo_date_label: string}
     */
    private function awOrderCountsForBriefWindow(Carbon $at, bool $isEveningBrief = false): array
    {
        $tz = $this->awOrderDailyCountService->reportingTimezone();
        $start = $this->awOrderDailyCountService->previousEveningBriefAnchorAt($at, $isEveningBrief);
        $end = $at->copy()->timezone($tz);

        return [
            'awo_count' => $this->awOrderDailyCountService->countForWindow($start, $end),
            'awoc_count' => $this->awOrderDailyCountService->countAwReferenceChangedForWindow($start, $end),
            'awo_date_label' => $start->format('j M'),
        ];
    }

    private function topOverloadLoadFlag(IraMorningBriefing $briefing): ?string
    {
        $bestName = null;
        $bestOpen = 0;

        foreach ($briefing->risks as $risk) {
            if (! str_starts_with($risk->key, 'team.overload.')) {
                continue;
            }

            $open = (int) ($risk->context['open_cases'] ?? $risk->context['total'] ?? 0);

            if ($open <= $bestOpen) {
                continue;
            }

            $name = trim((string) ($risk->context['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $bestOpen = $open;
            $bestName = explode(' ', $name)[0] ?? $name;
        }

        if ($bestName === null || $bestOpen <= 0) {
            return null;
        }

        return "{$bestName} ({$bestOpen} open)";
    }

    /**
     * @return array{unresolved_carry_forward: int, critical_events: list<string>}
     */
    private function buildPreviousDaySection(IraMorningBriefing $briefing, Carbon $at): array
    {
        $yesterday = $this->memoryService->yesterdaySnapshot($at);
        $carryForward = 0;

        if ($yesterday !== null) {
            $yesterdayOpen = (int) ($yesterday->operations['open_cases'] ?? 0);
            $todayOpen = (int) ($briefing->snapshot->operations['open_cases'] ?? 0);
            $carryForward = max(0, min($yesterdayOpen, $todayOpen));
        }

        return [
            'unresolved_carry_forward' => $carryForward,
            'critical_events' => [],
        ];
    }

    /**
     * @return array{
     *     on_time_logins: int,
     *     late_logins: int,
     *     manual_logouts: int,
     *     timeout_events: int,
     *     extra_working_members: list<array{name: string, overtime_label: string}>,
     *     away_timeout_members: list<array{name: string, timeout_count: int}>,
     * }
     */
    private function buildAttendanceSection(Carbon $at): array
    {
        $attendanceDays = $this->attendanceRegisterService->resolveTrackedDaysOnDate(
            workDate: $at,
            referenceAt: $at,
        );

        $evaluated = $attendanceDays->filter(
            fn (WorkforceAttendanceDay $day): bool => $day->on_time_login !== null,
        );

        $extraWorking = [];
        $awayTimeouts = [];

        foreach ($this->performanceMetricsService->teamMetrics(PerformancePeriod::Today, null, null, $at) as $metrics) {
            $activeDeskSeconds = (int) ($metrics->presence['active_desk_seconds'] ?? 0);
            $expectedWorkingSeconds = (int) ($metrics->presence['expected_working_seconds'] ?? 0);

            if ($expectedWorkingSeconds > 0 && $activeDeskSeconds > $expectedWorkingSeconds) {
                $extraSeconds = $activeDeskSeconds - $expectedWorkingSeconds;
                $extraWorking[] = [
                    'name' => $metrics->name,
                    'overtime_label' => $this->presenceEngineService->formatDuration($extraSeconds),
                    'extra_seconds' => $extraSeconds,
                ];
            }

            $timeoutCount = $this->timeoutCountForUser($metrics->userId, $at, $attendanceDays);

            if ($timeoutCount > 0) {
                $awayTimeouts[] = [
                    'name' => $metrics->name,
                    'timeout_count' => $timeoutCount,
                ];
            }
        }

        usort(
            $extraWorking,
            static fn (array $left, array $right): int => ($right['extra_seconds'] ?? 0) <=> ($left['extra_seconds'] ?? 0),
        );
        $extraWorking = array_map(
            static fn (array $member): array => [
                'name' => $member['name'],
                'overtime_label' => $member['overtime_label'],
            ],
            $extraWorking,
        );

        return [
            'on_time_logins' => $evaluated->where('on_time_login', true)->count(),
            'late_logins' => $evaluated->where('on_time_login', false)->count(),
            'manual_logouts' => (int) $attendanceDays->sum('manual_logout_count'),
            'timeout_events' => (int) $attendanceDays->sum('away_timeout_count'),
            'extra_working_members' => array_slice($extraWorking, 0, 5),
            'away_timeout_members' => array_slice($awayTimeouts, 0, 5),
        ];
    }

    /**
     * @return array{
     *     highlights: list<array{name: string, metric: string, value: int|string}>,
     *     bottlenecks: list<array{name: string, metric: string, value: int|string}>,
     * }
     */
    private function buildPeopleSection(Carbon $at): array
    {
        $highlights = [];
        $bottlenecks = [];
        $metricsList = $this->performanceMetricsService->teamMetrics(PerformancePeriod::Today, null, null, $at);
        $userIds = array_map(
            fn (TeamMemberPerformanceMetrics $metrics): int => $metrics->userId,
            $metricsList,
        );
        $users = User::query()
            ->with('roles')
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');
        $kpiByUser = $this->roleAwareKpiMetricsService->metricsForUsers($userIds);

        foreach ($metricsList as $metrics) {
            $user = $users->get($metrics->userId);

            if (! $user instanceof User) {
                continue;
            }

            $kpiMetrics = $kpiByUser[$metrics->userId] ?? new HumanEffortOutcomeMetrics(
                profile: $this->roleAwareKpiMetricsService->profileFor($user),
                outcome: 0,
                effort: 0,
            );
            $this->appendPeopleSignals($metrics, $highlights, $bottlenecks, $user, $kpiMetrics);
        }

        usort($highlights, fn (array $left, array $right): int => (int) $right['value'] <=> (int) $left['value']);
        usort($bottlenecks, fn (array $left, array $right): int => (int) $right['value'] <=> (int) $left['value']);

        return [
            'highlights' => array_slice($highlights, 0, 3),
            'bottlenecks' => array_slice($bottlenecks, 0, 3),
        ];
    }

    /**
     * @param  list<array{name: string, metric: string, value: int|string}>  $highlights
     * @param  list<array{name: string, metric: string, value: int|string}>  $bottlenecks
     */
    private function appendPeopleSignals(
        TeamMemberPerformanceMetrics $metrics,
        array &$highlights,
        array &$bottlenecks,
        User $user,
        HumanEffortOutcomeMetrics $kpiMetrics,
    ): void {
        $openOverdue = (int) ($metrics->quality['overdue_cases'] ?? 0);
        $openWork = (int) ($metrics->customerWork['cases_handled'] ?? 0);

        if ($kpiMetrics->profile === OperationsKpiProfile::Activation) {
            if ($kpiMetrics->outcome >= 5) {
                $highlights[] = [
                    'name' => $metrics->name,
                    'metric' => 'orders activated',
                    'value' => $kpiMetrics->outcome,
                ];
            } elseif ($kpiMetrics->effort >= 3) {
                $highlights[] = [
                    'name' => $metrics->name,
                    'metric' => 'activation sessions',
                    'value' => $kpiMetrics->effort,
                ];
            }

            $failed = (int) ($kpiMetrics->breakdown['failed_activations'] ?? 0);

            if ($failed >= 2) {
                $bottlenecks[] = [
                    'name' => $metrics->name,
                    'metric' => 'failed activations',
                    'value' => $failed,
                ];
            }

            return;
        }

        if ($kpiMetrics->outcome >= 3) {
            $highlights[] = [
                'name' => $metrics->name,
                'metric' => 'cases worked',
                'value' => $kpiMetrics->outcome,
            ];
        } elseif ($kpiMetrics->effort >= 10) {
            $highlights[] = [
                'name' => $metrics->name,
                'metric' => 'customer touches',
                'value' => $kpiMetrics->effort,
            ];
        }

        if ($openOverdue >= 2) {
            $bottlenecks[] = [
                'name' => $metrics->name,
                'metric' => 'overdue cases',
                'value' => $openOverdue,
            ];
        } elseif ($openWork >= 8) {
            $bottlenecks[] = [
                'name' => $metrics->name,
                'metric' => 'open workload',
                'value' => $openWork,
            ];
        }
    }

    /**
     * @return list<string>
     */
    private function onLeaveMemberNames(Carbon $at): array
    {
        return $this->attendanceTrackedUsers()
            ->filter(fn (User $user): bool => $this->workCalendarService->hasApprovedLeave($user, $at))
            ->map(fn (User $user): string => $user->name)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    /**
     * Distinct staff with an attendance login today. Not "online right now".
     *
     * @return list<string>
     */
    private function loggedInTodayNames(Carbon $at): array
    {
        $names = [];

        foreach ($this->attendanceRegisterService->resolveTrackedDaysOnDate(workDate: $at, referenceAt: $at) as $day) {
            $loggedIn = $day->first_login_at !== null || (int) $day->session_count > 0;
            if (! $loggedIn) {
                continue;
            }

            $name = trim((string) ($day->user?->name ?? ''));
            if ($name === '') {
                continue;
            }

            $names[$name] = $name;
        }

        $sorted = array_values($names);
        sort($sorted);

        return $sorted;
    }

    /**
     * SLA figures for Owner Intelligence use the same open-case universe as
     * open_cases (action required + scheduled + attention). Waiting-customer
     * and hardware backlog stay out, so overdue cannot exceed open cases.
     *
     * @return array{open_cases: int, sla_overdue: int, sla_warning: int, overdue_cases: int}
     */
    private function openCaseSla(DashboardSnapshot $dashboard, Carbon $at): array
    {
        $openCases = $dashboard->openCount();
        $overdue = 0;
        $warning = 0;

        foreach ($dashboard->openIncidents() as $incident) {
            $status = $incident->slaStatus($at);

            if ($status === ServiceCaseSlaStatus::Overdue) {
                $overdue++;
            } elseif ($status === ServiceCaseSlaStatus::Warning) {
                $warning++;
            }
        }

        if ($overdue > $openCases) {
            $overdue = $openCases;
        }

        $warningRoom = max(0, $openCases - $overdue);
        if ($warning > $warningRoom) {
            $warning = $warningRoom;
        }

        return [
            'open_cases' => $openCases,
            'sla_overdue' => $overdue,
            'sla_warning' => $warning,
            'overdue_cases' => $overdue,
        ];
    }

    private function lateArrivalNames(Carbon $at): array
    {
        return $this->attendanceRegisterService
            ->resolveTrackedDaysOnDate(workDate: $at, referenceAt: $at)
            ->filter(fn (WorkforceAttendanceDay $day): bool => $day->on_time_login === false)
            ->map(fn (WorkforceAttendanceDay $day): string => $day->user?->name ?? 'Unknown')
            ->unique()
            ->values()
            ->all();
    }

    private function pendingEscalationCount(): int
    {
        return Incident::query()
            ->whereIn('status', IncidentStatus::operationallyActive())
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('audit_logs')
                    ->whereColumn('audit_logs.auditable_id', 'incidents.id')
                    ->where('audit_logs.auditable_type', Incident::class)
                    ->where('audit_logs.event', 'service_case.escalated');
            })
            ->count();
    }

    private function releaseDashboardModels(): void
    {
        app(DashboardSnapshotStore::class)->releaseLoadedModels();
        gc_collect_cycles();
    }

    private function unassignedImportantCount(DashboardSnapshot $dashboard): int
    {
        $importantQueues = [
            OperationQueue::ActionRequired->value,
            OperationQueue::Attention->value,
        ];

        $count = 0;

        foreach ($importantQueues as $queue) {
            $count += $dashboard
                ->incidentsForQueue($queue)
                ->filter(fn (Incident $incident): bool => $incident->assigned_to_user_id === null)
                ->count();
        }

        return $count;
    }

    /**
     * @return array{
     *     pending_approval: int,
     *     pending_execution: int,
     *     submitted_today: int,
     * }
     */
    private function buildRefundSummarySection(Carbon $at): array
    {
        $rangeStart = $at->copy()->startOfDay();
        $rangeEnd = $at->copy()->endOfDay();

        return [
            'pending_approval' => RefundRequest::query()
                ->where('status', RefundStatus::Pending)
                ->count(),
            'pending_execution' => RefundRequest::query()
                ->where('status', RefundStatus::PendingExecution)
                ->count(),
            'submitted_today' => RefundRequest::query()
                ->whereBetween('created_at', [$rangeStart, $rangeEnd])
                ->count(),
        ];
    }

    private function timeoutCountForUser(
        int $userId,
        Carbon $at,
        ?Collection $attendanceDays = null,
    ): int {
        $attendanceDays ??= $this->attendanceRegisterService->resolveTrackedDaysOnDate(
            workDate: $at,
            referenceAt: $at,
        );

        $day = $attendanceDays->firstWhere('user_id', $userId);

        return (int) ($day?->away_timeout_count ?? 0);
    }

    /**
     * @return Collection<int, User>
     */
    /**
     * Staff with a qualifying work session today, excluding approved full-day leave.
     *
     * @return list<string>
     */
    private function workSessionPresentNames(Carbon $at): array
    {
        $workDate = $at->toDateString();
        $userIds = WorkSession::query()
            ->whereDate('work_date', $workDate)
            ->whereNotNull('login_at')
            ->pluck('user_id')
            ->unique();

        if ($userIds->isEmpty()) {
            return [];
        }

        $names = [];

        foreach ($this->attendanceTrackedUsers() as $user) {
            if (! $userIds->contains($user->id)) {
                continue;
            }

            if ($this->workCalendarService->hasApprovedLeave($user, $at)) {
                continue;
            }

            $names[$user->name] = $user->name;
        }

        $sorted = array_values($names);
        sort($sorted);

        return $sorted;
    }

    /**
     * @param  list<string>  $primary
     * @param  list<string>  $extra
     * @param  list<string>  $exclude
     * @return list<string>
     */
    private function mergeUniqueMemberNames(array $primary, array $extra, array $exclude = []): array
    {
        $excludeLookup = array_fill_keys($exclude, true);
        $merged = [];

        foreach ([...$primary, ...$extra] as $name) {
            $name = trim($name);
            if ($name === '' || isset($excludeLookup[$name])) {
                continue;
            }

            $merged[$name] = $name;
        }

        $sorted = array_values($merged);
        sort($sorted);

        return $sorted;
    }

    private function attendanceTrackedUsers(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $this->roleService->attendanceTrackedRoleSlugs()))
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $this->roleService->isAttendanceTracked($user));
    }

    /**
     * @return array{
     *     on_time_logins: int,
     *     late_logins: int,
     *     manual_logouts: int,
     *     timeout_events: int,
     *     extra_working_members: list<array{name: string, overtime_label: string}>,
     *     away_timeout_members: list<array{name: string, timeout_count: int}>,
     * }
     */
    private function emptyAttendanceSection(): array
    {
        return [
            'on_time_logins' => 0,
            'late_logins' => 0,
            'manual_logouts' => 0,
            'timeout_events' => 0,
            'extra_working_members' => [],
            'away_timeout_members' => [],
        ];
    }

    /**
     * @return array{unresolved_carry_forward: int, critical_events: list<string>}
     */
    private function emptyPreviousDaySection(): array
    {
        return [
            'unresolved_carry_forward' => 0,
            'critical_events' => [],
        ];
    }

    /**
     * @return array{
     *     highlights: list<array{name: string, metric: string, value: int|string}>,
     *     bottlenecks: list<array{name: string, metric: string, value: int|string}>,
     * }
     */
    private function emptyPeopleSection(): array
    {
        return [
            'highlights' => [],
            'bottlenecks' => [],
        ];
    }
}
