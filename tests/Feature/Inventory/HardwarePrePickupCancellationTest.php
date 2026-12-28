<?php

namespace Tests\Feature\Inventory;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\InventorySerialStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\HardwareFulfilmentSerial;
use App\Models\InventoryBranch;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\InventorySerial;
use App\Models\InventoryUserBranch;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\Hardware\HardwarePrePickupCancellationService;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseService;
use App\Services\Inventory\InventoryStockService;
use App\Services\Shipping\Data\ShiprocketCancelResult;
use App\Support\Inventory\InventorySerialNumber;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Shipping\Support\FakeShiprocketGateway;
use Tests\TestCase;

class HardwarePrePickupCancellationTest extends TestCase
{
    use RefreshDatabase;

    private InventoryBranch $branch;

    private InventoryProduct $product;

    private FakeShiprocketGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi retail',
            'is_active' => true,
        ]);
        $this->product = InventoryProduct::query()->create([
            'sku' => 'RBMFS110L1',
            'name' => 'MFS110',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 2549,
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $this->gateway = new FakeShiprocketGateway;
        $this->app->instance(ShiprocketGateway::class, $this->gateway);
    }

    public function test_happy_path_cancels_shiprocket_restock_serial_and_closes_fulfilment(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(
            sourceId: 'RBP3840',
            state: HardwareFulfilmentState::AwbAssigned,
            shipmentOverrides: [
                'awb' => 'SR-AWB-3840',
                'provider_track_normalized' => ShiprocketTrackNormalized::OutForPickup->value,
                'provider_track_status' => 'Out for Pickup',
            ],
        );

        $this->actingAs($operator)
            ->post(route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fixture['fulfilment']), [
                'reason' => 'Customer cancelled before courier pickup',
                'parcel_held_confirmed' => '1',
            ])
            ->assertRedirect(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->assertSessionHas('pre_pickup_cancelled', function (array $payload): bool {
                return ($payload['order_url'] ?? null) === route('dashboard', ['q' => 'RBP3840']);
            });

        $this->assertSame(1, $this->gateway->cancels);

        $fixture['fulfilment']->refresh();
        $fixture['serial']->refresh();
        $fixture['row']->refresh();
        $shipment = $fixture['shipment'];

        $this->assertSame(HardwareFulfilmentState::CancelledPreShipment, $fixture['fulfilment']->state);
        $this->assertSame(InventorySerialStatus::Available, $fixture['serial']->status);
        $this->assertSame(HardwareFulfilmentSerialStatus::Released, $fixture['row']->status);
        $this->assertSame('Cancelled', $shipment->fresh()->provider_track_status);

        $this->assertTrue(
            HardwareFulfilmentEvent::query()
                ->where('hardware_fulfilment_id', $fixture['fulfilment']->id)
                ->where('to_state', HardwareFulfilmentState::CancelledPreShipment)
                ->exists()
        );

        $movement = InventoryMovement::query()
            ->where('serial_id', $fixture['serial']->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame(1, $movement->qty);
        $this->assertStringContainsString('Order RBP3840 · Cancelled before pickup', (string) $movement->notes);
        $this->assertStringNotContainsString('hardware_return_release:', (string) $movement->notes);
    }

    public function test_cancelled_pre_shipment_show_page_hides_allocate_and_dispatch_actions(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(
            sourceId: 'RBP3840SHOW',
            state: HardwareFulfilmentState::AwbAssigned,
            shipmentOverrides: [
                'awb' => 'SR-AWB-3840SHOW',
                'label_url' => 'https://example.test/label.pdf',
                'manifest_url' => 'https://example.test/manifest.pdf',
                'pickup_requested_at' => now(),
                'provider_track_normalized' => ShiprocketTrackNormalized::OutForPickup->value,
                'provider_track_status' => 'Out for Pickup',
            ],
        );

        $this->actingAs($operator)
            ->post(route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fixture['fulfilment']), [
                'reason' => 'Customer cancelled before courier pickup',
                'parcel_held_confirmed' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($operator)
            ->get(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']->fresh()))
            ->assertOk()
            ->assertSee('CANCELLED PRE SHIPMENT')
            ->assertSee('Cancelled in Shiprocket (Before Pickup)')
            ->assertSee('Cancelled (Pre-Pickup)')
            ->assertSee('Cancelled before pickup')
            ->assertDontSee('Awaiting Serial')
            ->assertDontSee('Allocate Serial')
            ->assertDontSee('Ready for dispatch')
            ->assertDontSee('Pickup Requested')
            ->assertDontSee('Not tracked or unknown')
            ->assertDontSee('Download Label')
            ->assertDontSee('View Manifest')
            ->assertDontSee('Download Manifest');
    }

    public function test_guard_rejects_in_transit_without_calling_shiprocket_or_restocking(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(
            sourceId: 'RBP5001',
            state: HardwareFulfilmentState::AwbAssigned,
            shipmentOverrides: [
                'awb' => 'SR-AWB-5001',
                'provider_track_normalized' => ShiprocketTrackNormalized::InTransit->value,
                'provider_track_status' => 'In Transit',
            ],
        );
        $serialStatusBefore = $fixture['serial']->status;

        $this->actingAs($operator)
            ->from(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->post(route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fixture['fulfilment']), [
                'reason' => 'Too late',
                'parcel_held_confirmed' => '1',
            ])
            ->assertRedirect(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->assertSessionHasErrors('fulfilment');

        $this->assertSame(0, $this->gateway->cancels);
        $this->assertSame(HardwareFulfilmentState::AwbAssigned, $fixture['fulfilment']->fresh()->state);
        $this->assertSame($serialStatusBefore, $fixture['serial']->fresh()->status);
    }

    public function test_requires_parcel_held_confirmation_and_reason(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(sourceId: 'RBP5002', state: HardwareFulfilmentState::InvoiceIssued);

        $this->actingAs($operator)
            ->from(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->post(route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fixture['fulfilment']), [
                'reason' => '',
            ])
            ->assertSessionHasErrors(['reason', 'parcel_held_confirmed']);
    }

    public function test_shiprocket_failure_aborts_without_state_or_stock_changes(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(
            sourceId: 'RBP5003',
            state: HardwareFulfilmentState::AwbAssigned,
            shipmentOverrides: [
                'awb' => 'SR-AWB-5003',
                'provider_track_normalized' => ShiprocketTrackNormalized::OutForPickup->value,
            ],
        );

        $this->gateway->nextCancelResult = new ShiprocketCancelResult(
            provider: 'shiprocket',
            status: 'rejected',
            error: 'Already picked up by courier.',
        );

        $this->actingAs($operator)
            ->from(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->post(route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fixture['fulfilment']), [
                'reason' => 'Customer changed mind',
                'parcel_held_confirmed' => '1',
            ])
            ->assertSessionHasErrors('fulfilment');

        $this->assertSame(HardwareFulfilmentState::AwbAssigned, $fixture['fulfilment']->fresh()->state);
        $this->assertSame(InventorySerialStatus::Sold, $fixture['serial']->fresh()->status);
    }

    public function test_serials_allocated_without_shiprocket_order_still_restock_and_close(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(sourceId: 'RBP5004', state: HardwareFulfilmentState::SerialsAllocated);

        $this->actingAs($operator)
            ->post(route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fixture['fulfilment']), [
                'reason' => 'Cancel before shipment',
                'parcel_held_confirmed' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(0, $this->gateway->cancels);
        $this->assertSame(HardwareFulfilmentState::CancelledPreShipment, $fixture['fulfilment']->fresh()->state);
        $this->assertSame(InventorySerialStatus::Available, $fixture['serial']->fresh()->status);
    }

    public function test_service_audit_event_constant_is_used_on_release(): void
    {
        $this->assertSame('hw.fulfilment.pre_pickup_cancelled', HardwarePrePickupCancellationService::AUDIT_EVENT);
        $this->assertSame('hardware_pre_pickup_cancellation', HardwareReturnSerialReleaseService::EVENT_REASON_PRE_PICKUP);
    }

    public function test_hardware_fulfilment_show_page_renders_successfully(): void
    {
        $operator = $this->hardwareOperator();
        $fixture = $this->fixture(
            sourceId: 'RBPSHOW1',
            state: HardwareFulfilmentState::AwbAssigned,
            shipmentOverrides: [
                'awb' => 'SR-AWB-SHOW1',
                'provider_track_normalized' => ShiprocketTrackNormalized::OutForPickup->value,
                'provider_track_status' => 'Out for Pickup',
            ],
        );

        $this->actingAs($operator)
            ->get(route('inventory.hardware-fulfilments.show', $fixture['fulfilment']))
            ->assertOk();
    }

    private function hardwareOperator(): User
    {
        $user = User::factory()->create(['name' => 'Hardware Op']);
        $user->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        InventoryUserBranch::query()->create([
            'user_id' => $user->id,
            'branch_id' => $this->branch->id,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $shipmentOverrides
     * @return array{fulfilment: HardwareFulfilment, row: HardwareFulfilmentSerial, serial: InventorySerial, shipment: ?Shipment}
     */
    private function fixture(string $sourceId, HardwareFulfilmentState $state, array $shipmentOverrides = []): array
    {
        $actor = $this->hardwareOperator();
        $support = Order::query()->create([
            'order_id' => $sourceId,
            'product_name' => 'MFS110',
            'status' => 'active',
            'customer_name' => 'Buyer',
            'payment_amount' => 2549,
            'created_by' => $actor->id,
        ]);
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-'.$sourceId,
            'document_type' => 'tax_invoice',
            'status' => 'issued',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'invoice:'.$sourceId,
            'invoice_value' => 2549,
            'taxable_value' => 2160.17,
            'tax_total' => 388.83,
            'issued_at' => now(),
        ]);
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:test:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::Invoiced,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => 'Buyer',
            'received_at' => now(),
            'support_order_id' => $support->id,
            'statutory_invoice_id' => $invoice->id,
        ]);
        $item = CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => 'RBMFS110L1',
            'catalog_sku' => 'MFS110',
            'model_id' => 946,
            'shipping_line_kind' => 'physical_merchandise',
            'requires_shipping' => true,
            'description' => 'MFS110',
            'qty' => 1,
            'unit_price' => 2549,
            'gst_percentage' => 18,
            'taxable_value' => 2160.17,
            'tax_total' => 388.83,
            'line_total' => 2549,
        ]);

        $serialNumber = InventorySerialNumber::normalize('SN-'.$sourceId);
        app(InventoryStockService::class)->stockInSerialized($this->product, $this->branch, [$serialNumber], $actor);
        $serial = InventorySerial::query()->where('serial_number', $serialNumber)->firstOrFail();
        app(InventoryStockService::class)->markSerialSold($serial, $this->branch);
        $serial->refresh();

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => $state,
            'support_order_id' => $support->id,
            'statutory_invoice_id' => $invoice->id,
            'fulfilment_branch_id' => $this->branch->id,
            'ingested_at' => now(),
            'serials_allocated_at' => now(),
        ]);
        $row = HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'commerce_order_item_id' => $item->id,
            'line_no' => 1,
            'position' => 1,
            'inventory_serial_id' => $serial->id,
            'serial_number' => $serialNumber,
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $shipment = null;
        if ($shipmentOverrides !== []) {
            $shipment = Shipment::query()->create(array_merge([
                'shipment_no' => 'HW-'.$sourceId,
                'commerce_order_id' => $commerce->id,
                'hardware_fulfilment_id' => $fulfilment->id,
                'provider' => 'shiprocket',
                'status' => ShipmentStatus::AwbAssigned,
                'external_order_id' => 'order-'.$sourceId,
                'external_shipment_id' => 'ship-'.$sourceId,
                'idempotency_key' => 'ship:'.$sourceId,
                'correlation_id' => $sourceId.'-corr',
            ], $shipmentOverrides));
            $fulfilment->forceFill([
                'shipment_id' => $shipment->id,
                'awb' => $shipment->awb,
            ])->save();
        }

        return [
            'fulfilment' => $fulfilment,
            'row' => $row,
            'serial' => $serial,
            'shipment' => $shipment,
        ];
    }
}
