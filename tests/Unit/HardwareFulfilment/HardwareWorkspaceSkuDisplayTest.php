<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentOperationalStage;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\ChannelSkuMap;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\InventoryProduct;
use App\Models\Order;
use App\Models\User;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentProductLines;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareSkuMapService;
use App\Support\HardwareFulfilment\HardwareWorkspaceSkuDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HardwareWorkspaceSkuDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_mapped_row_displays_inventory_sku_not_model_or_channel_sku(): void
    {
        $commerce = $this->commerce('RDE-SKU-MAP', [
            'sku' => '9990',
            'catalog_sku' => '951',
            'model_id' => 951,
            'description' => 'MSO1300',
        ]);
        $product = $this->mapProduct('DESK-MSO-951', 951, '9990');
        $item = $commerce->items->first();

        $resolved = app(HardwareSkuMapService::class)->findProduct(StatutoryInvoiceChannel::RadiumBoxCom, 951);
        $this->assertNotNull($resolved);
        $this->assertSame($product->id, $resolved->id);
        $this->assertNull(app(HardwareSkuMapService::class)->findProduct(StatutoryInvoiceChannel::RadiumBoxCom, 9990));

        $catalog = HardwareFulfilmentProductLines::resolve($commerce->fresh('items'), null);
        $this->assertSame('DESK-MSO-951', $catalog['lines'][0]['sku']);
        $this->assertSame('SKU DESK-MSO-951 · Model 951', $catalog['lines'][0]['sku_title']);
        $this->assertNotSame('9990', $catalog['lines'][0]['sku']);
        $this->assertNotSame('951', $catalog['lines'][0]['sku']);

        $html = $this->renderPill($catalog['lines']);
        $this->assertMatchesRegularExpression(
            '/class="dashboard-hardware-product-sku"[^>]*>\s*DESK-MSO-951\s*</',
            $html,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/class="dashboard-hardware-product-sku"[^>]*>\s*(951|9990)\s*</',
            $html,
        );
        $this->assertStringContainsString('title="SKU DESK-MSO-951 · Model 951"', $html);
        $this->assertStringContainsString('dashboard-hardware-product-sku', $html);
        $this->assertStringNotContainsString('<br', $html);
    }

    public function test_non_numeric_catalog_sku_is_used_when_no_inventory_map_exists(): void
    {
        $commerce = $this->commerce('RDE-SKU-CAT', [
            'sku' => '946',
            'catalog_sku' => 'MFS110',
            'model_id' => 946,
            'description' => 'MFS110',
        ]);

        $sku = HardwareWorkspaceSkuDisplay::forItem($commerce, $commerce->items->first());

        $this->assertSame('MFS110', $sku);
        $this->assertSame('SKU MFS110 · Model 946', HardwareWorkspaceSkuDisplay::tooltip($sku, 946));
    }

    public function test_numeric_or_missing_catalog_sku_falls_through_to_model_id(): void
    {
        $numericCatalog = $this->commerce('RDE-SKU-NUM', [
            'sku' => '9990',
            'catalog_sku' => '1409',
            'model_id' => 946,
            'description' => 'Cable',
        ]);
        $missingCatalog = $this->commerce('RDE-SKU-MISS', [
            'sku' => '9990',
            'catalog_sku' => null,
            'model_id' => 946,
            'description' => 'Cable',
        ]);
        $blankCatalog = $this->commerce('RDE-SKU-BLANK', [
            'sku' => '9990',
            'catalog_sku' => '   ',
            'model_id' => 946,
            'description' => 'Cable',
        ]);

        $this->assertSame('946', HardwareWorkspaceSkuDisplay::forItem($numericCatalog, $numericCatalog->items->first()));
        $this->assertSame('946', HardwareWorkspaceSkuDisplay::forItem($missingCatalog, $missingCatalog->items->first()));
        $this->assertSame('946', HardwareWorkspaceSkuDisplay::forItem($blankCatalog, $blankCatalog->items->first()));
        $this->assertSame('SKU 946', HardwareWorkspaceSkuDisplay::tooltip('946', 946));
    }

    /**
     * @param  array{sku: string, catalog_sku: ?string, model_id: int, description: string}  $line
     */
    private function commerce(string $sourceId, array $line): CommerceOrder
    {
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => $line['description'],
            'status' => 'active',
            'created_by' => $creator->id,
        ]);
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);
        CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => $line['sku'],
            'catalog_sku' => $line['catalog_sku'],
            'model_id' => $line['model_id'],
            'shipping_line_kind' => HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND,
            'requires_shipping' => true,
            'description' => $line['description'],
            'qty' => 1,
            'unit_price' => 1000,
            'gst_percentage' => 18,
            'taxable_value' => 847.46,
            'tax_total' => 152.54,
            'line_total' => 1000,
        ]);

        return $commerce->fresh('items');
    }

    private function mapProduct(string $sku, int $modelId, string $channelSku): InventoryProduct
    {
        $product = InventoryProduct::query()->create([
            'sku' => $sku,
            'name' => $sku,
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        ChannelSkuMap::query()->create([
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'model_id' => $modelId,
            'inventory_product_id' => $product->id,
            'catalog_sku' => $sku,
            'channel_sku' => $channelSku,
        ]);

        return $product;
    }

    /**
     * @param  list<array{label: string, short_label: string, sku: string, sku_title?: string, qty: ?int}>  $lines
     */
    private function renderPill(array $lines): string
    {
        $row = new HardwareFulfilmentOperationalRow(
            sourceId: 'RDE-SKU-MAP',
            orderDateIst: '2026-09-07 10:00',
            lastActionDateIst: '2026-09-07 10:00',
            customer: 'Buyer',
            product: $lines[0]['label'],
            sku: $lines[0]['sku'],
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: 'Not allocated',
            invoiceStatus: 'None',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: 'Allocate Serial',
            nextUrl: null,
            blocker: null,
            fulfilmentId: 1,
            supportOrderId: 1,
            hasFulfilment: true,
            productLines: $lines,
        );

        return view('dashboard.partials.hardware-product-cell', ['row' => $row])->render();
    }
}
