<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareWorkspaceFilter;
use App\Enums\HardwareWorkspaceScope;
use App\Jobs\HardwareFulfilment\RefreshHardwareDashboardChipCountJob;
use App\Jobs\HardwareFulfilment\RefreshHardwareDashboardNavCountsJob;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\RefundRequest;
use App\Models\Shipment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Versioned cache for hardware dashboard tab counts. Read-only.
 * Cold filterCounts() takes a short lock so overlapping tabs do not each run the SQL.
 */
final class HardwareDashboardCountsCache
{
    public const FILTER_COUNTS_LOCK_SECONDS = 15;

    public const SCOPE_COUNTS_LAST_KNOWN_KEY = 'hardware.dashboard.scope_counts.last_known';

    public const SCOPE_COUNTS_REFRESH_LOCK_KEY = 'hardware.dashboard.scope_counts.refresh_lock';

    public const FILTER_COUNTS_VERSION_KEY = 'hardware.dashboard.filter_counts.version';

    /** @var array<string, array<string, int>> */
    private array $requestFilterCounts = [];

    /** @var array<string, array{active: int, shipped: int}> */
    private array $requestScopeCounts = [];

    public function __construct(
        private readonly HardwareNeedsActionSqlQuery $needsActionSql,
        private readonly HardwareFulfilmentWorkQueue $workQueue,
    ) {}

    /**
     * Cached or last-known counts without blocking on cold SQL (SWR for progressive first chunk).
     *
     * @return array{
     *     scope_counts: array{active: int, shipped: int},
     *     filter_counts: array<string, int>,
     *     stale: bool,
     *     refresh_queued: bool
     * }
     */
    public function presentationCounts(Carbon $fromIst, Carbon $toIst, string $search = ''): array
    {
        $filterKey = $this->filterCountsCacheKey($fromIst, $toIst, $search);
        $scopeKey = $this->scopeCountsCacheKey($fromIst, $toIst);

        $filter = Cache::get($filterKey);
        $scope = Cache::get($scopeKey);
        $stale = false;
        $refreshQueued = false;

        if (! is_array($filter)) {
            $filter = Cache::get($this->filterCountsLastKnownKey($search));
            if (is_array($filter)) {
                $stale = true;
            } else {
                $filter = [];
                $stale = true;
                $refreshQueued = true;
            }
        }

        if (! is_array($scope)) {
            $scope = Cache::get($this->scopeCountsLastKnownKey());
            if (is_array($scope)) {
                $stale = true;
            } else {
                $scope = ['active' => 0, 'shipped' => 0];
                $stale = true;
                $refreshQueued = true;
            }
        }

        if ($refreshQueued) {
            $this->queueBackgroundRefresh($fromIst, $toIst, $search);
        }

        return [
            'scope_counts' => $scope,
            'filter_counts' => $filter,
            'stale' => $stale,
            'refresh_queued' => $refreshQueued,
        ];
    }

    /**
     * Last captured tab counts only. Does not run SQL or queue a refresh.
     *
     * @return array{scope_counts: array{active: int, shipped: int}, filter_counts: array<string, int>}|null
     */
    public function cachedTabCounts(Carbon $fromIst, Carbon $toIst, string $search = ''): ?array
    {
        $filterKey = $this->filterCountsCacheKey($fromIst, $toIst, $search);
        $scopeKey = $this->scopeCountsCacheKey($fromIst, $toIst);
        $filter = Cache::get($filterKey);
        $scope = Cache::get($scopeKey);

        if (! is_array($filter)) {
            $filter = Cache::get($this->filterCountsLastKnownKey($search));
        }

        if (! is_array($scope)) {
            $scope = Cache::get($this->scopeCountsLastKnownKey());
        }

        if (! is_array($filter) || $filter === [] || ! is_array($scope) || ! array_key_exists('active', $scope)) {
            return null;
        }

        $filterCounts = [];
        foreach ($filter as $key => $value) {
            $filterCounts[(string) $key] = (int) $value;
        }

        return [
            'scope_counts' => [
                'active' => (int) $scope['active'],
                'shipped' => (int) ($scope['shipped'] ?? 0),
            ],
            'filter_counts' => $filterCounts,
        ];
    }

    /**
     * Redis tab total for a progressive Shipping or All Active slice.
     * Null when search would apply, or when no cached tab count exists.
     */
    public function progressiveQueueTotal(
        HardwareWorkspaceScope $scope,
        HardwareWorkspaceFilter $filter,
        Carbon $fromIst,
        Carbon $toIst,
    ): ?int {
        $cached = $this->cachedTabCounts($fromIst, $toIst, '');
        if ($cached === null) {
            return null;
        }

        if ($filter === HardwareWorkspaceFilter::All && $scope === HardwareWorkspaceScope::Active) {
            return (int) $cached['scope_counts']['active'];
        }

        if ($filter->isShipping() && array_key_exists($filter->value, $cached['filter_counts'])) {
            return (int) $cached['filter_counts'][$filter->value];
        }

        return null;
    }

    /**
     * Ordered Needs Action identifiers. Short TTL, then the last-known list.
     *
     * @param  callable(): array{
     *     entries: list<array{kind: string, id: int}>,
     *     fulfilment_ids: list<int>,
     *     order_ids: list<int>,
     *     total: int
     * }  $resolver
     * @return array{
     *     entries: list<array{kind: string, id: int}>,
     *     fulfilment_ids: list<int>,
     *     order_ids: list<int>,
     *     total: int
     * }
     */
    public function rememberNeedsActionIdentifiers(Carbon $fromIst, Carbon $toIst, callable $resolver): array
    {
        $version = $this->needsActionIdentifierVersion();
        $key = $this->needsActionIdsCacheKey($fromIst, $toIst, $version);
        $cached = Cache::get($key);
        if ($this->isNeedsActionIdentifierPayload($cached)) {
            return $cached;
        }

        $lastKnown = Cache::get($this->needsActionIdsLastKnownKey());
        if ($this->isNeedsActionIdentifierPayload($lastKnown)) {
            Cache::put($key, $lastKnown, $this->needsActionIdsTtlSeconds());

            return $lastKnown;
        }

        $fresh = $resolver();
        if (! $this->isNeedsActionIdentifierPayload($fresh)) {
            return [
                'entries' => [],
                'fulfilment_ids' => [],
                'order_ids' => [],
                'total' => 0,
            ];
        }

        if ($this->needsActionIdentifierVersion() === $version) {
            $this->storeNeedsActionIdentifiers($fromIst, $toIst, $fresh);
        }

        return $fresh;
    }

    /**
     * @param  array{
     *     entries: list<array{kind: string, id: int}>,
     *     fulfilment_ids: list<int>,
     *     order_ids: list<int>,
     *     total: int
     * }  $payload
     */
    public function storeNeedsActionIdentifiers(Carbon $fromIst, Carbon $toIst, array $payload): void
    {
        $version = $this->needsActionIdentifierVersion();
        Cache::put(
            $this->needsActionIdsCacheKey($fromIst, $toIst, $version),
            $payload,
            $this->needsActionIdsTtlSeconds(),
        );
        Cache::put($this->needsActionIdsLastKnownKey(), $payload, $this->lastKnownTtlSeconds());
    }

    public function refreshNeedsActionIdentifiers(Carbon $fromIst, Carbon $toIst): void
    {
        $this->storeNeedsActionIdentifiers(
            $fromIst,
            $toIst,
            $this->needsActionSql->orderedNeedsActionIdentifiers($fromIst, $toIst, ''),
        );
    }

    /**
     * Drop the current Needs Action id list and its last-known copy.
     * The version bump orphans any short-TTL key still inside its window.
     * Filter-count keys are versioned the same way so the next dashboard
     * read recomputes instead of serving a pre-change total.
     */
    public function forgetNeedsActionIdentifiers(): void
    {
        Cache::increment(self::NEEDS_ACTION_IDS_VERSION_KEY);
        Cache::forget($this->needsActionIdsLastKnownKey());
        $this->forgetFilterCounts();
    }

    /**
     * Orphan every short-TTL Needs Action / tab count. The next read misses
     * and stores a fresh total. Repeated polls inside the TTL reuse that total.
     */
    public function forgetFilterCounts(): void
    {
        Cache::increment(self::FILTER_COUNTS_VERSION_KEY);
    }

    public static function registerModelInvalidation(): void
    {
        $forget = static function (): void {
            app(self::class)->forgetNeedsActionIdentifiers();
        };

        HardwareFulfilment::saved($forget);
        HardwareFulfilment::deleted($forget);
        HardwareFulfilmentSerial::saved($forget);
        HardwareFulfilmentSerial::deleted($forget);
        Shipment::saved($forget);
        Shipment::deleted($forget);
        RefundRequest::saved($forget);
        RefundRequest::deleted($forget);
    }

    public function queueBackgroundRefresh(Carbon $fromIst, Carbon $toIst, string $search = ''): void
    {
        RefreshHardwareDashboardNavCountsJob::dispatch(
            $fromIst->toIso8601String(),
            $toIst->toIso8601String(),
            $search,
        )->afterResponse();
    }

    /**
     * Warm live filter + scope counts (SQL) and store last-known snapshots.
     */
    public function warmLiveCounts(Carbon $fromIst, Carbon $toIst, string $search = ''): void
    {
        $this->filterCounts($fromIst, $toIst, $search);
        $this->scopeCounts($fromIst, $toIst);
        if (trim($search) === '') {
            $this->refreshNeedsActionIdentifiers($fromIst, $toIst);
        }
    }

    /**
     * @return array<string, int>
     */
    public function filterCounts(Carbon $fromIst, Carbon $toIst, string $search = ''): array
    {
        $ttl = $this->countsTtlSeconds();
        $memoKey = 'filter|'.$this->filterCountsVersion().'|'.$this->rangeCacheIdentity($fromIst, $toIst).'|'.strtoupper(trim($search));

        if (array_key_exists($memoKey, $this->requestFilterCounts)) {
            return $this->requestFilterCounts[$memoKey];
        }

        $key = $this->filterCountsCacheKey($fromIst, $toIst, $search);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            Cache::put($this->filterCountsLastKnownKey($search), $cached, $this->lastKnownTtlSeconds());

            return $this->requestFilterCounts[$memoKey] = $cached;
        }

        $lastKnownKey = $this->filterCountsLastKnownKey($search);
        $lastKnown = Cache::get($lastKnownKey);
        $lock = null;
        $acquired = false;

        try {
            $lock = Cache::lock($this->filterCountsLockName($fromIst, $toIst, $search), self::FILTER_COUNTS_LOCK_SECONDS);
            $acquired = $lock->get();
        } catch (Throwable) {
            $lock = null;
            $acquired = false;
        }

        if ($lock !== null && ! $acquired) {
            if (is_array($lastKnown) && $lastKnown !== []) {
                return $this->requestFilterCounts[$memoKey] = $lastKnown;
            }

            try {
                $acquired = $lock->block(12);
            } catch (LockTimeoutException) {
                $acquired = false;
            }
        }

        try {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                Cache::put($lastKnownKey, $cached, $this->lastKnownTtlSeconds());

                return $this->requestFilterCounts[$memoKey] = $cached;
            }

            $counts = $this->needsActionSql->filterCounts($fromIst, $toIst, $search);
            Cache::put($key, $counts, $ttl);
            Cache::put($lastKnownKey, $counts, $this->lastKnownTtlSeconds());

            return $this->requestFilterCounts[$memoKey] = $counts;
        } finally {
            if ($acquired && $lock !== null) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // The lock TTL is the backstop when release fails.
                }
            }
        }
    }

    public function filterCountsLockName(Carbon $fromIst, Carbon $toIst, string $search = ''): string
    {
        return 'hardware.dashboard.filter_counts.lock.'.sha1($this->filterCountsCacheKey($fromIst, $toIst, $search));
    }

    /**
     * Ready Queue / live chip. Never calls workspaceTotal() on the request.
     * A fresh short-TTL value is returned as-is. A stale bucket serves the 24h
     * last-known total and refreshes behind a non-blocking lock.
     */
    /**
     * Needs Action integer for the dashboard Hardware queue pill.
     * Reads the same cached filter bucket as the Hardware workspace tab.
     * Does not run SQL and does not queue a refresh.
     */
    public function cachedNeedsActionCount(Carbon $fromIst, Carbon $toIst): int
    {
        $filter = Cache::get($this->filterCountsCacheKey($fromIst, $toIst, ''));
        if (! is_array($filter)) {
            $filter = Cache::get($this->filterCountsLastKnownKey(''));
        }

        if (! is_array($filter)) {
            return 0;
        }

        return (int) ($filter[HardwareWorkspaceFilter::NeedsAction->value] ?? 0);
    }

    public function activeChipCount(Carbon $fromIst, Carbon $toIst): int
    {
        $fresh = Cache::get($this->scopeCountsCacheKey($fromIst, $toIst));
        if (is_array($fresh) && array_key_exists('active', $fresh)) {
            return (int) $fresh['active'];
        }

        $lastKnown = Cache::get(self::SCOPE_COUNTS_LAST_KNOWN_KEY);
        $active = is_array($lastKnown) ? (int) ($lastKnown['active'] ?? 0) : 0;

        $this->queueChipScopeRefresh($fromIst, $toIst);

        return $active;
    }

    public function queueChipScopeRefresh(Carbon $fromIst, Carbon $toIst): void
    {
        $lockSeconds = max(30, (int) config('dashboard.hardware_chip_refresh_lock_seconds', 120));
        if (! Cache::add(self::SCOPE_COUNTS_REFRESH_LOCK_KEY, 1, $lockSeconds)) {
            return;
        }

        RefreshHardwareDashboardChipCountJob::dispatch(
            $fromIst->toIso8601String(),
            $toIst->toIso8601String(),
        )->afterResponse();
    }

    public function refreshChipScopeCounts(Carbon $fromIst, Carbon $toIst): array
    {
        try {
            return $this->scopeCounts($fromIst, $toIst);
        } finally {
            Cache::forget(self::SCOPE_COUNTS_REFRESH_LOCK_KEY);
        }
    }

    /**
     * @return array{active: int, shipped: int}
     */
    public function scopeCounts(Carbon $fromIst, Carbon $toIst): array
    {
        $ttl = $this->countsTtlSeconds();
        $memoKey = 'scope|'.$this->rangeCacheIdentity($fromIst, $toIst);

        if (array_key_exists($memoKey, $this->requestScopeCounts)) {
            return $this->requestScopeCounts[$memoKey];
        }

        $key = $this->scopeCountsCacheKey($fromIst, $toIst);

        $counts = Cache::remember($key, $ttl, fn (): array => [
            'active' => $this->workQueue->workspaceTotal($fromIst, $toIst),
            'shipped' => $this->needsActionSql->completedCount(),
        ]);

        Cache::put($this->scopeCountsLastKnownKey(), $counts, $this->lastKnownTtlSeconds());

        return $this->requestScopeCounts[$memoKey] = $counts;
    }

    private const NEEDS_ACTION_IDS_VERSION_KEY = 'hardware.dashboard.needs_action_ids.version';

    private function needsActionIdentifierVersion(): int
    {
        return (int) Cache::get(self::NEEDS_ACTION_IDS_VERSION_KEY, 0);
    }

    private function needsActionIdsCacheKey(Carbon $fromIst, Carbon $toIst, int $version): string
    {
        return 'hardware.dashboard.needs_action_ids.'.$version.'.'.sha1($this->rangeCacheIdentity($fromIst, $toIst));
    }

    private function needsActionIdsLastKnownKey(): string
    {
        return 'hardware.dashboard.needs_action_ids.last_known';
    }

    private function needsActionIdsTtlSeconds(): int
    {
        return max(60, min(120, (int) config('dashboard.hardware_needs_action_ids_ttl_seconds', 90)));
    }

    private function isNeedsActionIdentifierPayload(mixed $value): bool
    {
        return is_array($value)
            && isset($value['entries'], $value['fulfilment_ids'], $value['order_ids'], $value['total'])
            && is_array($value['entries'])
            && is_array($value['fulfilment_ids'])
            && is_array($value['order_ids']);
    }

    private function filterCountsLastKnownKey(string $search): string
    {
        return 'hardware.dashboard.filter_counts.last_known.'.sha1(strtoupper(trim($search)));
    }

    private function scopeCountsLastKnownKey(): string
    {
        return self::SCOPE_COUNTS_LAST_KNOWN_KEY;
    }

    public function filterCountsCacheKey(Carbon $fromIst, Carbon $toIst, string $search = ''): string
    {
        $identity = $this->rangeCacheIdentity($fromIst, $toIst);

        return 'hardware.dashboard.filter_counts.v'.$this->filterCountsVersion().'.'.sha1(
            $identity.'|'.strtoupper(trim($search)),
        );
    }

    private function filterCountsVersion(): int
    {
        return (int) Cache::get(self::FILTER_COUNTS_VERSION_KEY, 0);
    }

    private function scopeCountsCacheKey(Carbon $fromIst, Carbon $toIst): string
    {
        return 'hardware.dashboard.scope_counts.'.sha1($this->rangeCacheIdentity($fromIst, $toIst));
    }

    /**
     * Stable cache identity: query range uses real instants; keys bucket "to" per TTL.
     */
    public function rangeCacheIdentity(Carbon $fromIst, Carbon $toIst): string
    {
        $ttl = $this->countsTtlSeconds();
        $bucketStart = intdiv($toIst->timestamp, $ttl) * $ttl;
        $bucketTo = Carbon::createFromTimestamp($bucketStart, $toIst->timezone);

        return $fromIst->toIso8601String().'|'.$bucketTo->toIso8601String();
    }

    private function countsTtlSeconds(): int
    {
        return max(5, (int) config('dashboard.hardware_counts_ttl_seconds', 240));
    }

    private function lastKnownTtlSeconds(): int
    {
        return max(60, (int) config('dashboard.hardware_counts_last_known_ttl_seconds', 86400));
    }
}
