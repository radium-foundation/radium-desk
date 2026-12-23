<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareAwaitingFulfilmentReason;
use App\Enums\HardwareFulfilmentState;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\ChannelSkuMap;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use App\Models\User;
use App\Services\HardwareFulfilment\Data\HardwareAwaitingFulfilmentClassifier;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalClassifier;
use App\Services\HardwareFulfilment\Data\HardwareShipmentReadiness;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwareSkuMapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RadiumboxHardwareSkuMapTestCatalog;
use Tests\TestCase;

class RadiumboxHardwareSkuMapResolutionTest extends TestCase
{
    use RadiumboxHardwareSkuMapTestCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reloadHardwareFulfilmentConfigFromDisk();
        $this->seedDeskInventoryProductsForConfiguredMaps();
        $this->seedDecoyChannelMapsOnAlternateModelIds();
        $this->artisan('desk:seed-radiumbox-hardware-sku-maps', ['--apply' => true])
            ->assertSuccessful();
    }

    public function test_rbp449_resolves_mfs500_model_id_to_rbmfs500fp(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            625,
        );

        $this->assertSame('RBMFS500FP', $product->sku);
        $this->assertTrue($product->is_serialized);

        $row = $this->classifyReadyFulfilment('RBP449', 625, $product->is_serialized);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_parent_1408_replacement_cables_resolve_to_exact_desk_skus(): void
    {
        $expected = [
            1419 => ['desk_sku' => 'RBMSOTYPEC', 'catalog_sku' => 'PIDMORCCBL'],
            1420 => ['desk_sku' => 'RBMSOUSBCB', 'catalog_sku' => 'PIDMORUCBL'],
            1421 => ['desk_sku' => 'RBFMTYPECB', 'catalog_sku' => 'PACFMTCCBL'],
            1422 => ['desk_sku' => 'RBFM220UCB', 'catalog_sku' => 'PACFMUCBLE'],
            1409 => ['desk_sku' => 'RBMFSTYPEC', 'catalog_sku' => 'PMTMFSCCBL'],
            1410 => ['desk_sku' => 'RBMFSUSBCB', 'catalog_sku' => 'PMTMFSUCBL'],
        ];

        foreach ($expected as $modelId => $row) {
            $product = app(HardwareSkuMapService::class)->requireProduct(
                StatutoryInvoiceChannel::RadiumBoxCom,
                $modelId,
            );

            $this->assertSame($row['desk_sku'], $product->sku, "model {$modelId}");
            $this->assertFalse($product->is_serialized, "model {$modelId}");

            $map = ChannelSkuMap::query()->where('model_id', $modelId)->firstOrFail();
            $this->assertSame($row['catalog_sku'], $map->catalog_sku, "model {$modelId}");
            $this->assertSame((string) $modelId, $map->channel_sku, "model {$modelId}");

            $classified = $this->classifyReadyFulfilment('RBC'.$modelId, $modelId, false);
            $this->assertSame('Allocate Stock', $classified->nextAction, "model {$modelId}");
            $this->assertNotSame('Product mapping required', $classified->operatorStatus(), "model {$modelId}");
        }
    }

    public function test_rbp447_resolves_morpho_usb_model_id_to_rbmsousbcb(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1420,
        );

        $this->assertSame('RBMSOUSBCB', $product->sku);
        $this->assertFalse($product->is_serialized);

        $row = $this->classifyReadyFulfilment('RBP447', 1420, $product->is_serialized);

        $this->assertSame('Allocate Stock', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_rbp556_resolves_ast300_model_id_to_rbast300l1(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1412,
        );

        $this->assertSame('RBAST300L1', $product->sku);
        $this->assertTrue($product->is_serialized);

        $row = $this->classifyReadyFulfilment('RBP556', 1412, $product->is_serialized);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_vriddhi_model_id_1616_resolves_to_rbbpvridl1(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1616,
        );

        $this->assertSame('RBBPVRIDL1', $product->sku);
        $this->assertTrue($product->is_serialized);

        $row = $this->classifyReadyFulfilment('RBPVRD', 1616, $product->is_serialized);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_rbp2733_resolves_model_1507_to_rbbpsr2600_without_product_mapping_blocker(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1507,
        );

        $this->assertSame('RBBPSR2600', $product->sku);
        $this->assertTrue($product->is_serialized);

        $fulfilment = $this->readyFulfilment('RBP2733', 1507, 1);
        $commerce = $fulfilment->commerceOrder->fresh('items');
        $support = $fulfilment->supportOrder;

        $this->assertNotSame(
            HardwareAwaitingFulfilmentReason::ProductMappingRequired,
            HardwareAwaitingFulfilmentClassifier::reason($support, $commerce),
        );

        $ready = $this->readiness([
            'alreadyCreated' => false,
            'serials' => [],
            'invoice' => null,
            'quantity' => 1,
            'stockCommitted' => false,
            'serialized' => true,
        ]);

        $row = app(HardwareFulfilmentOperationalClassifier::class)
            ->fromFulfilment($fulfilment->fresh(['commerceOrder.items', 'supportOrder']), $ready);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_rbp1407_resolves_model_1506_to_rbbpsr1200_without_allocating_serials(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1506,
        );

        $this->assertSame('RBBPSR1200', $product->sku);
        $this->assertTrue($product->is_serialized);

        $fulfilment = $this->readyFulfilment('RBP1407', 1506, 2);
        $ready = $this->readiness([
            'alreadyCreated' => false,
            'serials' => [],
            'invoice' => null,
            'quantity' => 2,
            'stockCommitted' => false,
            'serialized' => true,
        ]);

        $row = app(HardwareFulfilmentOperationalClassifier::class)
            ->fromFulfilment($fulfilment->fresh(['commerceOrder.items', 'supportOrder']), $ready);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
        $this->assertSame(2, (int) $fulfilment->fresh('commerceOrder.items')->commerceOrder->items->first()->qty);
    }

    public function test_sampann_economy_model_1505_resolves_to_rbbpse1100_not_regular_sku(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1505,
        );

        $this->assertSame('RBBPSE1100', $product->sku);
        $this->assertNotSame('RBBPSR1200', $product->sku);
        $this->assertTrue($product->is_serialized);

        $row = $this->classifyReadyFulfilment('RBP-SAMPANN-ECO', 1505, true);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_elimo_gps_model_1622_resolves_to_rbelimogps(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1622,
        );

        $this->assertSame('RBELIMOGPS', $product->sku);
        $this->assertTrue($product->is_serialized);

        $row = $this->classifyReadyFulfilment('RBP-ELIMO-GPS', 1622, true);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_rbp3713_lines_resolve_owner_approved_morph_and_adaptor_skus(): void
    {
        $expected = [
            615 => [
                'desk_sku' => 'RBMORPHS60',
                'catalog_sku' => 'PMTMORPH60',
                'serialized' => true,
                'next_action' => 'Allocate Serial',
            ],
            676 => [
                'desk_sku' => 'RBADAPTBIO',
                'catalog_sku' => 'PMORXADAPT',
                'serialized' => true,
                'next_action' => 'Allocate Serial',
            ],
            1749 => [
                'desk_sku' => 'RBBIOC600C',
                'catalog_sku' => 'RBBIOC600C',
                'serialized' => true,
                'next_action' => 'Allocate Serial',
            ],
        ];

        foreach ($expected as $modelId => $row) {
            $product = app(HardwareSkuMapService::class)->requireProduct(
                StatutoryInvoiceChannel::RadiumBoxCom,
                $modelId,
            );

            $this->assertSame($row['desk_sku'], $product->sku, "model {$modelId}");
            $this->assertSame($row['serialized'], $product->is_serialized, "model {$modelId}");

            $map = ChannelSkuMap::query()->where('model_id', $modelId)->firstOrFail();
            $this->assertSame($row['catalog_sku'], $map->catalog_sku, "model {$modelId}");
            $this->assertSame((string) $modelId, $map->channel_sku, "model {$modelId}");

            $classified = $this->classifyReadyFulfilment('RBP3713-'.$modelId, $modelId, $row['serialized']);
            $this->assertSame($row['next_action'], $classified->nextAction, "model {$modelId}");
            $this->assertNotSame('Product mapping required', $classified->operatorStatus(), "model {$modelId}");
        }
    }

    public function test_rbp3697_resolves_model_1744_to_rbriuniv1(): void
    {
        $product = app(HardwareSkuMapService::class)->requireProduct(
            StatutoryInvoiceChannel::RadiumBoxCom,
            1744,
        );

        $this->assertSame('RBIRIUNIV1', $product->sku);
        $this->assertTrue($product->is_serialized);

        $map = ChannelSkuMap::query()->where('model_id', 1744)->firstOrFail();
        $this->assertSame('RBPBIOIRI1', $map->catalog_sku);
        $this->assertSame('1744', $map->channel_sku);

        $row = $this->classifyReadyFulfilment('RBP3697', 1744, $product->is_serialized);

        $this->assertSame('Allocate Serial', $row->nextAction);
        $this->assertNotSame('Product mapping required', $row->operatorStatus());
    }

    public function test_unmapped_model_id_still_shows_product_mapping_required(): void
    {
        $row = $this->classifyReadyFulfilment('RBP999', 99999, true);

        $this->assertSame('Product mapping required', $row->operatorStatus());
        $this->assertSame('View', $row->nextAction);
        $this->assertFalse($row->mutatingAction);
    }

    private function classifyReadyFulfilment(string $sourceId, int $modelId, bool $serialized): mixed
    {
        $fulfilment = $this->readyFulfilment($sourceId, $modelId, 1);
        $ready = $this->readiness([
            'alreadyCreated' => false,
            'serials' => [],
            'invoice' => null,
            'quantity' => 1,
            'stockCommitted' => false,
            'serialized' => $serialized,
        ]);

        return app(HardwareFulfilmentOperationalClassifier::class)
            ->fromFulfilment($fulfilment->fresh(['commerceOrder.items', 'supportOrder']), $ready);
    }

    private function readyFulfilment(string $sourceId, int $modelId, int $qty = 1): HardwareFulfilment
    {
        $creator = User::factory()->create(['is_active' => true]);
        $support = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'Hardware',
            'status' => 'active',
            'created_by' => $creator->id,
            'cashfree_payment_id' => 'cf_'.$sourceId,
            'created_at' => '2026-09-23 10:00:00',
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
            'ordered_at' => '2026-09-23 10:00:00',
            'support_order_id' => $support->id,
        ]);
        CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => (string) $modelId,
            'shipping_line_kind' => HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND,
            'requires_shipping' => true,
            'model_id' => $modelId,
            'description' => 'Hardware '.$modelId,
            'qty' => $qty,
            'unit_price' => 1000,
            'gst_percentage' => 18,
            'taxable_value' => 847.46,
            'tax_total' => 152.54,
            'line_total' => 1000,
        ]);

        return HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::ReadyForFulfilment,
            'support_order_id' => $support->id,
            'ingested_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function readiness(array $overrides = []): HardwareShipmentReadiness
    {
        return new HardwareShipmentReadiness(
            canCreate: (bool) ($overrides['canCreate'] ?? false),
            blockers: [],
            status: 'Created',
            pickupBranch: null,
            pickupLocation: null,
            shipTo: null,
            parcel: null,
            invoice: $overrides['invoice'] ?? 'INV-1',
            serials: $overrides['serials'] ?? [],
            order: 'RBP1',
            product: 'Hardware',
            alreadyCreated: $overrides['alreadyCreated'] ?? true,
            actionLabel: $overrides['actionLabel'] ?? 'Create Shipment',
            awb: array_key_exists('awb', $overrides) ? $overrides['awb'] : 'AWB1',
            canFetchCourierOptions: (bool) ($overrides['canFetchCourierOptions'] ?? false),
            canSelectCourier: (bool) ($overrides['canSelectCourier'] ?? false),
            courierOptions: $overrides['courierOptions'] ?? [],
            selectedCourierId: $overrides['selectedCourierId'] ?? null,
            selectedCourierName: $overrides['selectedCourierName'] ?? null,
            labelUrl: array_key_exists('labelUrl', $overrides) ? $overrides['labelUrl'] : '/label.pdf',
            pickupStatus: $overrides['pickupStatus'] ?? 'Not requested',
            manifestStatus: $overrides['manifestStatus'] ?? 'Not generated',
            packageBeforeLabelRecorded: $overrides['packageBeforeLabelRecorded'] ?? false,
            packageLabelAppliedRecorded: $overrides['packageLabelAppliedRecorded'] ?? false,
            canAttachMeasuredParcel: (bool) ($overrides['canAttachMeasuredParcel'] ?? false),
            providerRejection: $overrides['providerRejection'] ?? null,
            canConfirmRecommendedCourier: (bool) ($overrides['canConfirmRecommendedCourier'] ?? false),
            canShipAndGenerateLabel: (bool) ($overrides['canShipAndGenerateLabel'] ?? false),
            recommendedCourierLabel: $overrides['recommendedCourierLabel'] ?? null,
            orchestrationAutoSelectEnabled: (bool) ($overrides['orchestrationAutoSelectEnabled'] ?? false),
            quantity: $overrides['quantity'] ?? null,
            stockCommitted: (bool) ($overrides['stockCommitted'] ?? false),
        );
    }
}
