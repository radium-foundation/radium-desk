<?php

namespace Tests\Feature\Integrations;

use App\Enums\InventorySaleStatus;
use App\Enums\InventorySerialStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventorySaleLine;
use App\Models\InventorySaleSerial;
use App\Models\InventorySerial;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorefrontCustomerPosOrdersApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-spoke-integration-token';

    private const ENDPOINT = '/api/integrations/v1/customer-pos-orders';

    private InventoryBranch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        config(['spoke_integration.tokens' => [self::TOKEN]]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        $seller = User::factory()->create(['is_active' => true]);
        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::ENDPOINT.'?phone=9811122233')->assertUnauthorized();

        $this->getJson(self::ENDPOINT.'?phone=9811122233', [
            'Authorization' => 'Bearer wrong-token',
        ])->assertUnauthorized();
    }

    public function test_missing_or_empty_phone_and_email_are_rejected(): void
    {
        $this->getJson(self::ENDPOINT, $this->authHeaders())->assertUnprocessable();

        $this->getJson(self::ENDPOINT.'?phone=&email=', $this->authHeaders())->assertUnprocessable();

        $this->getJson(self::ENDPOINT.'?phone=+++', $this->authHeaders())->assertUnprocessable();

        $this->assertSame(0, InventorySale::query()->count());
    }

    public function test_matching_customer_receives_only_completed_pos_sales_with_payload(): void
    {
        $buyerPhone = '9967771694';
        $otherPhone = '9000000001';

        $buyer = InventoryCustomer::query()->create([
            'name' => 'Mangesh Buyer',
            'phone' => $buyerPhone,
            'email' => 'mangesh@example.test',
        ]);
        $other = InventoryCustomer::query()->create([
            'name' => 'Other Buyer',
            'phone' => $otherPhone,
            'email' => 'other@example.test',
        ]);

        $product = InventoryProduct::query()->create([
            'sku' => 'MFS-API-1',
            'name' => 'Scanner API',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_active' => true,
        ]);

        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-API-6952',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::InventorySale->value,
            'source_id' => (string) Str::uuid(),
            'idempotency_key' => 'statutory:api-test:'.Str::uuid(),
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'buyer_name' => 'Mangesh Buyer',
            'billing_address' => 'Delhi',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => 100,
            'tax_total' => 18,
            'igst' => 0,
            'cgst' => 9,
            'sgst' => 9,
            'rounding' => 0,
            'invoice_value' => 118,
            'issued_at' => now(),
        ]);

        $completed = $this->createSale($buyer, $product, [
            'serial_number' => 'SN-API-6952',
            'sale_no' => 'POS-API-6952',
            'status' => InventorySaleStatus::Completed,
            'wallet_amount' => 50,
            'payment_method' => 'UPI',
            'statutory_invoice_id' => $invoice->id,
        ]);

        $cancelled = $this->createSale($buyer, $product, [
            'serial_number' => 'SN-API-CANCELLED',
            'sale_no' => 'POS-CANCELLED',
            'status' => InventorySaleStatus::Cancelled,
        ]);

        $otherSale = $this->createSale($other, $product, [
            'serial_number' => 'SN-API-OTHER',
            'sale_no' => 'POS-OTHER',
            'status' => InventorySaleStatus::Completed,
        ]);

        Shipment::query()->create([
            'shipment_no' => 'SHIP-API-6952',
            'inventory_sale_id' => $completed->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'idempotency_key' => 'ship:api-test:6952',
            'correlation_id' => (string) Str::uuid(),
            'awb' => 'SR-API-123',
            'courier_name' => 'Delhivery',
            'tracking_url' => 'https://track.example/awb/SR-API-123',
            'provider_track_status' => 'In Transit',
            'provider_tracked_at' => now(),
        ]);

        $this->mock(StatutoryInvoiceShareService::class, function ($mock): void {
            $mock->shouldReceive('pdfBinary')->andReturn('%PDF-1.4 storefront-test');
        });

        $response = $this->getJson(self::ENDPOINT.'?phone=%2B91%20'.$buyerPhone, $this->authHeaders());
        $response->assertOk();
        $orders = $response->json('data.orders');
        $this->assertCount(1, $orders);
        $this->assertSame('POS-API-6952', $orders[0]['order_number']);
        $this->assertSame('pos_counter', $orders[0]['order_type']);
        $this->assertSame('Completed', $orders[0]['status']);
        $this->assertSame('INR', $orders[0]['currency']);
        $this->assertSame('INV-API-6952', $orders[0]['invoice']['invoice_number']);
        $this->assertNotEmpty($orders[0]['invoice']['pdf_url']);

        $paymentMethods = array_column($orders[0]['payment_summary'], 'method');
        $this->assertContains('Radium Money', $paymentMethods);
        $this->assertContains('UPI', $paymentMethods);

        $this->assertSame('Scanner API', $orders[0]['items'][0]['product_name']);
        $this->assertContains('SN-API-6952', $orders[0]['items'][0]['serials']);

        $this->assertSame('In Transit', $orders[0]['shipping']['status']);
        $this->assertSame('SR-API-123', $orders[0]['shipping']['awb']);

        $pdfResponse = $this->get($orders[0]['invoice']['pdf_url']);
        $pdfResponse->assertOk();
        $pdfResponse->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdfResponse->getContent());

        $tampered = $orders[0]['invoice']['pdf_url'].'tampered';
        $this->get($tampered)->assertForbidden();

        $this->assertTrue(
            collect($orders)->pluck('order_number')->doesntContain($otherSale->sale_no),
        );
        $this->assertTrue(
            collect($orders)->pluck('order_number')->doesntContain($cancelled->sale_no),
        );
    }

    public function test_ambiguous_identity_returns_422_without_orders(): void
    {
        $user = User::factory()->create();

        Order::query()->create([
            'order_id' => 'RD-AMB-1',
            'customer_id' => (string) Str::uuid(),
            'customer_email' => 'ambig@example.test',
            'customer_phone' => '9888888888',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        Order::query()->create([
            'order_id' => 'RD-AMB-2',
            'customer_id' => (string) Str::uuid(),
            'customer_email' => 'ambig@example.test',
            'customer_phone' => '9888888888',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->getJson(self::ENDPOINT.'?email=ambig@example.test', $this->authHeaders())
            ->assertUnprocessable();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createSale(
        InventoryCustomer $customer,
        InventoryProduct $product,
        array $overrides = [],
    ): InventorySale {
        $serialNumber = (string) ($overrides['serial_number'] ?? 'SN-API-'.Str::lower(Str::random(6)));
        unset($overrides['serial_number']);

        $sale = InventorySale::query()->create(array_merge([
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'buyer_name' => $customer->name,
            'status' => InventorySaleStatus::Completed,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 18,
            'total' => 118,
            'payment_method' => 'Cash',
            'completed_at' => now(),
        ], $overrides));

        $line = InventorySaleLine::query()->create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'qty' => 1,
            'unit_price' => 100,
            'gst_percentage' => 18,
            'tax' => 18,
            'line_total' => 118,
        ]);

        $serial = InventorySerial::query()->create([
            'product_id' => $product->id,
            'branch_id' => $this->branch->id,
            'serial_number' => $serialNumber,
            'status' => InventorySerialStatus::Sold,
        ]);

        InventorySaleSerial::query()->create([
            'sale_id' => $sale->id,
            'sale_line_id' => $line->id,
            'serial_id' => $serial->id,
        ]);

        return $sale->fresh(['statutoryInvoice', 'lines.product', 'serials.serial', 'shiprocketShipment']);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN];
    }
}
