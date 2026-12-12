<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Services\Dashboard\DashboardLastCapturedKpiStore;
use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DashboardLastCapturedKpiSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_hardware_shell_renders_last_captured_kpis_instead_of_dashes(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        app(DashboardLastCapturedKpiStore::class)->capture($admin, [
            'open_cases' => 42,
            'overdue_cases' => 3,
            'waiting_cases' => 4,
            'total_active_cases' => 50,
            'pending_refunds' => 2,
            'todo_widget' => ['pending' => 6, 'overdue' => 0],
        ]);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/data-kpi-snapshot-key="open_cases"[\s\S]{0,120}42/', $html);
        $this->assertStringNotContainsString('dashboard-kpi-value--pending', $html);
        $this->assertStringNotContainsString('data-kpi-stale="1"', $html);
        $this->assertStringContainsString('data-hardware-kpi-refresh="0"', $html);
    }

    public function test_hardware_shell_keeps_dashes_when_no_snapshot_exists(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('dashboard-kpi-value--pending', $html);
        $this->assertStringContainsString('data-hardware-count-pending="1"', $html);
    }

    public function test_hardware_shell_hydrates_last_captured_tab_counts(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $timezone = HardwareFulfilmentEligibility::CUTOFF_TIMEZONE;
        Carbon::setTestNow(Carbon::parse('2026-12-04 16:20:00', $timezone));
        $counts = app(HardwareDashboardCountsCache::class);
        $from = HardwareFulfilmentEligibility::cutoffInstant();
        $to = Carbon::now($timezone);
        $identity = $counts->rangeCacheIdentity($from, $to);
        Cache::put($counts->filterCountsCacheKey($from, $to, ''), [
            'needs_action' => 4,
            'ready_for_pickup' => 1,
            'shipping' => 2,
            'completed' => 3,
        ], 60);
        Cache::put('hardware.dashboard.scope_counts.'.sha1($identity), [
            'active' => 9,
            'shipped' => 3,
        ], 60);

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/data-hardware-filter-count="needs_action" data-hardware-count-key="needs_action">\(4\)/', $html);
        $this->assertMatchesRegularExpression('/data-hardware-scope-count="active" data-hardware-count-key="active">\(9\)/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-hardware-count-key="needs_action"[^>]*data-hardware-count-pending="1"/', $html);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }
}
