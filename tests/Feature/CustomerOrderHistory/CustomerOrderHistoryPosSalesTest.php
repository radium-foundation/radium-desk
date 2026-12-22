<?php

namespace Tests\Feature\CustomerOrderHistory;

use App\Enums\InventorySaleStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\CustomerOrderHistory\CustomerOrderHistoryService;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOrderHistoryPosSalesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
    }

    public function test_history_includes_matching_pos_sale_with_serial_payment_and_awb(): void
    {
        $phone = '9777788888';
        $email = 'pos-history@example.test';

        $seller = User::factory()->create(['is_active' => true]);
        $seller->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);

        InventoryCustomer::query()->create([
            'name' => 'POS History Buyer',
            'phone' => $phone,
            'email' => $email,
        ]);

        $product = InventoryProduct::query()->create([
            'sku' => 'POS-HIST',
            'name' => 'History SKU',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInSerialized($product, $branch, ['SN-HIST-1'], $seller);

        $sale = app(PosSaleService::class)->completeSale(
            branch: $branch,
            customer: ['name' => 'POS History Buyer', 'phone' => $phone, 'email' => $email],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-HIST-1'],
            ]],
            paymentMethod: 'CASH',
            actor: $seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
            walletAmount: 0,
        );

        Shipment::query()->create([
            'shipment_no' => 'POS-SR-'.$sale->sale_no,
            'inventory_sale_id' => $sale->id,
            'provider' => 'fake',
            'status' => \App\Enums\ShipmentStatus::AwbAssigned,
            'awb' => 'TESTAWB123',
            'courier_name' => 'Fake Courier',
            'idempotency_key' => 'pos:shiprocket:create:'.$sale->id,
            'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        $history = app(CustomerOrderHistoryService::class)->historyForContext(
            phone: $phone,
            email: $email,
        );

        $this->assertTrue($history['resolved']);
        $posRow = collect($history['orders'])->firstWhere('kind', 'pos');
        $this->assertNotNull($posRow);
        $this->assertSame($sale->sale_no, $posRow['order_id']);
        $this->assertSame('SN-HIST-1', $posRow['serial_number']);
        $this->assertStringContainsString('Fake Courier', $posRow['shipping_status']);
        $this->assertStringContainsString('TESTAWB123', $posRow['shipping_status']);

        Order::query()->create([
            'order_id' => 'RD900011',
            'customer_phone' => '9000000000',
            'customer_email' => 'other@example.test',
            'customer_name' => 'Other',
            'status' => 'active',
            'created_by' => $seller->id,
        ]);

        $foreign = app(CustomerOrderHistoryService::class)->historyForContext(phone: $phone);
        foreach ($foreign['orders'] as $row) {
            if (($row['kind'] ?? null) === 'pos') {
                $this->assertSame($sale->sale_no, $row['order_id']);
            }
        }
    }

    public function test_pos_only_customer_resolves_without_desk_orders(): void
    {
        InventoryCustomer::query()->create([
            'name' => 'POS Only',
            'phone' => '9666655555',
            'email' => 'pos-only@example.test',
        ]);

        $history = app(CustomerOrderHistoryService::class)->historyForContext(
            phone: '9666655555',
        );

        $this->assertTrue($history['resolved']);
        $this->assertSame([], $history['orders']);
    }
}