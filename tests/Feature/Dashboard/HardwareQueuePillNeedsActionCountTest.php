<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Services\DashboardPersonalizationService;
use App\Services\DashboardService;
use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HardwareQueuePillNeedsActionCountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', HardwareFulfilmentEligibility::CUTOFF_TIMEZONE));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_hardware_queue_pill_uses_cached_needs_action_on_render_and_live_refresh(): void
    {
        Cache::flush();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $cache = app(HardwareDashboardCountsCache::class);
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        Cache::put($cache->filterCountsCacheKey($from, $to, ''), [
            'needs_action' => 7,
            'all' => 1731,
            'shipping' => 3,
            'completed' => 2,
            'review' => 1,
        ], 600);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'action_required']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-dashboard-case-filter-count="hardware">(7)', $html);
        $this->assertStringNotContainsString('data-dashboard-case-filter-count="hardware">(1731)', $html);
        $this->assertStringContainsString('data-dashboard-case-filter-count="action_required"', $html);

        $this->actingAs($admin)
            ->getJson(route('dashboard.live', ['workspace' => 'action_required']))
            ->assertOk()
            ->assertJsonPath('service_case_filter_counts.hardware', 7)
            ->assertJsonStructure(['service_case_filter_counts' => ['action_required']]);

        $reverb = app(DashboardService::class)->liveReverbMetricsFor($admin->fresh());
        $this->assertSame(
            7,
            $reverb['service_case_filter_count_variants'][DashboardPersonalizationService::SCOPE_OPERATIONS]['hardware'],
        );

        $workspace = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();
        foreach (['needs_action', 'shipping', 'completed', 'review'] as $filter) {
            $this->assertStringContainsString('data-hardware-filter-count="'.$filter.'"', $workspace);
        }
        $this->assertStringContainsString('data-hardware-scope-count="active"', $workspace);
        $this->assertStringContainsString('>All<', $workspace);
    }
}
