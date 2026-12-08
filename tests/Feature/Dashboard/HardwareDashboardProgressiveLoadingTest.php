<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentState;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareDashboardProgressiveLoadingTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_shell_uses_compact_skeleton_row_count(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $html = $this->actingAs($admin)
            ->followingRedirects()
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-hardware-progressive="0"', $html);
        $this->assertStringContainsString('data-hardware-per-page="25"', $html);
        $this->assertStringContainsString('data-hardware-per-page-option="25"', $html);
        $this->assertStringContainsString('data-hardware-per-page-option="50"', $html);
        $this->assertStringContainsString('data-hardware-per-page-option="100"', $html);
        $this->assertStringNotContainsString('data-hardware-load-more', $html);
        $this->assertStringContainsString('data-hardware-initial-per-page="10"', $html);
        $this->assertMatchesRegularExpression(
            '/id="dashboard-hardware-workspace"[^>]*data-hardware-initial-per-page="10"/',
            $html,
        );
        if (preg_match('/id="dashboard-hardware-workspace"[\s\S]*?(?=<div class="dashboard-hardware-page-loading")/', $html, $workspaceSection) === 1) {
            $this->assertSame(
                10,
                substr_count($workspaceSection[0], 'dashboard-hardware-skeleton-row'),
                'Expected compact skeleton rows on deferred shell',
            );
        }
    }

    public function test_progressive_first_page_returns_ten_rows(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        for ($i = 1; $i <= 30; $i++) {
            $this->fulfilment(sprintf('RDE982%03d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
            ]))
            ->assertOk();

        $this->assertSame(25, substr_count((string) $response->json('rows_html'), 'data-hardware-select'));
        $this->assertSame(25, (int) $response->json('inspected_fulfilment_count'));
        $this->assertSame(30, (int) $response->json('unfiltered_total'));
        $this->assertSame(25, (int) $response->json('per_page'));
        $this->assertSame(2, (int) $response->json('last_page'));
        $this->assertStringNotContainsString('data-hardware-load-more', (string) $response->json('pagination_html'));
        $this->assertStringContainsString('data-hardware-pagination-link', (string) $response->json('pagination_html'));
    }

    public function test_progressive_second_page_returns_next_batch(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        for ($i = 1; $i <= 30; $i++) {
            $this->fulfilment(sprintf('RDE983%03d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => 50,
                'hw_page' => 1,
            ]))
            ->assertOk();

        $this->assertSame(30, substr_count((string) $response->json('rows_html'), 'data-hardware-select'));
        $this->assertSame(30, (int) $response->json('inspected_fulfilment_count'));
        $this->assertSame(50, (int) $response->json('per_page'));
        $this->assertSame(1, (int) $response->json('page'));
        $this->assertSame(1, (int) $response->json('last_page'));
        $this->assertStringNotContainsString('data-hardware-pagination-link', (string) $response->json('pagination_html'));
    }

    public function test_progressive_empty_results(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'q' => 'DOES-NOT-EXIST-SEARCH-TERM',
                'hw_progressive' => '1',
            ]))
            ->assertOk();

        $this->assertSame(0, (int) $response->json('unfiltered_total'));
        $this->assertSame(0, (int) $response->json('inspected_fulfilment_count'));
        $this->assertStringNotContainsString('data-hardware-pagination-link', (string) $response->json('pagination_html'));
    }

    public function test_progressive_search_combined_with_pagination_page_one(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->seedCatalog();

        for ($i = 1; $i <= 12; $i++) {
            $this->fulfilment(sprintf('RDE984%03d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_progressive' => '1',
                'q' => 'RDE984',
            ]))
            ->assertOk();

        $this->assertSame(12, (int) $response->json('inspected_fulfilment_count'));
        $this->assertSame(12, (int) $response->json('unfiltered_total'));
        $this->assertSame(1, (int) $response->json('last_page'));
        $this->assertStringNotContainsString('data-hardware-load-more', (string) $response->json('pagination_html'));
        $this->assertStringNotContainsString('data-hardware-pagination-link', (string) $response->json('pagination_html'));
    }

    public function test_hardware_rows_endpoint_denied_without_permission(): void
    {
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->syncPermissions(['incidents.view']);

        $this->actingAs($viewer)
            ->getJson(route('dashboard.hardware.rows', ['hw_progressive' => '1']))
            ->assertForbidden();
    }
}
