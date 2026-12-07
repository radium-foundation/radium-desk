<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardRefreshingPillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
    }

    public function test_refreshing_pill_sits_inline_beside_the_dashboard_title(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $html = $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertMatchesRegularExpression(
            '/<div class="dashboard-header__title-row">\s*<h1[^>]*>Dashboard<\/h1>\s*<div class="dashboard-refresh-indicator" data-dashboard-refresh-indicator hidden>/',
            $html,
        );
        $this->assertStringContainsString('Refreshing', $html);

        $css = file_get_contents(base_path('resources/css/app.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('.dashboard-header__title-row', $css);
        $this->assertStringContainsString('.dashboard-refresh-indicator[hidden]', $css);
        $this->assertStringContainsString('display: inline-flex !important', $css);
        $this->assertStringContainsString('visibility: hidden', $css);
    }
}
