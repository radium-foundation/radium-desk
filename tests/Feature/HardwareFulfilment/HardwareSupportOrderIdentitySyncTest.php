<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareSupportOrderIdentitySyncService;
use App\Services\IncidentReferenceService;
use App\Services\ServiceCaseCloseRequirementService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class HardwareSupportOrderIdentitySyncTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->actor = User::factory()->create([
            'email' => 'superadmin@radium.local',
            'is_active' => true,
        ]);
        $this->actor->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
    }

    public function test_repair_command_updates_stale_post_rto_serial_and_blank_product_fields(): void
    {
        [$order, $fulfilment, $incident] = $this->postRtoClosedCase(
            orderId: 'RBP3007',
            orderSerial: '11070255',
            replacementSerial: '11098738',
        );

        $this->assertNull($order->fresh()->product_name);
        $this->assertNull($order->fresh()->device_model);

        Artisan::call('desk:hardware-sync-support-orders', [
            '--dry-run' => true,
            '--order' => 'RBP3007',
        ]);

        $this->assertSame('11070255', $order->fresh()->serial_number);

        Artisan::call('desk:hardware-sync-support-orders', [
            '--apply' => true,
            '--order' => 'RBP3007',
        ]);

        $order = $order->fresh();
        $this->assertSame('11098738', $order->serial_number);
        $this->assertSame('Mantra MFS110 L1', $order->product_name);
        $this->assertSame('Mantra', $order->device_model);
        $this->assertNotNull(
            AuditLog::query()->where('event', HardwareSupportOrderIdentitySyncService::AUDIT_EVENT_SERIAL_SYNC)->first()
        );

        Artisan::call('desk:hardware-sync-support-orders', [
            '--apply' => true,
            '--order' => 'RBP3007',
        ]);
        $this->assertSame('11098738', $order->fresh()->serial_number);
    }

    public function test_close_requirement_allows_inventory_matched_hardware_serial_without_ira_rules(): void
    {
        [$order, $fulfilment] = $this->allocatedHardwareCase('RBP3401', '99887766');
        $incident = $this->incident($order);

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident->fresh(['order']),
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertSame([], $messages);
        $this->assertTrue(
            app(HardwareSupportOrderIdentitySyncService::class)->supportOrderSerialTrustedByDeskInventory($order->fresh())
        );
        $this->assertSame('RBP3401', $fulfilment->source_id);
    }

    public function test_close_requirement_still_blocks_rd_service_suspicious_serial(): void
    {
        $order = Order::query()->create([
            'order_id' => 'RD-DEVICE-3',
            'serial_number' => '54SAXXC5514586',
            'product_name' => 'Morpho',
            'device_model' => 'MSO1300',
            'status' => 'active',
            'created_by' => $this->actor->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'order_record_id' => $order->id,
            'reference_no' => 'RD-CLOSE-TEST',
            'category' => 'General',
            'source' => IncidentSource::Internal,
            'title' => 'RD serial gate',
            'description' => 'Test',
            'status' => IncidentStatus::Open,
            'created_by' => $this->actor->id,
            'updated_by' => $this->actor->id,
        ]);

        $messages = app(ServiceCaseCloseRequirementService::class)->validate(
            incident: $incident->fresh(['order']),
            serialNumberUnavailable: false,
            referenceNumberUnavailable: false,
        );

        $this->assertSame(
            'Serial number must be verified or corrected before closing this service case.',
            $messages['serial_number'] ?? null,
        );
    }

    /**
     * @return array{0: Order, 1: HardwareFulfilment, 2: Incident}
     */
    private function postRtoClosedCase(string $orderId, string $orderSerial, string $replacementSerial): array
    {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => $orderSerial,
            'product_name' => null,
            'device_model' => null,
            'status' => 'active',
            'customer_name' => 'Buyer',
            'created_by' => $this->actor->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'hf-sync:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::Invoiced,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'support_order_id' => $order->id,
            'received_at' => now(),
        ]);

        CommerceOrderItem::query()->create([
            'commerce_order_id' => $commerce->id,
            'line_no' => 1,
            'sku' => 'RBMFS110L1',
            'catalog_sku' => 'MFS110',
            'model_id' => 946,
            'shipping_line_kind' => 'physical_merchandise',
            'requires_shipping' => true,
            'description' => 'Mantra MFS110 L1',
            'qty' => 1,
            'unit_price' => 2549,
            'gst_percentage' => 18,
            'taxable_value' => 2160.17,
            'tax_total' => 388.83,
            'line_total' => 2549,
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::RtoReplacementClosed,
            'support_order_id' => $order->id,
            'metadata' => [
                'replacement_serial' => $replacementSerial,
                'invoice_serials' => [$orderSerial],
            ],
            'ingested_at' => now(),
        ]);

        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'line_no' => 1,
            'position' => 2,
            'serial_number' => $replacementSerial,
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $incident = $this->incident($order);

        return [$order, $fulfilment, $incident];
    }

    /**
     * @return array{0: Order, 1: HardwareFulfilment}
     */
    private function allocatedHardwareCase(string $orderId, string $serial): array
    {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => $serial,
            'product_name' => null,
            'device_model' => null,
            'status' => 'active',
            'created_by' => $this->actor->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'hf-trust:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::Invoiced,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'support_order_id' => $order->id,
            'received_at' => now(),
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'support_order_id' => $order->id,
            'awb_assigned_at' => now(),
            'ingested_at' => now(),
        ]);

        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'line_no' => 1,
            'position' => 1,
            'serial_number' => $serial,
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now(),
        ]);

        return [$order, $fulfilment];
    }

    private function incident(Order $order): Incident
    {
        return Incident::query()->create([
            'order_id' => $order->id,
            'order_record_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Cashfree,
            'title' => 'Hardware '.$order->order_id,
            'description' => 'Test case',
            'status' => IncidentStatus::Open,
            'created_by' => $this->actor->id,
            'updated_by' => $this->actor->id,
            'assigned_to_user_id' => $this->actor->id,
        ]);
    }
}
