<?php

namespace App\Services\Dashboard;

use App\Jobs\Dashboard\RefreshDashboardAuditLogCountJob;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Cross-request cache for the operator dashboard.
 *
 * Fast path (cases / presence) uses a short-TTL active-incident snapshot.
 * The shared cache stores a plain-array projection only (never Eloquent graphs).
 * Slow path (admin table COUNTs) uses a separate short-TTL scalar cache so
 * live polls do not re-scan orders / users / audit_logs on every request.
 */
class OperatorDashboardCache
{
    public const SNAPSHOT_CACHE_KEY = 'operator.dashboard.snapshot:v3';

    public const SLOW_SCALARS_CACHE_KEY = 'operator.dashboard.slow_scalars:v1';

    public const AUDIT_LOG_COUNT_CACHE_KEY = 'operator.dashboard.audit_log_count:v1';

    public const AUDIT_LOG_COUNT_LAST_KNOWN_KEY = 'operator.dashboard.audit_log_count:last_known';

    public const AUDIT_LOG_COUNT_REFRESH_LOCK_KEY = 'operator.dashboard.audit_log_count:refresh_lock';

    public function __construct(
        private readonly ActiveIncidentSnapshotPayload $snapshotPayload,
    ) {}

    /**
     * @param  callable(): Collection<int, Incident>  $loader
     * @return Collection<int, Incident>
     */
    public function rememberActiveIncidents(callable $loader): Collection
    {
        return $this->rememberCachedSnapshot($loader)->incidents;
    }

    /**
     * @param  callable(): Collection<int, Incident>  $loader
     */
    public function rememberCachedSnapshot(callable $loader): CachedActiveIncidentSnapshot
    {
        if (! $this->snapshotCacheEnabled()) {
            return $this->buildCachedSnapshot($loader());
        }

        $cached = Cache::get(self::SNAPSHOT_CACHE_KEY);

        if ($this->snapshotPayload->isValidPayload($cached)) {
            $decoded = $this->snapshotPayload->decodeCached($cached);

            if ($decoded instanceof CachedActiveIncidentSnapshot) {
                return $decoded;
            }
        }

        $built = $this->buildCachedSnapshot($loader());

        $this->storeSnapshotCache(
            $this->snapshotPayload->encode(
                $built->incidents,
                $built->queueCounts,
                $built->slaCounts,
            ),
        );

        return $built;
    }

    public function forgetSnapshot(): void
    {
        Cache::forget(self::SNAPSHOT_CACHE_KEY);
        Cache::forget('operator.dashboard.snapshot:v1');
        Cache::forget('operator.dashboard.snapshot:v2');
    }

    public function forgetSlowScalars(): void
    {
        Cache::forget(self::SLOW_SCALARS_CACHE_KEY);
        Cache::forget(self::AUDIT_LOG_COUNT_CACHE_KEY);
    }

    public function forgetAll(): void
    {
        $this->forgetSnapshot();
        $this->forgetSlowScalars();
    }

    public function snapshotCacheEnabled(): bool
    {
        return (bool) config('dashboard.snapshot_cache_enabled', true);
    }

    public function snapshotTtlSeconds(): int
    {
        $ttl = (int) config('dashboard.snapshot_cache_ttl_seconds', 30);

        return max(15, min(30, $ttl));
    }

    public function slowScalarsTtlSeconds(): int
    {
        $ttl = (int) config('dashboard.slow_scalars_cache_ttl_seconds', 30);

        return max(15, min(60, $ttl));
    }

    /**
     * @return array{total_orders: int, total_users: int, audit_log_count: int}
     */
    public function slowScalars(): array
    {
        /** @var array{total_orders?: int, total_users?: int, audit_log_count?: int} $fast */
        $fast = Cache::remember(
            self::SLOW_SCALARS_CACHE_KEY,
            now()->addSeconds($this->slowScalarsTtlSeconds()),
            fn (): array => [
                'total_orders' => Order::query()->count(),
                'total_users' => User::query()->count(),
            ],
        );

        return [
            'total_orders' => (int) ($fast['total_orders'] ?? 0),
            'total_users' => (int) ($fast['total_users'] ?? 0),
            'audit_log_count' => $this->auditLogCount(),
        ];
    }

    /**
     * Last-known audit_logs total. A miss never runs COUNT(*) on the request.
     */
    public function auditLogCount(): int
    {
        $fresh = Cache::get(self::AUDIT_LOG_COUNT_CACHE_KEY);
        if (is_numeric($fresh)) {
            return (int) $fresh;
        }

        $lastKnown = Cache::get(self::AUDIT_LOG_COUNT_LAST_KNOWN_KEY);
        if (is_numeric($lastKnown)) {
            $this->queueAuditLogCountRefresh();

            return (int) $lastKnown;
        }

        $bundled = Cache::get(self::SLOW_SCALARS_CACHE_KEY);
        if (is_array($bundled) && is_numeric($bundled['audit_log_count'] ?? null)) {
            $count = (int) $bundled['audit_log_count'];
            Cache::put(
                self::AUDIT_LOG_COUNT_LAST_KNOWN_KEY,
                $count,
                now()->addSeconds($this->auditLogCountLastKnownTtlSeconds()),
            );
            $this->queueAuditLogCountRefresh();

            return $count;
        }

        $this->queueAuditLogCountRefresh();

        return 0;
    }

    public function refreshAuditLogCount(): int
    {
        try {
            $count = AuditLog::query()->count();
            Cache::put(
                self::AUDIT_LOG_COUNT_CACHE_KEY,
                $count,
                now()->addSeconds($this->slowScalarsTtlSeconds()),
            );
            Cache::put(
                self::AUDIT_LOG_COUNT_LAST_KNOWN_KEY,
                $count,
                now()->addSeconds($this->auditLogCountLastKnownTtlSeconds()),
            );

            return $count;
        } finally {
            Cache::forget(self::AUDIT_LOG_COUNT_REFRESH_LOCK_KEY);
        }
    }

    public function queueAuditLogCountRefresh(): void
    {
        $lockSeconds = max(30, (int) config('dashboard.audit_log_count_refresh_lock_seconds', 120));
        if (! Cache::add(self::AUDIT_LOG_COUNT_REFRESH_LOCK_KEY, 1, $lockSeconds)) {
            return;
        }

        RefreshDashboardAuditLogCountJob::dispatch()->afterResponse();
    }

    public function auditLogCountLastKnownTtlSeconds(): int
    {
        return max(300, (int) config('dashboard.audit_log_count_last_known_ttl_seconds', 86400));
    }

    /**
     * @param  array{v: int, incidents: list<array<string, mixed>>, queue_counts?: array<string, int>, sla_counts?: array<string, int>}  $payload
     */
    private function storeSnapshotCache(array $payload): void
    {
        $encoded = json_encode($payload);

        if ($encoded === false) {
            return;
        }

        // MySQL cache.value is mediumtext (~16 MB). Skip oversize payloads instead of
        // logging the full SQL/bindings on insert failure.
        if (strlen($encoded) > 15 * 1024 * 1024) {
            return;
        }

        try {
            Cache::put(
                self::SNAPSHOT_CACHE_KEY,
                $payload,
                now()->addSeconds($this->snapshotTtlSeconds()),
            );

            Cache::forget('operator.dashboard.snapshot:v1');
            Cache::forget('operator.dashboard.snapshot:v2');
        } catch (\Throwable $exception) {
            report(new \RuntimeException(
                'Dashboard snapshot cache write failed: '.$exception->getMessage(),
                (int) $exception->getCode(),
                $exception,
            ));
        }
    }

    /**
     * @param  Collection<int, Incident>  $incidents
     */
    private function buildCachedSnapshot(Collection $incidents): CachedActiveIncidentSnapshot
    {
        $eloquent = $incidents instanceof \Illuminate\Database\Eloquent\Collection
            ? $incidents
            : new \Illuminate\Database\Eloquent\Collection($incidents->all());

        return app(DashboardClassificationIndex::class)->buildCachedSnapshot($eloquent);
    }
}
