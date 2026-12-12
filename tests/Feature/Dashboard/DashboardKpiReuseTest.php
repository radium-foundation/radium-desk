<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Services\Dashboard\DashboardLastCapturedKpiStore;
use App\Services\DashboardService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DashboardKpiReuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_capture_persists_whatsapp_and_hardware_stuck_kpis(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $store = app(DashboardLastCapturedKpiStore::class);
        $store->capture($admin, [
            'open_cases' => 1,
            'overdue_cases' => 0,
            'waiting_cases' => 0,
            'whatsapp_inbox_widget' => [
                'needs_attention' => 2,
                'title' => 'WhatsApp',
                'severity' => 'amber',
                'url' => '/whatsapp-cloud/inbox',
            ],
            'hardware_stuck_orders' => ['total' => 3, 'badges' => []],
            'hardware_stuck_orders_meta' => ['captured_at' => '2026-12-12T12:00:00+00:00', 'version' => 1],
        ]);

        $captured = $store->get($admin->id);

        $this->assertIsArray($captured['whatsapp_inbox_widget'] ?? null);
        $this->assertSame(2, $captured['whatsapp_inbox_widget']['needs_attention']);
        $this->assertIsArray($captured['hardware_stuck_orders'] ?? null);
        $this->assertSame(3, $captured['hardware_stuck_orders']['total']);
        $this->assertIsArray($captured['hardware_stuck_orders_meta'] ?? null);
        $this->assertSame(1, $captured['hardware_stuck_orders_meta']['version']);
    }

    public function test_fresh_hardware_shell_renders_nine_kpis_without_redundant_refresh(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $store = app(DashboardLastCapturedKpiStore::class);
        $store->capture($admin, [
            'open_cases' => 7,
            'overdue_cases' => 1,
            'waiting_cases' => 2,
            'total_active_cases' => 10,
            'pending_refunds' => 0,
            'email_intake_widget' => ['needs_attention' => 0],
            'todo_widget' => ['pending' => 1, 'overdue' => 0],
            'whatsapp_inbox_widget' => [
                'needs_attention' => 4,
                'title' => 'WhatsApp',
                'severity' => 'amber',
                'url' => '/whatsapp-cloud/inbox',
            ],
            'hardware_stuck_orders' => [
                'today_total' => 5,
                'breakdown' => [],
            ],
            'hardware_stuck_orders_meta' => [
                'captured_at' => now()->toIso8601String(),
                'version' => 12,
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:30'));

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertFalse(app(DashboardService::class)->statsForHardwareShell($admin)['kpi_strip_stale']);
        $this->assertStringContainsString('data-hardware-kpi-refresh="0"', $html);
        $this->assertStringContainsString('data-whatsapp-inbox-kpi', $html);
        $this->assertStringContainsString('data-hardware-stuck-loaded="1"', $html);
        $this->assertStringNotContainsString('dashboard-kpi-strip--stale', $html);
    }

    public function test_stale_hardware_shell_requests_kpi_refresh_after_fresh_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        app(DashboardLastCapturedKpiStore::class)->capture($admin, [
            'open_cases' => 7,
            'overdue_cases' => 1,
            'waiting_cases' => 2,
            'total_active_cases' => 10,
            'pending_refunds' => 0,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:02:00'));

        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertTrue(app(DashboardService::class)->statsForHardwareShell($admin)['kpi_strip_stale']);
        $this->assertStringContainsString('data-hardware-kpi-refresh="1"', $html);
        $this->assertStringContainsString('data-kpi-stale="1"', $html);
    }

    public function test_initial_dashboard_render_reuses_fresh_snapshot_without_recapturing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $store = app(DashboardLastCapturedKpiStore::class);
        $store->capture($admin, [
            'open_cases' => 99,
            'overdue_cases' => 8,
            'waiting_cases' => 3,
            'total_active_cases' => 120,
            'pending_refunds' => 1,
            'email_intake_widget' => ['needs_attention' => 0],
            'todo_widget' => ['pending' => 2, 'overdue' => 0],
        ]);

        $capturedAtBefore = $store->get($admin->id)['captured_at'];

        $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:25'));

        $stats = app(DashboardService::class)->statsForInitialDashboardRender($admin);
        $capturedAtAfter = $store->get($admin->id)['captured_at'];

        $this->assertSame($capturedAtBefore, $capturedAtAfter);
        $this->assertSame(99, $stats['open_cases']);
        $this->assertFalse($stats['kpi_strip_stale'] ?? true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }
}