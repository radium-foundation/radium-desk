<?php

namespace Tests\Feature\Pos;

use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventoryUserBranch;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosSaleDetailUiPolishTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private InventoryBranch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
        config([
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
        ]);

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
        InventoryUserBranch::query()->create([
            'user_id' => $this->seller->id,
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_sale_detail_renders_compact_icon_driven_chrome_and_preserves_hooks(): void
    {
        $sale = $this->completeQuantitySale();

        $html = $this->actingAs($this->seller)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('pos-sale-detail-page', false)
            ->assertSee($sale->sale_no, false)
            ->assertSee('Internal receipt '.$sale->invoice_number, false)
            ->assertSee('Buyer for this sale', false)
            ->assertSee('Totals', false)
            ->assertSee('Cancel / return', false)
            ->assertSee('id="cancel-reason"', false)
            ->assertSee('id="return-reason"', false)
            ->assertSee('Cancel sale', false)
            ->assertSee('Return sale', false)
            ->assertSee('data-once-submit', false)
            ->assertSee('id="pos-shiprocket-modal"', false)
            ->assertSee('Ship via Shiprocket', false)
            ->assertSee(route('pos.sales.invoice', $sale), false)
            ->getContent();

        $body = strstr($html, '<body') ?: $html;
        $navPos = strpos($body, 'commerce-workspace-nav');
        $titlePos = strpos($body, 'class="pos-sale-title');
        $this->assertNotFalse($navPos);
        $this->assertNotFalse($titlePos);
        $this->assertLessThan($titlePos, $navPos);
    }

    public function test_multi_serial_sale_renders_compact_pill_grid_and_inline_filter(): void
    {
        $sale = $this->completeSerializedSale(12);

        $this->actingAs($this->seller)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('12 serials', false)
            ->assertSee('Filter serials...', false)
            ->assertSee('data-pos-serial-filter', false)
            ->assertSee('pos-serial-grid--bounded', false)
            ->assertSee('P2-SN-01', false)
            ->assertSee('P2-SN-12', false);
    }

    private function completeQuantitySale(): InventorySale
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'POS-P2-QTY',
            'name' => 'P2 quantity product',
            'hsn_code' => '84716050',
            'uqc' => 'NOS',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => false,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInQuantity($product, $this->branch, 5, $this->seller);

        return app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: [
                'name' => 'P2 Buyer',
                'phone' => '9000002233',
                'email' => 'p2-buyer@example.com',
            ],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
            ]],
            paymentMethod: 'Cash',
            actor: $this->seller,
            idempotencyKey: 'pos-p2-qty-sale-1',
        )->fresh(['lines', 'customer', 'branch']);
    }

    private function completeSerializedSale(int $qty): InventorySale
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'POS-P2-SER',
            'name' => 'P2 serialized product',
            'hsn_code' => '84716050',
            'uqc' => 'NOS',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $serials = [];
        for ($i = 1; $i <= $qty; $i++) {
            $serials[] = sprintf('P2-SN-%02d', $i);
        }

        app(InventoryStockService::class)->stockInSerialized($product, $this->branch, $serials, $this->seller);

        return app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: [
                'name' => 'P2 Serial Buyer',
                'phone' => '9000002234',
            ],
            lines: [[
                'product_id' => $product->id,
                'qty' => $qty,
                'serials' => $serials,
            ]],
            paymentMethod: 'Cash',
            actor: $this->seller,
            idempotencyKey: 'pos-p2-serial-sale-1',
        )->fresh(['lines.serials', 'customer', 'branch']);
    }
}
