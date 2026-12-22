<?php

namespace Tests\Feature\Notifications;

use App\Enums\InventoryMovementType;
use App\Models\InventoryBranch;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\User;
use App\Notifications\OperationalAcplNotification;
use App\Notifications\OperationalLowStockNotification;
use App\Services\Inventory\InventoryLowStockThresholdService;
use App\Services\Notifications\OperationalAlertHooks;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DynamicLowStockDelhiAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'operational_role_alerts.low_stock_branch_codes' => ['DELHI-RETAIL'],
            'operational_role_alerts.low_stock_cover_days' => 7,
            'operational_role_alerts.low_stock_lookback_days' => 30,
        ]);

        $this->seed(RolePermissionSeeder::class);
        Cache::flush();
    }

    public function test_non_delhi_branch_does_not_alert_at_one_or_zero(): void
    {
        $admin = $this->admin();
        $product = $this->product('MUM-FAST');
        $mumbai = $this->branch('MUMBAI', 'Mumbai');
        $this->sale($product, $mumbai, -90, now()->subDay());

        $hooks = app(OperationalAlertHooks::class);
        $hooks->lowStockAfterDeduction($product, $mumbai, 1);
        $hooks->lowStockAfterDeduction($product, $mumbai, 0);

        $this->assertSame(0, $admin->notifications()->where('type', OperationalLowStockNotification::class)->count());
        $decision = app(InventoryLowStockThresholdService::class)->resolve($product, $mumbai);
        $this->assertFalse($decision['eligible']);
    }

    public function test_delhi_fast_mover_uses_seven_day_cover_and_ignores_non_sale_movements(): void
    {
        $admin = $this->admin();
        $product = $this->product('DL-FAST');
        $delhi = $this->branch('DELHI-RETAIL', 'Delhi Retail');

        $this->sale($product, $delhi, -90, now()->subDays(2));
        $this->sale($product, $delhi, -40, now()->subDays(45));
        $this->movement($product, $delhi, InventoryMovementType::TransferOut, -50, now()->subDay());
        $this->movement($product, $delhi, InventoryMovementType::StockIn, 100, now()->subDay());
        $this->movement($product, $delhi, InventoryMovementType::SaleCancel, 90, now()->subDay());

        $decision = app(InventoryLowStockThresholdService::class)->resolve($product, $delhi);
        $this->assertTrue($decision['eligible']);
        $this->assertSame('velocity', $decision['source']);
        $this->assertSame(90, $decision['outflow_qty']);
        $this->assertSame(21, $decision['threshold']);

        $hooks = app(OperationalAlertHooks::class);
        $hooks->lowStockAfterDeduction($product, $delhi, 25);
        $this->assertSame(0, $this->lowStockCount($admin));

        $hooks->lowStockAfterDeduction($product, $delhi, 20);

        $this->assertSame(1, $this->lowStockCount($admin));
        $this->assertSame('Delhi has 20 left (7-day cover: 21).', $this->lowStockMessage($admin));
    }

    public function test_delhi_zero_sales_sku_alerts_only_when_out_of_stock(): void
    {
        $admin = $this->admin();
        $product = $this->product('DL-NICHE');
        $delhi = $this->branch('DELHI-RETAIL', 'Delhi');

        $decision = app(InventoryLowStockThresholdService::class)->resolve($product, $delhi);
        $this->assertSame('out_of_stock_only', $decision['source']);
        $this->assertSame(0, $decision['threshold']);

        $hooks = app(OperationalAlertHooks::class);
        $hooks->lowStockAfterDeduction($product, $delhi, 2);
        $this->assertSame(0, $this->lowStockCount($admin));

        $hooks->lowStockAfterDeduction($product, $delhi, 0);
        $this->assertSame(1, $this->lowStockCount($admin));
        $this->assertSame('Delhi is out of stock (0 left).', $this->lowStockMessage($admin));
    }

    public function test_manual_reorder_level_overrides_velocity(): void
    {
        $admin = $this->admin();
        $product = $this->product('DL-MANUAL', 8);
        $delhi = $this->branch('DELHI-RETAIL', 'Delhi');
        $this->sale($product, $delhi, -90, now()->subDay());

        $decision = app(InventoryLowStockThresholdService::class)->resolve($product, $delhi);
        $this->assertSame('manual', $decision['source']);
        $this->assertSame(8, $decision['threshold']);

        $hooks = app(OperationalAlertHooks::class);
        $hooks->lowStockAfterDeduction($product, $delhi, 20);
        $this->assertSame(0, $this->lowStockCount($admin));

        $hooks->lowStockAfterDeduction($product, $delhi, 8);
        $this->assertSame(1, $this->lowStockCount($admin));
        $this->assertSame('Delhi has 8 left (reorder level 8).', $this->lowStockMessage($admin));
    }

    public function test_display_name_is_delhi_while_code_stays_delhi_retail(): void
    {
        $branch = new InventoryBranch([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
        ]);

        $this->assertSame('Delhi', $branch->displayName());
        $this->assertSame('Delhi', $branch->codeLabel());
        $this->assertSame('DELHI-RETAIL', $branch->code);

        $other = new InventoryBranch([
            'code' => 'MUMBAI',
            'name' => 'Mumbai Warehouse',
        ]);
        $this->assertSame('Mumbai Warehouse', $other->displayName());
        $this->assertSame('MUMBAI', $other->codeLabel());
        $this->assertSame('MUMBAI — Mumbai Warehouse', $other->codeAndNameLabel());
    }

    public function test_migration_renames_delhi_branch_without_changing_code_and_adds_reorder_level(): void
    {
        $branch = $this->branch('DELHI-RETAIL', 'Delhi Retail');
        $this->assertTrue(Schema::hasColumn('inventory_products', 'reorder_level'));

        $migration = require database_path('migrations/2026_12_15_210000_add_inventory_product_reorder_level_and_rename_delhi_branch.php');
        $migration->up();

        $branch->refresh();
        $this->assertSame('DELHI-RETAIL', $branch->code);
        $this->assertSame('Delhi', $branch->name);

        $product = $this->product('DL-LEVEL');
        $this->assertNull($product->reorder_level);
    }

    public function test_product_form_persists_nullable_reorder_level(): void
    {
        $admin = $this->admin();
        $product = $this->product('DL-FORM');

        $this->actingAs($admin)
            ->put(route('inventory.products.update', $product), [
                'sku' => $product->sku,
                'name' => $product->name,
                'gst_percentage' => 18,
                'unit_price' => 1000,
                'reorder_level' => 21,
                'is_serialized' => 1,
                'is_active' => 1,
            ])
            ->assertRedirect(route('inventory.products.edit', $product));

        $this->assertSame(21, $product->fresh()->reorder_level);

        $this->actingAs($admin)
            ->put(route('inventory.products.update', $product), [
                'sku' => $product->sku,
                'name' => $product->name,
                'gst_percentage' => 18,
                'unit_price' => 1000,
                'reorder_level' => '',
                'is_serialized' => 1,
                'is_active' => 1,
            ])
            ->assertRedirect(route('inventory.products.edit', $product));

        $this->assertNull($product->fresh()->reorder_level);
    }

    public function test_acpl_toast_open_link_is_not_the_wallet_json_endpoint(): void
    {
        $admin = $this->admin();
        $hooks = app(OperationalAlertHooks::class);

        $hooks->acplLowBalance(1000, 5000);
        $hooks->acplApiFailure('lookup', 'Startek ACPL lookup failed.');
        $hooks->acplApiFailure('lookup', 'Startek ACPL lookup failed.');
        $hooks->acplApiFailure('lookup', 'Startek ACPL lookup failed.');

        $urls = $admin->notifications()
            ->where('type', OperationalAcplNotification::class)
            ->get()
            ->map(fn ($notification): string => (string) ($notification->data['url'] ?? ''))
            ->all();

        $this->assertCount(2, $urls);
        foreach ($urls as $url) {
            $this->assertStringNotContainsString('/oem/startek/wallet', $url);
            $this->assertSame(route('dashboard'), $url);
        }
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user;
    }

    private function branch(string $code, string $name): InventoryBranch
    {
        return InventoryBranch::query()->create([
            'code' => $code,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    private function product(string $sku, ?int $reorderLevel = null): InventoryProduct
    {
        return InventoryProduct::query()->create([
            'sku' => $sku,
            'name' => $sku,
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_active' => true,
            'is_serialized' => true,
            'reorder_level' => $reorderLevel,
        ]);
    }

    private function sale(InventoryProduct $product, InventoryBranch $branch, int $qty, \DateTimeInterface $occurredAt): void
    {
        $this->movement($product, $branch, InventoryMovementType::Sale, $qty, $occurredAt);
    }

    private function movement(
        InventoryProduct $product,
        InventoryBranch $branch,
        InventoryMovementType $type,
        int $qty,
        \DateTimeInterface $occurredAt,
    ): void {
        InventoryMovement::query()->create([
            'occurred_at' => $occurredAt,
            'type' => $type,
            'product_id' => $product->id,
            'branch_id' => $branch->id,
            'qty' => $qty,
        ]);
    }

    private function lowStockCount(User $admin): int
    {
        return $admin->notifications()->where('type', OperationalLowStockNotification::class)->count();
    }

    private function lowStockMessage(User $admin): string
    {
        $notification = $admin->notifications()->where('type', OperationalLowStockNotification::class)->first();
        $this->assertNotNull($notification);

        return (string) ($notification->data['message'] ?? '');
    }
}
