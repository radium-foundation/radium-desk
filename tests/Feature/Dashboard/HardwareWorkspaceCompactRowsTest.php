<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentOperationalStage;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use App\Support\HardwareFulfilment\HardwareConfigurableVariantDisplay;
use Tests\TestCase;

class HardwareWorkspaceCompactRowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_hardware_row_renders_customer_first_name_and_full_name_tooltip(): void
    {
        $row = $this->sampleRow(customer: 'GURMAIL SINGH MASTER');

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => false,
            'operableFulfilmentIds' => [],
        ])->render();

        $this->assertStringContainsString('>Gurmail<', $html);
        $this->assertStringContainsString('title="GURMAIL SINGH MASTER"', $html);
        $this->assertStringContainsString('aria-label="Customer GURMAIL SINGH MASTER"', $html);
        $this->assertStringContainsString('dashboard-hardware-customer', $html);
    }

    public function test_hardware_row_reuses_short_product_label_and_sku_pill(): void
    {
        $row = $this->sampleRow(
            productLines: [[
                'label' => 'Mantra MFS 110 1R 1W U Cable',
                'short_label' => 'Mantra MFS 110 1R 1W U',
                'sku' => 'SKU-884',
                'qty' => 2,
            ]],
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => false,
            'operableFulfilmentIds' => [],
        ])->render();

        $this->assertStringContainsString('Mantra MFS 110 1R 1W U', $html);
        $this->assertStringContainsString('dashboard-hardware-product-sku', $html);
        $this->assertStringContainsString('SKU-884', $html);
        $this->assertStringContainsString('×2', $html);
        $this->assertStringContainsString('Mantra MFS 110 1R 1W U Cable — SKU SKU-884 (×2)', $html);
    }

    public function test_hardware_row_renders_multi_item_more_badge_with_tooltip(): void
    {
        $row = $this->sampleRow(
            productLines: [
                ['label' => 'Line A', 'short_label' => 'Line A', 'sku' => 'A1', 'qty' => 1],
                ['label' => 'Line B', 'short_label' => 'Line B', 'sku' => 'B2', 'qty' => 3],
            ],
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => false,
            'operableFulfilmentIds' => [],
        ])->render();

        $this->assertStringContainsString('+1 more', $html);
        $this->assertStringContainsString('Line A — SKU A1 (×1) · Line B — SKU B2 (×3)', $html);
    }

    public function test_hardware_row_serial_display_compacts_and_copies_full_value(): void
    {
        $serial = '0000A82574080814';
        $row = $this->sampleRow(
            serialStatus: $serial,
            allocatedSerialNumbers: [$serial],
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => false,
            'operableFulfilmentIds' => [],
        ])->render();

        $this->assertStringContainsString('…74080814', $html);
        $this->assertStringContainsString('data-copy-value="'.$serial.'"', $html);
        $this->assertStringContainsString('title="'.$serial.' · Click to copy serial number"', $html);
    }

    public function test_hardware_row_action_renders_ship_and_label_with_full_accessible_description(): void
    {
        $row = $this->sampleRow(
            nextAction: 'Ship & Generate Label',
            mutatingAction: true,
            fulfilmentId: 99,
        );

        $html = view('dashboard.partials.hardware-workspace-row', [
            'row' => $row,
            'canOperateHardware' => true,
            'operableFulfilmentIds' => [99 => true],
        ])->render();

        $this->assertStringContainsString('Ship &amp; Label', $html);
        $this->assertStringContainsString('aria-label="Ship &amp; Generate Label"', $html);
        $this->assertStringContainsString('data-hardware-next-action="Ship &amp; Generate Label"', $html);
    }

    public function test_short_product_helper_is_hardware_configurable_variant_display(): void
    {
        $this->assertTrue(class_exists(HardwareConfigurableVariantDisplay::class));
        $this->assertTrue(method_exists(HardwareConfigurableVariantDisplay::class, 'label'));
    }

    /**
     * @param  list<array{label: string, short_label?: string, sku?: string, qty: ?int}>  $productLines
     */
    private function sampleRow(
        string $customer = 'Buyer',
        array $productLines = [],
        string $serialStatus = '10532347',
        array $allocatedSerialNumbers = ['10532347'],
        string $nextAction = 'Allocate Serial',
        bool $mutatingAction = false,
        ?int $fulfilmentId = 42,
    ): HardwareFulfilmentOperationalRow {
        if ($productLines === []) {
            $productLines = [[
                'label' => 'Mantra MFS 110 1R 1W U',
                'short_label' => 'Mantra MFS 110 1R 1W U',
                'sku' => 'SKU',
                'qty' => 1,
            ]];
        }

        return new HardwareFulfilmentOperationalRow(
            sourceId: 'RBP1804',
            orderDateIst: '2026-11-06 10:02',
            lastActionDateIst: '2026-11-28 16:54',
            customer: $customer,
            product: 'Mantra L1',
            sku: 'SKU',
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: $serialStatus,
            invoiceStatus: 'INV',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: $nextAction,
            nextUrl: null,
            blocker: null,
            fulfilmentId: $fulfilmentId,
            supportOrderId: 7,
            hasFulfilment: true,
            productLines: $productLines,
            allocatedSerialNumbers: $allocatedSerialNumbers,
            expectedSerialQuantity: count($allocatedSerialNumbers),
            mutatingAction: $mutatingAction,
        );
    }
}
