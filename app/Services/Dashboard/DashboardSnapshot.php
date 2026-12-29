<?php

namespace App\Services\Dashboard;

use App\Enums\IncidentStatus;
use App\Enums\OperationQueue;
use App\Enums\ServiceCaseSlaStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\AlreadyWhitelistedUnlockService;
use App\Services\Commercial\CommercialStateResolver;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\Operations\OperationsRoleService;
use App\Services\ServiceCaseAssignmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class DashboardSnapshot
{
    /** @var Collection<int, Incident> */
    private Collection $activeIncidents;

    /** @var array{overdue_cases: int, warning_cases: int, service_overdue_cases: int, service_warning_cases: int, hardware_overdue_cases: int, hardware_warning_cases: int}|null */
    private ?array $slaCounts = null;

    /** @var array<string, Collection<int, Incident>>|null */
    private ?array $queueIncidents = null;

    /** @var array<string, array{open_cases: int, waiting_cases: int}> */
    private array $operationalKpiCounts = [];

    /** @var array<string, int>|null */
    private ?array $precomputedQueueCounts = null;

    /** @var array<string, Collection<int, Incident>>|null */
    private ?array $preloadedQueueIncidents = null;

    /** @var array<string, list<Incident>>|null */
    private ?array $rawQueueBuckets = null;

    /** @var array<string, array<string, int>> */
    private array $precomputedFilterCountsByScope = [];

    public function __construct(
        Collection $activeIncidents,
        private readonly OperationsQueueClassifier $queueClassifier,
        ?array $precomputedQueueCounts = null,
        ?array $precomputedSlaCounts = null,
        ?array $preloadedQueueIncidents = null,
        ?array $rawQueueBuckets = null,
    ) {
        $this->activeIncidents = $activeIncidents;
        $this->precomputedQueueCounts = $precomputedQueueCounts;
        $this->preloadedQueueIncidents = $preloadedQueueIncidents;
        $this->rawQueueBuckets = $rawQueueBuckets;

        if ($precomputedSlaCounts !== null) {
            $this->slaCounts = $precomputedSlaCounts;
        }

        if ($preloadedQueueIncidents !== null) {
            $this->queueIncidents = $preloadedQueueIncidents;
        }
    }

    public static function load(): self
    {
        return app(DashboardSnapshotStore::class)->get();
    }

    /**
     * @return Collection<int, Incident>
     */
    public function activeIncidents(): Collection
    {
        return $this->activeIncidents;
    }

    /**
     * @return array{
     *     overdue_cases: int,
     *     warning_cases: int,
     *     service_overdue_cases: int,
     *     service_warning_cases: int,
     *     hardware_overdue_cases: int,
     *     hardware_warning_cases: int
     * }
     */
    public function slaCounts(?Carbon $now = null): array
    {
        if ($this->slaCounts !== null) {
            return $this->slaCounts;
        }

        $now ??= now();
        $service = $this->countSlaStatuses(
            $this->activeIncidents->filter(fn (Incident $incident): bool => ! $this->queueClassifier->isHardware($incident)),
            $now,
        );
        $hardware = $this->countSlaStatuses(
            $this->activeIncidents->filter(fn (Incident $incident): bool => $this->queueClassifier->isHardware($incident)),
            $now,
        );

        return $this->slaCounts = [
            'overdue_cases' => $service['overdue_cases'] + $hardware['overdue_cases'],
            'warning_cases' => $service['warning_cases'] + $hardware['warning_cases'],
            'service_overdue_cases' => $service['overdue_cases'],
            'service_warning_cases' => $service['warning_cases'],
            'hardware_overdue_cases' => $hardware['overdue_cases'],
            'hardware_warning_cases' => $hardware['warning_cases'],
        ];
    }

    /**
     * @return array{overdue_cases: int, warning_cases: int}
     */
    public function serviceSlaCounts(?Carbon $now = null): array
    {
        $counts = $this->slaCounts($now);

        return [
            'overdue_cases' => $counts['service_overdue_cases'],
            'warning_cases' => $counts['service_warning_cases'],
        ];
    }

    /**
     * @return array{overdue_cases: int, warning_cases: int}
     */
    public function hardwareSlaCounts(?Carbon $now = null): array
    {
        $counts = $this->slaCounts($now);

        return [
            'overdue_cases' => $counts['hardware_overdue_cases'],
            'warning_cases' => $counts['hardware_warning_cases'],
        ];
    }

    /**
     * @param  Collection<int, Incident>  $incidents
     * @return array{overdue_cases: int, warning_cases: int}
     */
    private function countSlaStatuses(Collection $incidents, Carbon $now): array
    {
        return [
            'overdue_cases' => $incidents
                ->filter(fn (Incident $incident): bool => $incident->isPendingAdmin()
                    && $incident->slaStatus($now) === ServiceCaseSlaStatus::Overdue)
                ->count(),
            'warning_cases' => $incidents
                ->filter(fn (Incident $incident): bool => $incident->isPendingAdmin()
                    && $incident->slaStatus($now) === ServiceCaseSlaStatus::Warning)
                ->count(),
        ];
    }

    /**
     * @return Collection<int, Incident>
     */
    public function overdue(?Carbon $now = null): Collection
    {
        $now ??= now();

        return $this->activeIncidents
            ->filter(fn (Incident $incident): bool => $incident->isPendingAdmin()
                && $incident->slaStatus($now) === ServiceCaseSlaStatus::Overdue)
            ->values();
    }

    /**
     * @return Collection<int, Incident>
     */
    public function warning(?Carbon $now = null): Collection
    {
        $now ??= now();

        return $this->activeIncidents
            ->filter(fn (Incident $incident): bool => $incident->isPendingAdmin()
                && $incident->slaStatus($now) === ServiceCaseSlaStatus::Warning)
            ->values();
    }

    /**
     * @return array{open_cases: int, waiting_cases: int}
     */
    public function operationalKpiCounts(?User $scopeUser = null): array
    {
        $cacheKey = (string) ($scopeUser?->id ?? 'all');

        if (isset($this->operationalKpiCounts[$cacheKey])) {
            return $this->operationalKpiCounts[$cacheKey];
        }

        return $this->operationalKpiCounts[$cacheKey] = [
            'open_cases' => $this->openCount($scopeUser),
            'waiting_cases' => $this->waitingCount(),
        ];
    }

    public function openCount(?User $scopeUser = null): int
    {
        if ($scopeUser !== null) {
            return $this->openIncidents($scopeUser)->count();
        }

        $counts = $this->queueCounts();

        return ($counts[OperationQueue::ActionRequired->value] ?? 0)
            + ($counts[OperationQueue::Scheduled->value] ?? 0)
            + ($counts[OperationQueue::Attention->value] ?? 0);
    }

    public function myWorkCount(User $scopeUser): int
    {
        return $this->incidentsForQueue(OperationQueue::MyWork->value, $scopeUser)->count();
    }

    public function waitingCount(): int
    {
        return $this->queueCounts()[OperationQueue::WaitingCustomer->value] ?? 0;
    }

    /**
     * @return Collection<int, Incident>
     */
    public function openIncidents(?User $scopeUser = null): Collection
    {
        return $this->activeIncidents
            ->filter(function (Incident $incident) use ($scopeUser): bool {
                $queue = $this->queueClassifier->classify($incident);

                if (in_array($queue, [
                    OperationQueue::WaitingCustomer,
                    OperationQueue::Completed,
                    OperationQueue::Hardware,
                ], true)) {
                    return false;
                }

                if ($scopeUser !== null && $incident->assigned_to_user_id !== $scopeUser->id) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    /**
     * @return Collection<int, Incident>
     */
    public function myWorkIncidents(User $scopeUser): Collection
    {
        return $this->incidentsForQueue(OperationQueue::MyWork->value, $scopeUser);
    }

    /**
     * @return array<string, int>
     */
    public function queueCounts(?User $scopeUser = null): array
    {
        if ($scopeUser === null && $this->precomputedQueueCounts !== null) {
            return $this->precomputedQueueCounts;
        }

        $this->warmQueueIncidents($scopeUser);

        return collect(OperationQueue::cases())
            ->mapWithKeys(fn (OperationQueue $queue): array => [
                $queue->value => $this->incidentsForQueue($queue->value, $scopeUser)->count(),
            ])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    public function filterCounts(?User $assignedTo = null, ?User $user = null): array
    {
        $scopeKey = $this->filterScopeKey($assignedTo);

        if (isset($this->precomputedFilterCountsByScope[$scopeKey])) {
            return $this->precomputedFilterCountsByScope[$scopeKey];
        }

        $counts = $this->queueCounts($assignedTo);
        $legacyCounts = $this->computeLegacyFilterCountsSinglePass($assignedTo);

        foreach ($legacyCounts as $legacyFilter => $count) {
            $counts[$legacyFilter] = $count;
        }

        return $this->precomputedFilterCountsByScope[$scopeKey] = $counts;
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function rememberFilterCountsForScope(?User $assignedTo, array $counts): void
    {
        $this->precomputedFilterCountsByScope[$this->filterScopeKey($assignedTo)] = $counts;
    }

    /**
     * @return array<string, int>
     */
    public function computeLegacyFilterCountsSinglePass(?User $assignedTo): array
    {
        $counts = array_fill_keys($this->legacyFilterKeys(), 0);
        $now = now();

        $counts['my_cases'] = $this->incidentsForQueue(OperationQueue::MyWork->value, $assignedTo)->count();
        $counts[OperationQueue::ActionRequired->value] = $this->incidentsForQueue(
            OperationQueue::ActionRequired->value,
            $this->scopeUserForQueue(OperationQueue::ActionRequired->value, $assignedTo),
        )->count();
        $counts['action_required'] = $counts[OperationQueue::ActionRequired->value];
        $counts['completed'] = $this->incidentsForFilter('completed', $assignedTo)->count();
        $counts['pending_support'] = $this->incidentsForQueue(
            OperationQueue::Attention->value,
            $this->scopeUserForQueue(OperationQueue::Attention->value, $assignedTo),
        )->count();

        $attentionScoped = $this->incidentsForQueue(OperationQueue::Attention->value);
        if ($this->shouldScopeByAssignee($assignedTo)) {
            $attentionScoped = $attentionScoped
                ->filter(fn (Incident $incident): bool => $incident->assigned_to_user_id === $assignedTo->id);
        }
        $counts['my_attention'] = $attentionScoped->count();
        $counts['high_priority'] = $attentionScoped
            ->filter(fn (Incident $incident): bool => (bool) $incident->high_priority)
            ->count();

        foreach ($this->activeIncidents as $incident) {
            if ($this->matchesPendingAdminLegacyFilter($incident, $assignedTo)) {
                $counts['pending_admin']++;
            }

            if ($this->matchesNeedsAttentionLegacyFilter($incident, $assignedTo)) {
                $counts['needs_attention']++;
            }

            if ($this->matchesSlaLegacyFilter($incident, $assignedTo, ServiceCaseSlaStatus::Overdue, $now)) {
                $counts['overdue']++;
            }

            if ($this->matchesSlaLegacyFilter($incident, $assignedTo, ServiceCaseSlaStatus::Warning, $now)) {
                $counts['warning']++;
            }

            if (! $this->queueClassifier->isCompleted($incident)) {
                $counts['all']++;
            }
        }

        return $counts;
    }

    /**
     * Classify each active incident once and populate every OperationQueue bucket
     * for the given scope. Subsequent incidentsForQueue()/queueCounts() calls reuse
     * the memoized collections without re-running matchesQueue scans.
     */
    private function warmQueueIncidents(?User $scopeUser = null): void
    {
        $this->queueIncidents ??= [];

        $queues = OperationQueue::cases();
        $uncachedQueues = [];

        foreach ($queues as $queue) {
            $key = $this->queueCacheKey($queue->value, $scopeUser);

            if (! array_key_exists($key, $this->queueIncidents)) {
                $uncachedQueues[] = $queue;
            }
        }

        if ($uncachedQueues === []) {
            return;
        }

        /** @var array<string, list<Incident>> $buckets */
        $buckets = [];

        if ($this->rawQueueBuckets !== null) {
            $buckets = $this->rawQueueBuckets;

            if ($scopeUser !== null) {
                $buckets[OperationQueue::MyWork->value] = $this->activeIncidents
                    ->filter(fn (Incident $incident): bool => $this->queueClassifier->matchesMyWork($incident, $scopeUser))
                    ->all();
            }
        } else {
            app(CommercialStateResolver::class)->primeCloseOutcomes($this->activeIncidents);
            app(AlreadyWhitelistedUnlockService::class)->prefetch($this->activeIncidents);

            foreach ($queues as $queue) {
                $buckets[$queue->value] = [];
            }

            foreach ($this->activeIncidents as $incident) {
                $queue = $this->queueClassifier->classify($incident);
                $buckets[$queue->value][] = $incident;

                if ($this->queueClassifier->shouldMirrorInAdminReadyQueue($incident, $queue)) {
                    $buckets[OperationQueue::ActionRequired->value][] = $incident;
                }

                if ($scopeUser !== null && $this->queueClassifier->matchesMyWork($incident, $scopeUser)) {
                    $buckets[OperationQueue::MyWork->value][] = $incident;
                }
            }
        }

        $assignmentService = null;

        foreach ($uncachedQueues as $queue) {
            $incidents = collect($buckets[$queue->value]);

            $queueValue = $queue->value;

            if ($scopeUser !== null && $queueValue === OperationQueue::WaitingCustomer->value) {
                $incidents = $incidents->filter(
                    fn (Incident $incident): bool => $this->queueClassifier->isAssignedWaitingCustomer($incident, $scopeUser),
                );
            }

            if ($scopeUser !== null && $queueValue === OperationQueue::Completed->value) {
                $incidents = $incidents->filter(
                    fn (Incident $incident): bool => (int) $incident->assigned_to_user_id === (int) $scopeUser->id,
                );
            }

            if ($queueValue === OperationQueue::ActionRequired->value) {
                $incidents = $incidents
                    ->unique(fn (Incident $incident): int => (int) $incident->id)
                    ->filter(fn (Incident $incident): bool => ! $this->queueClassifier->isWaitingCustomer($incident)
                        && ! $this->queueClassifier->isHardware($incident));

                if ($scopeUser === null) {
                    $assignmentService ??= app(ServiceCaseAssignmentService::class);
                    $assignmentService->prefetchAdminReadyVisibility($incidents);
                    $incidents = $incidents->filter(
                        fn (Incident $incident): bool => $assignmentService->isVisibleInAdminReadyQueue($incident),
                    );
                }
            }

            $this->queueIncidents[$this->queueCacheKey($queue->value, $scopeUser)] = $incidents->values();
        }
    }

    /**
     * @return list<string>
     */
    private function legacyFilterKeys(): array
    {
        return [
            'pending_admin',
            'needs_attention',
            'my_attention',
            'high_priority',
            'overdue',
            'warning',
            'all',
            'completed',
            'my_cases',
            'pending_support',
        ];
    }

    /**
     * @return Collection<int, Incident>
     */
    public function incidentsForQueue(string $queue, ?User $scopeUser = null): Collection
    {
        if ($scopeUser !== null && $this->shouldScopeByAssignee($scopeUser)) {
            if ($queue === OperationQueue::Completed->value) {
                return $this->activeIncidents
                    ->filter(function (Incident $incident) use ($scopeUser): bool {
                        return $this->queueClassifier->isCompleted($incident)
                            && (int) $incident->assigned_to_user_id === (int) $scopeUser->id;
                    })
                    ->values();
            }
        }

        $cached = $this->queueIncidents[$this->queueCacheKey($queue, $scopeUser)] ?? null;

        if ($cached !== null) {
            return $this->scopeQueueIncidentsForUser($cached, $queue, $scopeUser);
        }

        // Prefer the single-pass warm path so classify() runs once per incident.
        $this->warmQueueIncidents($scopeUser);

        $cached = $this->queueIncidents[$this->queueCacheKey($queue, $scopeUser)] ?? null;

        if ($cached !== null) {
            return $this->scopeQueueIncidentsForUser($cached, $queue, $scopeUser);
        }

        $incidents = $this->activeIncidents
            ->filter(function (Incident $incident) use ($queue, $scopeUser): bool {
                if ($this->queueClassifier->matchesQueue($incident, $queue, $scopeUser)) {
                    return true;
                }

                // Fallback Ready overlay (same rule as warmQueueIncidents).
                return $queue === OperationQueue::ActionRequired->value
                    && $this->queueClassifier->shouldMirrorInAdminReadyQueue(
                        $incident,
                        $this->queueClassifier->classify($incident),
                    );
            });

        if ($scopeUser !== null && $queue === OperationQueue::WaitingCustomer->value) {
            $incidents = $incidents->filter(
                fn (Incident $incident): bool => $this->queueClassifier->isAssignedWaitingCustomer($incident, $scopeUser),
            );
        }

        if ($scopeUser !== null && $queue === OperationQueue::Completed->value) {
            $incidents = $incidents->filter(
                fn (Incident $incident): bool => (int) $incident->assigned_to_user_id === (int) $scopeUser->id,
            );
        }

        if ($queue === OperationQueue::ActionRequired->value && $scopeUser === null) {
            $assignmentService = app(ServiceCaseAssignmentService::class);
            $assignmentService->prefetchAdminReadyVisibility($incidents);
            $incidents = $incidents->filter(
                fn (Incident $incident): bool => $assignmentService->isVisibleInAdminReadyQueue($incident),
            );
        }

        $scoped = $this->scopeQueueIncidentsForUser($incidents->values(), $queue, $scopeUser);

        return $this->queueIncidents[$this->queueCacheKey($queue, $scopeUser)] = $scoped;
    }

    /**
     * @return Collection<int, Incident>
     */
    private function scopeQueueIncidentsForUser(Collection $incidents, string $queue, ?User $scopeUser): Collection
    {
        if ($scopeUser === null || ! $this->shouldScopeByAssignee($scopeUser)) {
            return $incidents;
        }

        if ($queue === OperationQueue::Completed->value) {
            return $incidents
                ->filter(fn (Incident $incident): bool => (int) $incident->assigned_to_user_id === (int) $scopeUser->id)
                ->values();
        }

        if ($queue === OperationQueue::WaitingCustomer->value) {
            return $incidents
                ->filter(fn (Incident $incident): bool => $this->queueClassifier->isAssignedWaitingCustomer($incident, $scopeUser))
                ->values();
        }

        return $incidents;
    }

    /**
     * @return Collection<int, Incident>
     */
    public function incidentsForFilter(string $filter, ?User $assignmentScope): Collection
    {
        $queue = $this->mapLegacyFilterToQueue($filter);

        if ($filter === 'my_cases') {
            return $this->incidentsForQueue(OperationQueue::MyWork->value, $assignmentScope);
        }

        if (in_array($filter, [OperationQueue::ActionRequired->value, 'action_required'], true)) {
            return $this->incidentsForQueue(
                OperationQueue::ActionRequired->value,
                $this->scopeUserForQueue(OperationQueue::ActionRequired->value, $assignmentScope),
            );
        }

        if ($filter === 'pending_admin') {
            return $this->activeIncidents
                ->filter(function (Incident $incident) use ($assignmentScope): bool {
                    if (! $incident->isPendingAdmin()) {
                        return false;
                    }

                    if ($this->queueClassifier->isHardware($incident)) {
                        return false;
                    }

                    return $this->matchesAssignmentScope($incident, $assignmentScope);
                })
                ->values();
        }

        if ($filter === 'needs_attention') {
            return $this->activeIncidents
                ->filter(function (Incident $incident) use ($assignmentScope): bool {
                    if (! $incident->isActive() || $incident->status === IncidentStatus::Closed) {
                        return false;
                    }

                    if (! $this->matchesAssignmentScope($incident, $assignmentScope)) {
                        return false;
                    }

                    return $this->orderSerialMissing($incident->order);
                })
                ->values();
        }

        if ($filter === 'my_attention') {
            $attention = $this->incidentsForQueue(OperationQueue::Attention->value);

            if (! $this->shouldScopeByAssignee($assignmentScope)) {
                return $attention;
            }

            return $attention
                ->filter(fn (Incident $incident): bool => $incident->assigned_to_user_id === $assignmentScope->id)
                ->values();
        }

        if (in_array($filter, ['overdue', 'warning'], true)) {
            $targetSla = $filter === 'overdue'
                ? ServiceCaseSlaStatus::Overdue
                : ServiceCaseSlaStatus::Warning;

            return $this->activeIncidents
                ->filter(function (Incident $incident) use ($assignmentScope, $targetSla): bool {
                    if (! $incident->isPendingAdmin()) {
                        return false;
                    }

                    if ($this->queueClassifier->isHardware($incident)) {
                        return false;
                    }

                    if (! $this->matchesAssignmentScope($incident, $assignmentScope)) {
                        return false;
                    }

                    return $incident->slaStatus(now()) === $targetSla;
                })
                ->values();
        }

        if ($filter === 'high_priority') {
            return $this->incidentsForQueue(OperationQueue::Attention->value, $assignmentScope)
                ->filter(fn (Incident $incident): bool => (bool) $incident->high_priority)
                ->values();
        }

        if ($filter === 'all') {
            return $this->activeIncidents
                ->filter(fn (Incident $incident): bool => ! $this->queueClassifier->isCompleted($incident))
                ->values();
        }

        if ($this->shouldScopeByAssignee($assignmentScope)
            && $queue !== OperationQueue::MyWork->value
            && ! $this->isTeamSharedQueue($queue)) {
            return $this->incidentsForQueue($queue, $assignmentScope)
                ->filter(fn (Incident $incident): bool => $incident->assigned_to_user_id === $assignmentScope->id)
                ->values();
        }

        return $this->incidentsForQueue($queue, $this->scopeUserForQueue($queue, $assignmentScope));
    }

    private function shouldScopeByAssignee(?User $assignmentScope): bool
    {
        if ($assignmentScope === null) {
            return false;
        }

        return app(OperationsRoleService::class)->usesSupportQueues($assignmentScope);
    }

    private function matchesAssignmentScope(Incident $incident, ?User $assignmentScope): bool
    {
        if (! $this->shouldScopeByAssignee($assignmentScope)) {
            return true;
        }

        return $incident->assigned_to_user_id === $assignmentScope->id;
    }

    private function isTeamSharedQueue(string $queue): bool
    {
        return in_array($queue, [
            OperationQueue::ActionRequired->value,
            OperationQueue::PendingReview->value,
            OperationQueue::Scheduled->value,
            OperationQueue::Attention->value,
        ], true);
    }

    private function scopeUserForQueue(string $queue, ?User $assignmentScope): ?User
    {
        if ($assignmentScope === null || ! $this->shouldScopeByAssignee($assignmentScope)) {
            return $queue === OperationQueue::MyWork->value ? $assignmentScope : null;
        }

        if (in_array($queue, [
            OperationQueue::MyWork->value,
            OperationQueue::WaitingCustomer->value,
            OperationQueue::Completed->value,
        ], true)) {
            return $assignmentScope;
        }

        return null;
    }

    private function queueCacheKey(string $queue, ?User $scopeUser): string
    {
        return $queue.':'.($scopeUser?->id ?? 'all');
    }

    private function filterScopeKey(?User $assignedTo): string
    {
        return (string) ($assignedTo?->id ?? 'all');
    }

    private function matchesPendingAdminLegacyFilter(Incident $incident, ?User $assignmentScope): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        if ($this->queueClassifier->isHardware($incident)) {
            return false;
        }

        return $this->matchesAssignmentScope($incident, $assignmentScope);
    }

    private function matchesNeedsAttentionLegacyFilter(Incident $incident, ?User $assignmentScope): bool
    {
        if (! $incident->isActive() || $incident->status === IncidentStatus::Closed) {
            return false;
        }

        if (! $this->matchesAssignmentScope($incident, $assignmentScope)) {
            return false;
        }

        return $this->orderSerialMissing($incident->order);
    }

    private function matchesSlaLegacyFilter(
        Incident $incident,
        ?User $assignmentScope,
        ServiceCaseSlaStatus $targetSla,
        Carbon $now,
    ): bool {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        if ($this->queueClassifier->isHardware($incident)) {
            return false;
        }

        if (! $this->matchesAssignmentScope($incident, $assignmentScope)) {
            return false;
        }

        return $incident->slaStatus($now) === $targetSla;
    }

    private function mapLegacyFilterToQueue(string $filter): string
    {
        return match ($filter) {
            'completed' => OperationQueue::Completed->value,
            'pending_support', 'needs_attention', 'my_attention', 'high_priority' => OperationQueue::Attention->value,
            'overdue', 'warning', 'pending_admin', OperationQueue::ActionRequired->value, 'action_required' => OperationQueue::ActionRequired->value,
            'pending_review' => OperationQueue::PendingReview->value,
            'scheduled' => OperationQueue::Scheduled->value,
            'waiting_customer' => OperationQueue::WaitingCustomer->value,
            'attention' => OperationQueue::Attention->value,
            'hardware' => OperationQueue::Hardware->value,
            'my_cases', OperationQueue::MyWork->value => OperationQueue::MyWork->value,
            default => OperationQueue::ActionRequired->value,
        };
    }

    private function orderSerialMissing(?Order $order): bool
    {
        if ($order === null) {
            return false;
        }

        $serial = $order->serial_number;

        if ($serial === null || $serial === '') {
            return true;
        }

        return trim($serial) === '';
    }
}
