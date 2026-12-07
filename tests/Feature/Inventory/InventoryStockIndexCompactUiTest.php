<?php

namespace Tests\Feature\Inventory;

use App\Http\Controllers\Inventory\StockController;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventoryProductPackaging;
use App\Models\InventoryProductVariant;
use App\Models\InventoryStockBalance;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryStockIndexCompactUiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private InventoryBranch $delhi;

    private InventoryBranch $mumbai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->delhi = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi',
            'is_active' => true,
        ]);
        $this->mumbai = InventoryBranch::query()->create([
            'code' => 'MUMBAI',
            'name' => 'Mumbai',
            'is_active' => true,
        ]);
    }

    public function test_stock_page_summarizes_filters_and_compacts_the_pack_column(): void
    {
        $mfs = $this->product('RBMFS110L1', 'Mantra MFS110 L1');
        $otg = $this->product('OTG-1M', 'OTG Cable');
        $paper = $this->product('PAPER', 'Bulk Paper');
        $mumbaiOnly = $this->product('MUM-1', 'Mumbai Scanner');
        $parent = $this->product('CASE-PARENT', 'Device Case');
        $variant = InventoryProductVariant::query()->create([
            'product_id' => $parent->id,
            'sku' => 'VAR-GOLD',
            'name' => 'Gold finish',
            'is_active' => true,
        ]);

        $this->balance($mfs, $this->delhi, 5, 2);
        $this->balance($otg, $this->delhi, 0, 4);
        $this->balance($paper, $this->delhi, 40, 0);
        $this->balance($mumbaiOnly, $this->mumbai, 8, 1);
        $this->balance($parent, $this->delhi, 12, 0, $variant->id);

        InventoryProductPackaging::query()->create([
            'inventory_product_id' => $mfs->id,
            'gross_weight' => '0.240',
            'length' => '14.00',
            'breadth' => '9.00',
            'height' => '7.00',
            'weight_unit' => 'kg',
            'dimension_unit' => 'cm',
            'verified_by_user_id' => $this->admin->id,
            'verified_at' => now(),
        ]);

        $html = $this->actingAs($this->admin)
            ->get(route('inventory.stock.index'))
            ->assertOk()
            ->assertSee('Total SKUs')
            ->assertSee('Total Available')
            ->assertSee('Reserved')
            ->assertSee('Low Stock')
            ->assertSee('Search SKU or product name')
            ->assertSee('0.24 kg · 14×9×7 cm')
            ->assertSee('bg-success-subtle', false)
            ->assertSee('Not verified')
            ->assertDontSee('Gross weight')
            ->assertDontSee('L × B × H')
            ->assertDontSee('All products')
            ->getContent();

        $this->assertSame('5', $this->summaryValue($html, 'sku_count'));
        $this->assertSame('65', $this->summaryValue($html, 'available_total'));
        $this->assertSame('7', $this->summaryValue($html, 'reserved_total'));
        $this->assertSame('2', $this->summaryValue($html, 'low_stock_count'));
        $this->assertMatchesRegularExpression(
            '/<td class="text-end text-danger fw-semibold" style="font-variant-numeric: tabular-nums;">0<\/td>/',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/<td class="text-end text-warning-emphasis fw-semibold" style="font-variant-numeric: tabular-nums;">5<\/td>/',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/<td class="text-end" style="font-variant-numeric: tabular-nums;">40<\/td>/',
            $html,
        );
        $this->assertSame(StockController::LOW_STOCK_AT_MOST, 10);

        $delhi = $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['branch_id' => $this->delhi->id]))
            ->assertOk()
            ->assertDontSee('Mumbai Scanner')
            ->getContent();

        $this->assertSame('4', $this->summaryValue($delhi, 'sku_count'));
        $this->assertSame('57', $this->summaryValue($delhi, 'available_total'));
        $this->assertSame('6', $this->summaryValue($delhi, 'reserved_total'));
        $this->assertSame('1', $this->summaryValue($delhi, 'low_stock_count'));

        $search = $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['q' => 'mfs110']))
            ->assertOk()
            ->assertSee('Mantra MFS110 L1')
            ->assertDontSee('OTG Cable')
            ->assertDontSee('Bulk Paper')
            ->assertDontSee('Gold finish')
            ->getContent();

        $this->assertSame('1', $this->summaryValue($search, 'sku_count'));
        $this->assertSame('5', $this->summaryValue($search, 'available_total'));
        $this->assertSame('2', $this->summaryValue($search, 'reserved_total'));
        $this->assertSame('1', $this->summaryValue($search, 'low_stock_count'));

        $variantSearch = $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['q' => 'VAR-GOLD']))
            ->assertOk()
            ->assertSee('Gold finish')
            ->assertDontSee('Mantra MFS110 L1')
            ->getContent();

        $this->assertSame('1', $this->summaryValue($variantSearch, 'sku_count'));
        $this->assertSame('12', $this->summaryValue($variantSearch, 'available_total'));
    }

    private function summaryValue(string $html, string $key): string
    {
        $this->assertSame(
            1,
            preg_match(
                '/data-stock-summary="'.preg_quote($key, '/').'"[\s\S]*?fs-4 fw-semibold"[^>]*>\s*([^<]+)\s*</',
                $html,
                $matches,
            ),
        );

        return trim($matches[1]);
    }

    private function product(string $sku, string $name): InventoryProduct
    {
        return InventoryProduct::query()->create([
            'sku' => $sku,
            'name' => $name,
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => false,
            'is_active' => true,
        ]);
    }

    private function balance(
        InventoryProduct $product,
        InventoryBranch $branch,
        int $available,
        int $reserved,
        ?int $variantId = null,
    ): void {
        InventoryStockBalance::query()->create([
            'balance_key' => InventoryStockBalance::keyFor($product->id, $variantId, $branch->id),
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'branch_id' => $branch->id,
            'available_qty' => $available,
            'reserved_qty' => $reserved,
        ]);
    }
}
