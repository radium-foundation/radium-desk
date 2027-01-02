<?php

namespace Tests\Feature\StatutoryInvoice;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\Order;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceDocument;
use App\Models\StatutoryInvoiceItem;
use App\Services\StatutoryInvoice\StatutoryDocumentService;
use App\Services\StatutoryInvoice\StatutoryInvoiceScope;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\TestCase;

class StatutoryInvoiceP316SerialPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-07 18:28:19');
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_payload_strips_empty_serial_and_injects_updated_order_serial(): void
    {
        $order = Order::factory()->create([
            'order_id' => 'RDS24071',
            'serial_number' => '9009099',
        ]);

        $invoice = $this->serviceInvoice($order, 'IT Consulting & Support Service - (Sr. No. ) - 2 Years Unlimited');

        $description = $this->payloadLineDescription($invoice);
        $this->assertSame(
            'IT Consulting & Support Service - (Sr. No. 9009099) - 2 Years Unlimited',
            $description,
        );
        $this->assertSame('INV-P316-1', $invoice->invoice_number);
        $this->assertSame(499.0, (float) $invoice->invoice_value);

        $order->forceFill(['serial_number' => '1234567'])->save();
        $invoice->refresh()->load('items');
        $invoice->items[0]->forceFill([
            'description' => 'IT Consulting & Support Service - (Sr. No. 9009099) - 2 Years Unlimited',
        ])->save();

        $updated = $this->payloadLineDescription($invoice->fresh(['items']));
        $this->assertStringContainsString('(Sr. No. 1234567)', $updated);
        $this->assertStringNotContainsString('9009099', $updated);
    }

    private function payloadLineDescription(StatutoryInvoice $invoice): string
    {
        $method = new ReflectionMethod(StatutoryDocumentService::class, 'payloadFromInvoice');
        $payload = $method->invoke(app(StatutoryDocumentService::class), $invoice->loadMissing(['items', 'eInvoiceRecord']));
        $lines = $payload->lines;

        return (string) ($lines[0]['description'] ?? '');
    }

    private function serviceInvoice(Order $order, string $description): StatutoryInvoice
    {
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-P316-1',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $order->order_id,
            'source_order_id' => $order->order_id,
            'support_order_id' => $order->id,
            'idempotency_key' => 'p316:'.$order->order_id,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Radium',
            'buyer_name' => 'Customer',
            'billing_address' => 'Delhi',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => 422.88,
            'tax_total' => 76.12,
            'cgst' => 38.06,
            'sgst' => 38.06,
            'igst' => 0,
            'invoice_value' => 499.0,
            'issued_at' => Carbon::parse(StatutoryInvoiceScope::STARTS_AT),
        ]);

        StatutoryInvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'line_no' => 1,
            'description' => $description,
            'hsn_sac' => '998313',
            'qty' => 1,
            'unit_price' => 422.88,
            'taxable_value' => 422.88,
            'gst_percentage' => 18,
            'cgst' => 38.06,
            'sgst' => 38.06,
            'igst' => 0,
            'tax_total' => 76.12,
            'line_total' => 499.0,
        ]);

        StatutoryInvoiceDocument::query()->create([
            'invoice_id' => $invoice->id,
            'status' => StatutoryInvoiceDocumentStatus::Generated,
            'disk' => 'local',
            'path' => 'statutory-invoices/'.$invoice->id.'.pdf',
        ]);

        return $invoice->fresh(['items']);
    }
}