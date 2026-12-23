<?php

namespace App\Services\Dashboard;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Short-TTL shared cache for dashboard live refresh KPI strip counts and queue chips.
 * Keys are scoped by viewer and assignee so per-agent "My Work" counts never leak.
 */
class DashboardLiveRefreshMetricsCache
{
    public const CHIP_COUNTS_PREFIX = 'dashboard.live.chip_counts.v1';

    public const OPERATIONAL_KPI_PREFIX = 'dashboard.live.operational_kpis.v1';

    public function ttlSeconds(): int
    {
        $ttl = (int) config('dashboard.live_refresh_kpi_cache_seconds', 12);

        return max(10, min(15, $ttl));
    }

    /**
     * @param  callable(): array<string, int>  $loader
     * @return array<string, int>
     */
    public function rememberChipCounts(?User $viewer, ?User $assignedTo, callable $loader): array
    {
        return Cache::remember(
            $this->chipCountsKey($viewer, $assignedTo),
            $this->ttlSeconds(),
            $loader,
        );
    }

    /**
     * @param  callable(): array{open_cases: int, waiting_cases: int}  $loader
     * @return array{open_cases: int, waiting_cases: int}
     */
    public function rememberOperationalKpis(?User $scopeUser, callable $loader): array
    {
        return Cache::remember(
            $this->operationalKpiKey($scopeUser),
            $this->ttlSeconds(),
            $loader,
        );
    }

    private function chipCountsKey(?User $viewer, ?User $assignedTo): string
    {
        $viewerId = $viewer?->id ?? 0;
        $assignedKey = $assignedTo !== null ? (string) $assignedTo->id : 'global';

        return self::CHIP_COUNTS_PREFIX.':viewer:'.$viewerId.':assignee:'.$assignedKey;
    }

    private function operationalKpiKey(?User $scopeUser): string
    {
        $scopeKey = $scopeUser !== null ? (string) $scopeUser->id : 'global';

        return self::OPERATIONAL_KPI_PREFIX.':scope:'.$scopeKey;
    }
}