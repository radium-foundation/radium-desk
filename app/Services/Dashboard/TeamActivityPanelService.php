<?php

namespace App\Services\Dashboard;

use App\Data\RecentActivityItem;
use App\Data\TeamActivityAgentRow;
use App\Data\TeamActivityPanel;
use App\Data\TeamActivityPerformanceBadge;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Operations\RoleAwareKpiMetricsService;
use App\Services\Operations\TeamAvailabilityOverviewService;
use App\Services\Operations\WorkCalendarService;
use App\Services\PerformanceIntelligence\PerformanceSnapshotRepository;
use App\Support\Dashboard\RecentActivityPresenter;
use App\Support\Dashboard\TeamActivityBadgeResolver;
use App\Support\Dashboard\TeamActivityEntryPresenter;
use App\Support\Dashboard\TeamActivityKpiAuditQuery;
use App\Support\Dashboard\TeamActivityRowSorter;
use App\Support\Dashboard\TeamActivityStatusResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TeamActivityPanelService
{
    public function __construct(
        private readonly TeamAvailabilityOverviewService $overviewService,
        private readonly RecentActivityPresenter $activityPresenter,
        private readonly TeamActivityStatusResolver $statusResolver,
        private readonly TeamActivityEntryPresenter $entryPresenter,
        private readonly TeamActivityKpiAuditQuery $kpiAuditQuery,
        private readonly TeamActivityIraMemberBuilder $iraMemberBuilder,
        private readonly TeamActivityRowSorter $rowSorter,
        private readonly TeamActivityPresenceMetricsService $presenceMetricsService,
        private readonly TeamActivityCallMetricsService $callMetricsService,
        private readonly TeamActivityPendingMetricsService $pendingMetricsService,
        private readonly RoleAwareKpiMetricsService $roleAwareKpiMetricsService,
        private readonly TeamActivityBadgeResolver $badgeResolver,
        private readonly PerformanceSnapshotRepository $snapshotRepository,
        private readonly WorkCalendarService $workCalendarService,
    ) {}

    /**
     * @param  list<int>  $expandedAgentIds
     */
    public function build(array $expandedAgentIds = []): TeamActivityPanel
    {
        if (! config('dashboard-team-activity.enabled', true)) {
            return TeamActivityPanel::empty();
        }

        $this->workCalendarService->beginReadBatch();

        try {
            return $this->buildPanel($expandedAgentIds);
        } finally {
            $this->workCalendarService->endReadBatch();
        }
    }

    /**
     * @param  list<int>  $expandedAgentIds
     */
    private function buildPanel(array $expandedAgentIds): TeamActivityPanel
    {
        $overview = $this->overviewService->operationalRoster();
        $members = $this->humanRosterMembers(array_values($overview));

        if ($members === []) {
            return TeamActivityPanel::empty();
        }

        $userIds = array_map(static fn (array $member): int => (int) $member['id'], $members);
        $iraAgentId = $this->iraAgentId();
        $expandedIds = $this->normalizeExpandedIds($expandedAgentIds, $userIds, $iraAgentId);
        $allowlist = $this->eventAllowlist();

        $kpiMetricsByUser = $this->roleAwareKpiMetricsService->metricsForUsers($userIds);
        $latestByUser = $this->latestAuditsFor($userIds, $allowlist);
        $previousActivityAtByUser = $this->previousActivityAtByUser($latestByUser, $allowlist);
        $countedAuditsByUser = $expandedIds === []
            ? []
            : $this->kpiAuditQuery->todayCountedAuditsForUsers(
                array_values(array_filter(
                    $expandedIds,
                    static fn (int $id): bool => $id !== $iraAgentId,
                )),
            );

        $allAudits = collect($latestByUser)
            ->merge(collect($countedAuditsByUser)->flatten(1))
            ->filter()
            ->unique(fn (AuditLog $log): int => (int) $log->id)
            ->values();

        if (in_array($iraAgentId, $expandedIds, true)) {
            $allAudits = $allAudits
                ->merge($this->iraMemberBuilder->todayCountedAuditsForPresentation())
                ->unique(fn (AuditLog $log): int => (int) $log->id)
                ->values();
        }

        $itemsByAuditId = $this->presentItemsById($allAudits)->all();
        $this->entryPresenter->preloadAssigneeNamesForAudits($allAudits);
        $presenceMetricsByUser = $this->presenceMetricsService->forUsers($userIds);
        $callMetricsByUser = $this->callMetricsService->forUsers($userIds);
        $ivrCallsTotalToday = $this->callMetricsService->teamIvrCallsTotalToday();
        $pendingMetricsByUser = $this->pendingMetricsService->forUsers($userIds);

        $performanceBadgesByUser = $this->performanceBadgesForUsers($userIds);

        $agents = [];

        foreach ($members as $member) {
            $userId = (int) $member['id'];
            $latestAudit = $latestByUser[$userId] ?? null;
            $presenceMetrics = $presenceMetricsByUser[$userId] ?? null;
            $status = $this->statusResolver->resolve($member, $latestAudit, $presenceMetrics);
            $expanded = in_array($userId, $expandedIds, true);
            $latestEntry = $latestAudit !== null
                ? $this->entryPresenter->fromAudit($latestAudit, $itemsByAuditId)
                : null;

            $history = [];

            if ($expanded) {
                foreach ($countedAuditsByUser[$userId] ?? [] as $audit) {
                    $entry = $this->entryPresenter->fromAudit($audit, $itemsByAuditId);

                    if ($entry !== null) {
                        $history[] = $entry;
                    }
                }
            }

            $kpiMetrics = $kpiMetricsByUser[$userId] ?? null;
            $outcomeCount = $kpiMetrics?->outcome ?? 0;
            $effortCount = $kpiMetrics?->effort ?? 0;
            $callMetrics = $callMetricsByUser[$userId] ?? null;
            $pendingMetrics = $pendingMetricsByUser[$userId] ?? null;

            $agents[] = new TeamActivityAgentRow(
                id: $userId,
                name: (string) ($member['name'] ?? 'Agent'),
                status: $status,
                statusLabel: $status->label(),
                statusTone: $status->tone(),
                workingLabel: $this->statusResolver->workingLabel($member, $status),
                overtimeLabel: null,
                todayCount: $outcomeCount,
                latest: $latestEntry,
                history: $history,
                expanded: $expanded,
                latestActivityAt: $latestAudit?->created_at,
                calendarBadge: $this->statusResolver->calendarBadge($member),
                todayDurationLabel: $presenceMetrics?->todayDurationLabel,
                currentDurationLabel: $presenceMetrics?->currentDurationLabel,
                sessionsToday: ($presenceMetrics?->sessionsToday ?? 0) > 0
                    ? $presenceMetrics->sessionsToday
                    : null,
                kpiProfile: $kpiMetrics?->profile,
                outcomeLabel: $kpiMetrics?->outcomeLabel(),
                outcomeCount: $outcomeCount,
                effortLabel: $kpiMetrics?->effortLabel(),
                effortCount: $effortCount,
                kpiBreakdown: $kpiMetrics?->breakdown,
                callsAnsweredToday: $callMetrics?->answeredCount,
                callsTotalToday: $callMetrics?->totalCount,
                callsAgentDisconnectedToday: $callMetrics?->agentDisconnectedCount,
                callsTalkDurationLabel: $callMetrics?->talkDurationLabel,
                pendingCasesCount: $pendingMetrics?->pendingCount,
                overdueCasesCount: $pendingMetrics?->overdueCount,
                previousActivityAt: $previousActivityAtByUser[$userId] ?? null,
                minutesLate: $presenceMetrics?->minutesLate,
                performanceBadges: array_map(
                    static fn ($badge): array => $badge->toArray(),
                    $performanceBadgesByUser[$userId] ?? [],
                ),
            );
        }

        $iraExpanded = in_array($iraAgentId, $expandedIds, true);
        $agents = $this->rowSorter->sort(
            $agents,
            $this->iraMemberBuilder->build(expanded: $iraExpanded, itemsByAuditId: $itemsByAuditId),
        );

        return new TeamActivityPanel($agents, false, $ivrCallsTotalToday);
    }

    public function render(TeamActivityPanel $panel): string
    {
        return view('dashboard.partials.team-activity-panel', [
            'panel' => $panel,
        ])->render();
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, list<TeamActivityPerformanceBadge>>
     */
    private function performanceBadgesForUsers(array $userIds): array
    {
        if (! $this->badgeResolver->enabled() || $userIds === []) {
            return [];
        }

        $snapshots = $this->snapshotRepository->forUsersOnDate(
            $userIds,
            now()->startOfDay(),
        );

        return $this->badgeResolver->resolveForUsers($userIds, $snapshots);
    }

    /**
     * @param  list<int>  $expandedAgentIds
     * @param  list<int>  $rosterIds
     * @return list<int>
     */
    private function normalizeExpandedIds(array $expandedAgentIds, array $rosterIds, int $iraAgentId): array
    {
        $max = max(0, (int) config('dashboard-team-activity.max_expanded_agents', 20));
        $rosterLookup = array_fill_keys($rosterIds, true);

        $normalized = [];

        foreach ($expandedAgentIds as $id) {
            $id = (int) $id;

            if ($id !== $iraAgentId && ($id <= 0 || ! isset($rosterLookup[$id]))) {
                continue;
            }

            $normalized[$id] = $id;

            if (count($normalized) >= $max) {
                break;
            }
        }

        return array_values($normalized);
    }

    /**
     * @param  list<array<string, mixed>>  $members
     * @return list<array<string, mixed>>
     */
    private function humanRosterMembers(array $members): array
    {
        if ($members === []) {
            return [];
        }

        $automationActorId = $this->automationActorUserId();

        return array_values(array_filter(
            $members,
            static fn (array $member): bool => $automationActorId === null
                || (int) ($member['id'] ?? 0) !== $automationActorId,
        ));
    }

    private function iraAgentId(): int
    {
        return (int) config('dashboard-team-activity.ira_agent_id', 0);
    }

    private function automationActorUserId(): ?int
    {
        $systemEmail = (string) config('cashfree.system_user_email');

        if ($systemEmail === '') {
            return null;
        }

        $userId = User::query()->where('email', $systemEmail)->value('id');

        return $userId !== null ? (int) $userId : null;
    }

    /**
     * @return list<string>
     */
    private function eventAllowlist(): array
    {
        $events = config('dashboard-team-activity.event_allowlist', []);

        return array_values(array_filter(
            is_array($events) ? $events : [],
            static fn (mixed $event): bool => is_string($event) && $event !== '',
        ));
    }

    /**
     * @param  list<int>  $userIds
     * @param  list<string>  $allowlist
     * @return array<int, AuditLog>
     */
    private function latestAuditsFor(array $userIds, array $allowlist): array
    {
        if ($userIds === [] || $allowlist === []) {
            return [];
        }

        $latestIds = AuditLog::query()
            ->selectRaw('MAX(id) as id')
            ->whereIn('user_id', $userIds)
            ->whereIn('event', $allowlist)
            ->groupBy('user_id')
            ->pluck('id')
            ->filter()
            ->all();

        if ($latestIds === []) {
            return [];
        }

        return AuditLog::query()
            ->with(RecentActivityPresenter::eagerLoadRelations())
            ->whereIn('id', $latestIds)
            ->get()
            ->keyBy(fn (AuditLog $log): int => (int) $log->user_id)
            ->all();
    }

    /**
     * @param  array<int, AuditLog>  $latestByUser
     * @param  list<string>  $allowlist
     * @return array<int, Carbon>
     */
    private function previousActivityAtByUser(array $latestByUser, array $allowlist): array
    {
        if ($latestByUser === [] || $allowlist === []) {
            return [];
        }

        $todayStart = today();

        // One grouped query: max prior allowlisted audit id per user, bounded by each user's latest.
        $previousIds = AuditLog::query()
            ->selectRaw('user_id, MAX(id) as id')
            ->whereIn('event', $allowlist)
            ->where(function ($query) use ($latestByUser): void {
                foreach ($latestByUser as $userId => $latestAudit) {
                    $query->orWhere(function ($inner) use ($userId, $latestAudit): void {
                        $inner->where('user_id', $userId)
                            ->where('id', '<', $latestAudit->id);
                    });
                }
            })
            ->groupBy('user_id')
            ->pluck('id', 'user_id');

        if ($previousIds->isEmpty()) {
            return [];
        }

        $previousByUser = [];

        foreach (
            AuditLog::query()
                ->whereIn('id', $previousIds->values()->all())
                ->get(['id', 'user_id', 'created_at']) as $previousAudit
        ) {
            if ($previousAudit->created_at !== null && $previousAudit->created_at >= $todayStart) {
                $previousByUser[(int) $previousAudit->user_id] = $previousAudit->created_at;
            }
        }

        return $previousByUser;
    }

    /**
     * @param  Collection<int, AuditLog>  $auditLogs
     * @return Collection<int, RecentActivityItem>
     */
    private function presentItemsById(Collection $auditLogs): Collection
    {
        if ($auditLogs->isEmpty()) {
            return collect();
        }

        $missingRelations = $auditLogs->filter(
            static fn (AuditLog $log): bool => ! $log->relationLoaded('auditable') || ! $log->relationLoaded('user'),
        );

        if ($missingRelations->isNotEmpty()) {
            $auditLogs = AuditLog::query()
                ->with(RecentActivityPresenter::eagerLoadRelations())
                ->whereIn('id', $auditLogs->pluck('id'))
                ->get();
        }

        return $this->activityPresenter->presentItemsById($auditLogs);
    }
}
