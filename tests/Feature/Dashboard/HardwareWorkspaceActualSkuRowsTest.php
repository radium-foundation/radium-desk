<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentState;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareWorkspaceActualSkuRowsTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seedCatalog();
    }

    public function test_needs_action_rows_show_mapped_inventory_sku_and_hide_empty_state(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $mapped = $this->fulfilment('RDE-SKU-MAP', HardwareFulfilmentState::ReadyForFulfilment);
        $mapped->commerceOrder->items()->first()?->forceFill([
            'sku' => '946',
            'catalog_sku' => '946',
        ])->save();

        $catalogOnly = $this->fulfilment('RDE-SKU-CAT', HardwareFulfilmentState::ReadyForFulfilment, mapped: false);
        $catalogOnly->commerceOrder->items()->first()?->forceFill([
            'sku' => '1409',
            'catalog_sku' => 'PMTMFSCCBL',
            'model_id' => 1409,
            'description' => 'Mantra MFS110 Type-C',
        ])->save();

        $html = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
            ]))
            ->assertOk()
            ->json('rows_html');

        $this->assertMatchesRegularExpression(
            '/class="dashboard-hardware-product-sku"[^>]*>\s*RBMFS110L1\s*</',
            $html,
        );
        $this->assertStringContainsString('title="SKU RBMFS110L1 · Model 946"', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/class="dashboard-hardware-product-sku"[^>]*>\s*946\s*</',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/class="dashboard-hardware-product-sku"[^>]*>\s*PMTMFSCCBL\s*</',
            $html,
        );
        $this->assertStringNotContainsString('No hardware orders in this queue.', $html);
    }

    public function test_empty_needs_action_queue_shows_the_empty_state(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $html = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
            ]))
            ->assertOk()
            ->json('rows_html');

        $this->assertStringContainsString('No hardware orders in this queue.', $html);
        $this->assertStringNotContainsString('data-hardware-order', $html);
    }

    public function test_one_visible_row_and_continuation_chunk_omit_the_empty_state(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->fulfilment('RDE-SKU-ONE', HardwareFulfilmentState::ReadyForFulfilment);

        $page = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
            ]))
            ->assertOk()
            ->json('rows_html');
        $continuation = (string) $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
                'hw_progressive' => '1',
                'hw_chunk_offset' => 4,
                'hw_chunk_limit' => 4,
                'hw_skip_counts' => 1,
            ]))
            ->assertOk()
            ->json('rows_html');

        $this->assertSame(1, substr_count($page, 'data-hardware-order='));
        $this->assertStringNotContainsString('No hardware orders in this queue.', $page);
        $this->assertStringNotContainsString('No hardware orders in this queue.', $continuation);
        $this->assertStringNotContainsString('data-hardware-empty-state', $continuation);
    }
}
