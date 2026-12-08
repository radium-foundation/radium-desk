<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentState;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareWorkspaceUpdateBroadcaster;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareDashboardFastRowsLoadMoreTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seedCatalog();
        config([
            'cache.default' => 'array',
            'dashboard.hardware_counts_ttl_seconds' => 30,
            'dashboard.hardware_needs_action_ids_ttl_seconds' => 90,
            'dashboard.hardware_workspace_broadcast_enabled' => false,
        ]);
        Cache::flush();
        Bus::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_needs_action_identifier_cache_hits_and_invalidates_on_fulfilment_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:30:00', 'Asia/Kolkata'));

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $fulfilment = $this->fulfilment('RDE-NA-CACHE', HardwareFulfilmentState::ReadyForFulfilment);

        $first = $this->needsActionRows($admin);
        $this->assertStringContainsString('RDE-NA-CACHE', (string) $first->json('rows_html'));
        $this->assertGreaterThan(0, $this->identifierPageQueries());

        DB::flushQueryLog();
        $second = $this->needsActionRows($admin);
        $this->assertStringContainsString('RDE-NA-CACHE', (string) $second->json('rows_html'));
        $this->assertSame(0, $this->identifierPageQueries());

        Carbon::setTestNow(Carbon::parse('2026-12-06 09:40:00', 'Asia/Kolkata'));
        DB::flushQueryLog();
        $this->needsActionRows($admin);
        $this->assertSame(0, $this->identifierPageQueries(), 'Expired short key should fall back to the last-known id list.');

        app(HardwareWorkspaceUpdateBroadcaster::class)->afterStateChange($fulfilment->fresh(), 'updated');

        DB::flushQueryLog();
        $third = $this->needsActionRows($admin);
        $this->assertStringContainsString('RDE-NA-CACHE', (string) $third->json('rows_html'));
        $this->assertGreaterThan(0, $this->identifierPageQueries());
    }

    public function test_shipping_and_all_active_progressive_slices_skip_full_count_when_redis_total_is_present(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:30:00', 'Asia/Kolkata'));

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->shippingFulfilment('RDE-SHIP-1', 'AWB-SHIP-1');
        $this->shippingFulfilment('RDE-SHIP-2', 'AWB-SHIP-2');
        for ($i = 1; $i <= 6; $i++) {
            $this->fulfilment(sprintf('RDE-ALL-%02d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $this->warmTabCounts();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $shipping = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'shipping',
                'hw_progressive' => '1',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
            ]))
            ->assertOk();

        $this->assertSame(0, $this->slowPageQueries());
        $this->assertGreaterThan(0, substr_count((string) $shipping->json('rows_html'), 'data-hardware-select'));
        $this->assertSame(2, (int) $shipping->json('unfiltered_total'));

        DB::flushQueryLog();
        $all = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
            ]))
            ->assertOk();

        $this->assertSame(0, $this->identifierPageQueries());
        $this->assertSame(4, substr_count((string) $all->json('rows_html'), 'data-hardware-select'));
        $this->assertGreaterThan(4, (int) $all->json('unfiltered_total'));

        DB::flushQueryLog();
        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
                'q' => 'RDE-ALL',
            ]))
            ->assertOk();
        $this->assertGreaterThan(0, $this->identifierPageQueries(), 'Non-empty search keeps the exact count and sort.');

        Cache::flush();
        DB::flushQueryLog();
        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
            ]))
            ->assertOk();
        $this->assertGreaterThan(0, $this->identifierPageQueries(), 'Missing Redis total falls back to the exact page query.');
    }

    public function test_load_more_skip_counts_slice_appends_without_empty_state(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        for ($i = 1; $i <= 12; $i++) {
            $this->fulfilment(sprintf('RDE-MORE-%02d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $first = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'hw_page' => 1,
            ]))
            ->assertOk();
        $this->assertStringNotContainsString('data-hardware-load-more', (string) $first->json('pagination_html'));

        $page = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'hw_page' => 2,
                'hw_skip_counts' => 1,
            ]))
            ->assertOk();

        $html = (string) $page->json('rows_html');
        $this->assertSame(0, substr_count($html, 'data-hardware-select'));
        $this->assertStringNotContainsString('data-hardware-empty-state', $html);
        $this->assertStringNotContainsString('dashboard-cases-empty', $html);

        $beyond = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'hw_page' => 8,
                'hw_skip_counts' => 1,
            ]))
            ->assertOk();

        $emptyHtml = (string) $beyond->json('rows_html');
        $this->assertSame(0, substr_count($emptyHtml, 'data-hardware-select'));
        $this->assertStringNotContainsString('data-hardware-empty-state', $emptyHtml);
        $this->assertStringNotContainsString('dashboard-cases-empty', $emptyHtml);
    }

    private function needsActionRows(User $admin)
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        return $this->actingAs($admin)->getJson(route('dashboard.hardware.rows', [
            'hw_filter' => 'needs_action',
        ]));
    }

    private function shippingFulfilment(string $sourceId, string $awb): void
    {
        $fulfilment = $this->fulfilment(
            $sourceId,
            HardwareFulfilmentState::AwbAssigned,
            serial: true,
            invoice: true,
            bound: true,
            awb: $awb,
            label: true,
            pickup: true,
            manifest: true,
        );
        $itemId = $fulfilment->commerceOrder?->items()->value('id');
        if ($itemId !== null) {
            $fulfilment->serials()->update(['commerce_order_item_id' => $itemId]);
        }
    }

    private function warmTabCounts(): void
    {
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $cache = app(HardwareDashboardCountsCache::class);
        $cache->filterCounts($from, $to, '');
        $cache->scopeCounts($from, $to);
    }

    private function identifierPageQueries(): int
    {
        return collect(DB::getQueryLog())
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'hardware_identifier_page'))
            ->count();
    }

    private function slowPageQueries(): int
    {
        return collect(DB::getQueryLog())
            ->filter(static function (array $query): bool {
                $sql = strtolower($query['query']);

                return str_contains($sql, 'hardware_identifier_page')
                    || str_contains($sql, 'count(*) as aggregate');
            })
            ->count();
    }
}
