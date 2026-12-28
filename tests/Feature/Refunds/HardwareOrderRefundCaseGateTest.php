<?php

namespace Tests\Feature\Refunds;

use App\Enums\CommerceOrderStatus;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Incident;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySerial;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseService;
use App\Services\Inventory\InventoryStockService;
use App\Services\RefundRequestService;
use App\Services\Refunds\HardwareOrderRefundCaseGate;
use App\Support\Inventory\InventorySerialNumber;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HardwareOrderRefundCaseGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function agentWithOrder(string $orderId = 'RD2000099', ?float $paymentAmount = 1500): array
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'Radium Device',
            'device_model' => 'Model X',
            'status' => 'active',
            'payment_amount' => $paymentAmount,
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'INC-HW-'.random_int(1000, 9999),
            'category' => 'Hardware',
            'source' => 'internal',
            'title' => 'Refund related incident',
            'description' => 'Incident for gate test.',
            'status' => 'open',
            'created_by' => $agent->id,
        ]);

        return [$agent, $order, $incident];
    }

    public function test_service_order_refund_via_general_form_still_allowed(): void
    {
        [$agent, $order, $incident] = $this->agentWithOrder('RD2000099');

        $this->actingAs($agent)
            ->post(route('refunds.store'), [
                'order_id' => $order->id,
                'incident_id' => $incident->id,
                'amount' => 1500,
                'reason' => 'Customer returned device within warranty period.',
                'remarks' => 'Service order refund.',
                'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
            ])
            ->assertRedirect();

        $this->assertSame(1, RefundRequest::query()->count());
    }

    public function test_hardware_rde_order_blocked_on_direct_store(): void
    {
        [$agent, $order, $incident] = $this->agentWithOrder('RDE318801');

        $this->actingAs($agent)
            ->post(route('refunds.store'), [
                'order_id' => $order->id,
                'incident_id' => $incident->id,
                'amount' => 500,
                'reason' => 'Customer returned device within warranty period.',
                'remarks' => 'Attempt bypass general form.',
                'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
            ])
            ->assertSessionHasErrors('order_id');

        $this->assertSame(0, RefundRequest::query()->count());
    }

    public function test_fulfilment_linked_order_blocked_without_case_bypass(): void
    {
        [$agent, $order, $incident] = $this->agentWithOrder('RB-EC-'.random_int(10000, 99999));

        $branch = InventoryBranch::query()->create([
            'code' => 'BR-GATE',
            'name' => 'Gate Branch',
            'is_active' => true,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$order->order_id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => 'ec-'.$order->id,
            'payload_hash' => hash('sha256', (string) $order->id),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::Ingested,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);

        $this->actingAs($agent)
            ->post(route('refunds.store'), [
                'order_id' => $order->id,
                'incident_id' => $incident->id,
                'amount' => 500,
                'reason' => 'Customer returned device within warranty period.',
                'remarks' => 'Fulfilment-linked hardware.',
                'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
            ])
            ->assertSessionHasErrors('order_id');

        $this->assertSame(0, RefundRequest::query()->count());
    }

    public function test_http_post_cannot_supply_internal_gate_bypass(): void
    {
        [$agent, $order, $incident] = $this->agentWithOrder('RDE318802');

        $this->actingAs($agent)
            ->post(route('refunds.store'), [
                'order_id' => $order->id,
                'incident_id' => $incident->id,
                'amount' => 500,
                'reason' => 'Customer returned device within warranty period.',
                'remarks' => 'Forged bypass field.',
                'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
                'hardware_refund_gate_bypass' => HardwareOrderRefundCaseGate::BYPASS_RETURN_EXCHANGE_CASE_ONLINE,
            ])
            ->assertSessionHasErrors('order_id');

        $this->assertSame(0, RefundRequest::query()->count());
    }

    public function test_internal_bypass_allows_refund_request_service_create(): void
    {
        [$agent, $order] = $this->agentWithOrder('RDE318803');

        $refund = app(RefundRequestService::class)->create($agent, [
            'order_id' => $order->id,
            'amount' => 1500,
            'reason' => 'Customer returned device within warranty period.',
            'remarks' => 'Case workflow.',
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
            'hardware_refund_gate_bypass' => HardwareOrderRefundCaseGate::BYPASS_RETURN_EXCHANGE_CASE_ONLINE,
        ], request());

        $this->assertInstanceOf(RefundRequest::class, $refund);
        $this->assertSame($order->id, $refund->order_id);
    }

    public function test_gate_rejects_hardware_without_bypass(): void
    {
        $order = Order::query()->create([
            'order_id' => 'RDE318804',
            'status' => 'active',
            'payment_amount' => 1000,
            'created_by' => User::factory()->create()->id,
        ]);

        $gate = app(HardwareOrderRefundCaseGate::class);

        $this->expectException(ValidationException::class);
        $gate->assertMayCreateRefund($order, []);
    }

    public function test_gate_allows_standalone_refund_for_rto_closed_no_reship(): void
    {
        [$agent, $order] = $this->agentWithOrder('RBP-RTO-NO-RESHIP');
        $branch = $this->hardwareBranch();
        $commerce = $this->hardwareCommerce($order, $branch);

        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::RtoClosedNoReship,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);

        app(HardwareOrderRefundCaseGate::class)->assertMayCreateRefund($order, []);
        $this->assertTrue(true);
    }

    public function test_gate_allows_standalone_refund_for_awb_assigned_rto_with_released_serial(): void
    {
        [$agent, $order] = $this->agentWithOrder('RBP3261-GATE');
        $branch = $this->hardwareBranch();
        $commerce = $this->hardwareCommerce($order, $branch);
        $product = InventoryProduct::query()->create([
            'sku' => 'GATE-RBP3261',
            'name' => 'Gate device',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 1000,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        $item = CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => 'GATE-RBP3261',
            'catalog_sku' => 'GATE',
            'shipping_line_kind' => 'physical_merchandise',
            'requires_shipping' => true,
            'description' => 'Gate device',
            'qty' => 1,
            'unit_price' => 1000,
            'gst_percentage' => 18,
            'taxable_value' => 847.46,
            'tax_total' => 152.54,
            'line_total' => 1000,
        ]);
        $serialNumber = InventorySerialNumber::normalize('SN-RBP3261-GATE');
        app(InventoryStockService::class)->stockInSerialized($product, $branch, [$serialNumber], $agent);
        $serial = InventorySerial::query()->where('serial_number', $serialNumber)->firstOrFail();
        app(InventoryStockService::class)->markSerialSold($serial, $branch);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
            'awb_assigned_at' => now(),
            'awb' => 'AWB-RBP3261-GATE',
        ]);
        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'commerce_order_item_id' => $item->id,
            'line_no' => 1,
            'position' => 1,
            'inventory_serial_id' => $serial->id,
            'serial_number' => $serialNumber,
            'status' => HardwareFulfilmentSerialStatus::Released,
            'allocated_at' => now(),
        ]);
        $shipment = Shipment::query()->create([
            'shipment_no' => 'HW-RBP3261-GATE',
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'order-rbp3261',
            'external_shipment_id' => 'ship-rbp3261',
            'idempotency_key' => 'ship:rbp3261',
            'correlation_id' => 'rbp3261',
            'awb' => 'AWB-RBP3261-GATE',
            'provider_track_normalized' => ShiprocketTrackNormalized::Rto->value,
            'provider_track_status' => 'RTO Delivered',
            'last_scan_activity' => 'RTO Delivered',
        ]);
        $fulfilment->forceFill(['shipment_id' => $shipment->id])->save();
        HardwareFulfilmentEvent::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'from_state' => HardwareFulfilmentState::AwbAssigned,
            'to_state' => HardwareFulfilmentState::AwbAssigned,
            'actor_type' => 'user',
            'actor_id' => $agent->id,
            'payload' => [
                'reason' => HardwareReturnSerialReleaseService::EVENT_REASON,
                'note' => 'RTO unit received.',
            ],
            'created_at' => now(),
        ]);

        app(HardwareOrderRefundCaseGate::class)->assertMayCreateRefund($order, []);
        $this->assertTrue(true);
    }

    public function test_gate_blocks_unshipped_awb_assigned_without_rto_return_release(): void
    {
        [$agent, $order] = $this->agentWithOrder('RBP-UNSHIPPED-AWB');
        $branch = $this->hardwareBranch();
        $commerce = $this->hardwareCommerce($order, $branch);

        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
            'awb_assigned_at' => now(),
        ]);

        $gate = app(HardwareOrderRefundCaseGate::class);
        $this->expectException(ValidationException::class);
        $gate->assertMayCreateRefund($order, []);
    }

    public function test_gate_allows_standalone_refund_after_pre_pickup_cancellation_with_released_serials(): void
    {
        [$agent, $order] = $this->agentWithOrder('RBP-PREPICKUP-OK');
        $branch = $this->hardwareBranch();
        $commerce = $this->hardwareCommerce($order, $branch);
        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::CancelledPreShipment,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);
        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'commerce_order_item_id' => CommerceOrderItem::query()->create([
                'commerce_order_id' => $commerce->id,
                'line_no' => 1,
                'sku' => 'GATE-PREPICKUP',
                'catalog_sku' => 'GATE',
                'shipping_line_kind' => 'physical_merchandise',
                'requires_shipping' => true,
                'description' => 'Gate device',
                'qty' => 1,
                'unit_price' => 1000,
                'gst_percentage' => 18,
                'taxable_value' => 847.46,
                'tax_total' => 152.54,
                'line_total' => 1000,
            ])->id,
            'line_no' => 1,
            'position' => 1,
            'serial_number' => 'SN-PREPICKUP-OK',
            'status' => HardwareFulfilmentSerialStatus::Released,
            'allocated_at' => now(),
        ]);

        app(HardwareOrderRefundCaseGate::class)->assertMayCreateRefund($order, []);
        $this->assertTrue(true);
    }

    public function test_gate_blocks_cancelled_pre_shipment_when_serial_still_allocated(): void
    {
        [$agent, $order] = $this->agentWithOrder('RBP-PREPICKUP-ALLOC');
        $branch = $this->hardwareBranch();
        $commerce = $this->hardwareCommerce($order, $branch);
        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::CancelledPreShipment,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);
        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'commerce_order_item_id' => CommerceOrderItem::query()->create([
                'commerce_order_id' => $commerce->id,
                'line_no' => 1,
                'sku' => 'GATE-PREPICKUP-ALLOC',
                'catalog_sku' => 'GATE',
                'shipping_line_kind' => 'physical_merchandise',
                'requires_shipping' => true,
                'description' => 'Gate device',
                'qty' => 1,
                'unit_price' => 1000,
                'gst_percentage' => 18,
                'taxable_value' => 847.46,
                'tax_total' => 152.54,
                'line_total' => 1000,
            ])->id,
            'line_no' => 1,
            'position' => 1,
            'serial_number' => 'SN-PREPICKUP-ALLOC',
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $this->expectException(ValidationException::class);
        app(HardwareOrderRefundCaseGate::class)->assertMayCreateRefund($order, []);
    }

    public function test_gate_blocks_ready_for_fulfilment_and_serials_allocated(): void
    {
        [$agent, $orderA] = $this->agentWithOrder('RBP-READY');
        [, $orderB] = $this->agentWithOrder('RBP-ALLOC');
        $branch = $this->hardwareBranch();
        $commerceA = $this->hardwareCommerce($orderA, $branch);
        $commerceB = $this->hardwareCommerce($orderB, $branch);

        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerceA->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $orderA->order_id,
            'idempotency_key' => $commerceA->idempotency_key,
            'state' => HardwareFulfilmentState::ReadyForFulfilment,
            'support_order_id' => $orderA->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);
        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerceB->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $orderB->order_id,
            'idempotency_key' => $commerceB->idempotency_key,
            'state' => HardwareFulfilmentState::SerialsAllocated,
            'support_order_id' => $orderB->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);

        $gate = app(HardwareOrderRefundCaseGate::class);
        $this->expectException(ValidationException::class);
        $gate->assertMayCreateRefund($orderA, []);
    }

    public function test_create_page_flags_hardware_order_and_disables_submit(): void
    {
        [$agent, $order] = $this->agentWithOrder('RDE318805');

        $response = $this->actingAs($agent)
            ->get(route('refunds.create', ['order' => $order->id]));

        $response->assertOk();
        $response->assertSee('controlled case workflow required', false);
        $response->assertSee('disabled', false);
    }

    private function hardwareBranch(): InventoryBranch
    {
        return InventoryBranch::query()->create([
            'code' => 'BR-REFUND-GATE',
            'name' => 'Refund gate branch',
            'is_active' => true,
        ]);
    }

    private function hardwareCommerce(Order $order, InventoryBranch $branch): CommerceOrder
    {
        return CommerceOrder::query()->create([
            'order_no' => 'CO-'.$order->order_id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => (string) $order->order_id,
            'idempotency_key' => 'ec-gate-'.$order->id,
            'payload_hash' => hash('sha256', (string) $order->id),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);
    }
}
