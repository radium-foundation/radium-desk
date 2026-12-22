<?php

namespace Tests\Feature\Pos;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\InventorySaleStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventoryUserBranch;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Services\Pos\PosSaleShiprocketDispatchService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\Feature\Shipping\Support\FakeShiprocketGateway;
use Tests\TestCase;

class PosSaleShiprocketDispatchTest extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    private FakeShiprocketGateway $gateway;

    private User $seller;

    private InventoryBranch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
        $this->disableRequestForgeryProtection();

        $this->gateway = new FakeShiprocketGateway;
        $this->app->instance(ShiprocketGateway::class, $this->gateway);

        config([
            'shipping.pickup_locations.delhi' => 'RADDELHI',
            'shipping.pickup_postcodes.delhi' => '110019',
            'shipping.preferred_courier_ids' => ['12'],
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

    public function test_dispatch_creates_shipment_awb_and_blocks_duplicate(): void
    {
        $sale = $this->seedCompletedSale();

        $this->actingAs($this->seller)
            ->post(route('pos.sales.shiprocket.dispatch', $sale), [
                'shipping_address' => '12 Courier Lane',
                'shipping_city' => 'Gurgaon',
                'shipping_state' => 'Haryana',
                'shipping_pincode' => '122001',
                'shipping_phone' => '9811122233',
            ])
            ->assertRedirect(route('pos.sales.show', $sale));

        $sale->refresh();
        $shipment = $sale->shiprocketShipment;
        $this->assertInstanceOf(Shipment::class, $shipment);
        $this->assertNotNull($shipment->awb);
        $this->assertNotNull($shipment->label_url);
        $this->assertSame($sale->id, $shipment->inventory_sale_id);

        $this->actingAs($this->seller)
            ->post(route('pos.sales.shiprocket.dispatch', $sale))
            ->assertSessionHasErrors('shipping');
    }

    public function test_dispatch_validates_missing_pincode(): void
    {
        $sale = $this->seedCompletedSale();

        $this->actingAs($this->seller)
            ->post(route('pos.sales.shiprocket.dispatch', $sale), [
                'shipping_address' => '12 Courier Lane',
                'shipping_city' => 'Gurgaon',
                'shipping_state' => 'Haryana',
                'shipping_pincode' => '',
            ])
            ->assertSessionHasErrors('shipping_pincode');

        $this->assertNull($sale->fresh()->shiprocketShipment);
    }

    public function test_service_dispatch_persists_tracking_refresh(): void
    {
        $sale = $this->seedCompletedSale();

        app(PosSaleShiprocketDispatchService::class)->dispatch($sale, $this->seller, [
            'shipping_address' => 'Warehouse Road',
            'shipping_city' => 'Delhi',
            'shipping_state' => 'Delhi',
            'shipping_pincode' => '110019',
            'shipping_phone' => '9811122233',
        ]);

        $refreshed = app(PosSaleShiprocketDispatchService::class)->refreshTracking($sale->fresh());
        $this->assertNotNull($refreshed->provider_tracked_at);
    }

    private function seedCompletedSale(): InventorySale
    {
        InventoryCustomer::query()->create([
            'name' => 'Ship Buyer',
            'phone' => '9811122233',
            'email' => 'ship@example.test',
        ]);

        $product = InventoryProduct::query()->create([
            'sku' => 'SHIP-SKU',
            'name' => 'Shippable gadget',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInSerialized($product, $this->branch, ['SN-SHIP-1'], $this->seller);

        $sale = app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: [
                'name' => 'Ship Buyer',
                'phone' => '9811122233',
                'email' => 'ship@example.test',
                'billing_address' => 'Billing lane',
                'billing_city' => 'Delhi',
                'billing_state' => 'Delhi',
                'billing_pincode' => '110019',
            ],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-SHIP-1'],
            ]],
            paymentMethod: 'CASH',
            actor: $this->seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
        );

        $this->assertSame(InventorySaleStatus::Completed, $sale->status);

        return $sale;
    }
}