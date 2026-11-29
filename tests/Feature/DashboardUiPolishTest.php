<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardUiPolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_operations_dashboard_uses_compact_search_placeholder(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('placeholder="Search..."', false)
            ->assertDontSee('Search service cases…', false)
            ->assertDontSee('dashboard-recent-customers', false)
            ->assertDontSee('Recent Customers', false);
    }

    public function test_operations_kpi_strip_uses_minimal_two_line_cards(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin);

        $activeCasesCard = view('dashboard.partials.kpi-strip-item', [
            'label' => 'Total Active Cases',
            'value' => 12,
            'icon' => 'bi-clipboard-data',
            'color' => 'info',
            'href' => route('dashboard', ['workspace' => 'active_cases']),
            'metric' => 'active_cases',
            'viewOnlyRefresh' => true,
        ])->render();

        $this->assertStringContainsString('data-dashboard-metric-refresh="active_cases"', $activeCasesCard);
        $this->assertStringContainsString('dashboard-kpi-updated visually-hidden', $activeCasesCard);
        $this->assertStringContainsString('data-dashboard-metric-updated="active_cases"', $activeCasesCard);

        $emailCard = view('dashboard.partials.email-intake-kpi-card', [
            'widget' => [
                'title' => 'Email Intake',
                'subtitle' => 'Needs Attention',
                'needs_attention' => 2,
                'severity' => 'warning',
                'url' => route('admin.incoming-emails.index'),
                'hover' => [
                    'needs_attention' => [['label' => 'Unknown', 'count' => 2]],
                    'ignored' => [],
                ],
            ],
        ])->render();

        $this->assertStringNotContainsString('dashboard-email-intake-kpi__subtitle', $emailCard);
        $this->assertStringContainsString('dashboard-email-intake-kpi__hover-title', $emailCard);

        $dashboardHtml = (string) $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('dashboard-todo-kpi__subtitle', $dashboardHtml);
    }

    public function test_hardware_stuck_kpi_hides_visible_updated_subtitle_in_partial(): void
    {
        $partial = view('dashboard.partials.admin-hardware-stuck-card', [
            'summary' => [
                'needs_action_total' => 3,
                'breakdown' => [],
            ],
            'stuckMeta' => [
                'captured_at' => time(),
                'version' => 1,
                'stale' => false,
            ],
        ])->render();

        $this->assertStringContainsString('data-hardware-stuck-updated', $partial);
        $this->assertStringContainsString('dashboard-kpi-updated visually-hidden', $partial);
        $this->assertStringContainsString('Hardware Stuck Orders', $partial);
    }
}
