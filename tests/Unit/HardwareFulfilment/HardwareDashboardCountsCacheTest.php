<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HardwareDashboardCountsCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
    }

    public function test_default_filter_counts_ttl_is_three_to_five_minutes(): void
    {
        $seconds = (int) config('dashboard.hardware_counts_ttl_seconds');

        $this->assertGreaterThanOrEqual(180, $seconds);
        $this->assertLessThanOrEqual(300, $seconds);
    }

    public function test_cold_filter_counts_return_last_known_when_lock_is_held(): void
    {
        config([
            'dashboard.hardware_counts_ttl_seconds' => 240,
            'cache.default' => 'array',
        ]);
        Cache::flush();

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::parse('2026-12-07 16:00:10', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $written = app(HardwareDashboardCountsCache::class)->filterCounts($from, $to, '');
        $cacheKey = app(HardwareDashboardCountsCache::class)->filterCountsCacheKey($from, $to, '');
        Cache::forget($cacheKey);

        $lock = Cache::lock(
            app(HardwareDashboardCountsCache::class)->filterCountsLockName($from, $to, ''),
            HardwareDashboardCountsCache::FILTER_COUNTS_LOCK_SECONDS,
        );
        $this->assertTrue($lock->get());

        try {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $served = app(HardwareDashboardCountsCache::class)->filterCounts($from, $to, '');

            $this->assertSame($written, $served);
            $this->assertSame(0, count(DB::getQueryLog()));
            $this->assertNull(Cache::get($cacheKey));
        } finally {
            $lock->release();
        }
    }

    public function test_range_identity_buckets_to_within_ttl_window(): void
    {
        config(['dashboard.hardware_counts_ttl_seconds' => 30]);

        $cache = app(HardwareDashboardCountsCache::class);
        $from = Carbon::parse('2026-11-11 10:00:00', 'Asia/Kolkata');
        $toA = Carbon::parse('2026-11-11 10:00:05', 'Asia/Kolkata');
        $toB = Carbon::parse('2026-11-11 10:00:25', 'Asia/Kolkata');
        $toNextBucket = Carbon::parse('2026-11-11 10:00:35', 'Asia/Kolkata');

        $this->assertSame(
            $cache->rangeCacheIdentity($from, $toA),
            $cache->rangeCacheIdentity($from, $toB),
        );
        $this->assertNotSame(
            $cache->rangeCacheIdentity($from, $toB),
            $cache->rangeCacheIdentity($from, $toNextBucket),
        );
    }

    public function test_different_search_terms_produce_different_identities(): void
    {
        config(['dashboard.hardware_counts_ttl_seconds' => 30]);

        $cache = app(HardwareDashboardCountsCache::class);
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::parse('2026-11-11 16:00:10', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);

        $identityA = $cache->rangeCacheIdentity($from, $to).'|ALPHA';
        $identityB = $cache->rangeCacheIdentity($from, $to).'|BETA';

        $this->assertNotSame($identityA, $identityB);
    }

    public function test_second_call_in_same_bucket_reuses_cache_without_duplicate_sql(): void
    {
        config(['dashboard.hardware_counts_ttl_seconds' => 30]);
        config(['cache.default' => 'array']);
        Cache::flush();

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $toFirst = Carbon::parse('2026-11-11 16:00:05', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $toSecond = Carbon::parse('2026-11-11 16:00:20', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);

        $cache = app(HardwareDashboardCountsCache::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = $cache->filterCounts($from, $toFirst, '');
        $coldQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        $second = $cache->filterCounts($from, $toSecond, '');
        $warmQueries = count(DB::getQueryLog());

        $this->assertSame($first, $second);
        $this->assertGreaterThan(0, $coldQueries);
        $this->assertSame(0, $warmQueries);
    }

    public function test_request_memoization_avoids_duplicate_sql_in_one_request(): void
    {
        config(['dashboard.hardware_counts_ttl_seconds' => 30]);
        config(['cache.default' => 'array']);
        Cache::flush();

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::parse('2026-11-11 16:05:00', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $cache = app(HardwareDashboardCountsCache::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $cache->filterCounts($from, $to, '');
        $afterFirst = count(DB::getQueryLog());

        DB::flushQueryLog();
        $cache->filterCounts($from, $to, '');
        $afterSecond = count(DB::getQueryLog());

        $this->assertGreaterThan(0, $afterFirst);
        $this->assertSame(0, $afterSecond);
    }

    public function test_last_known_counts_survive_a_thirty_second_cache_bucket_change(): void
    {
        config([
            'dashboard.hardware_counts_ttl_seconds' => 30,
            'dashboard.hardware_counts_last_known_ttl_seconds' => 86400,
            'cache.default' => 'array',
        ]);
        Cache::flush();

        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $writtenAt = Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($writtenAt);

        try {
            $cache = app(HardwareDashboardCountsCache::class);
            $writtenFilter = $cache->filterCounts($from, $writtenAt->copy(), '  rbp98  ');
            $writtenScope = $cache->scopeCounts($from, $writtenAt->copy());

            Carbon::setTestNow($writtenAt->copy()->addSeconds(120));

            $cached = app(HardwareDashboardCountsCache::class)->cachedTabCounts(
                $from,
                Carbon::now('Asia/Kolkata'),
                'rbp98',
            );

            $this->assertNotNull($cached);
            $this->assertSame($writtenFilter, $cached['filter_counts']);
            $this->assertSame([
                'active' => $writtenScope['active'],
                'shipped' => $writtenScope['shipped'],
            ], $cached['scope_counts']);

            $html = view('dashboard.partials.hardware-workspace-nav', [
                'hardwareWorkspace' => [
                    'scope' => 'active',
                    'filter' => 'needs_action',
                    'search' => 'rbp98',
                    'shiprocket_balance_pending' => false,
                    'counts_pending' => false,
                    'filter_counts' => $cached['filter_counts'],
                    'scope_counts' => $cached['scope_counts'],
                ],
            ])->render();

            $needsAction = (int) $cached['filter_counts']['needs_action'];
            $active = (int) $cached['scope_counts']['active'];

            $this->assertMatchesRegularExpression(
                '/data-hardware-filter-count="needs_action"[^>]*>\('.$needsAction.'\)/',
                $html,
            );
            $this->assertMatchesRegularExpression(
                '/data-hardware-scope-count="active"[^>]*>\('.$active.'\)/',
                $html,
            );
            $this->assertDoesNotMatchRegularExpression(
                '/data-hardware-count-key="needs_action"[^>]*>…/',
                $html,
            );
            $this->assertDoesNotMatchRegularExpression(
                '/data-hardware-count-key="active"[^>]*>…/',
                $html,
            );
        } finally {
            Carbon::setTestNow();
        }
    }
}
