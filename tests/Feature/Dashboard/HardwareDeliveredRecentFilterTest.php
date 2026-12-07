<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HardwareDeliveredRecentFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_delivered_7d_returns_only_hardware_orders_delivered_in_the_last_seven_days(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $newest = $this->deliveredOrder(
            orderId: 'RDE360201',
            phone: '9811122233',
            name: 'Unbox Priya',
            serial: 'SN360PRIYA',
            deliveredAt: now()->subDay(),
        );
        $olderInWindow = $this->deliveredOrder(
            orderId: 'RDE360202',
            phone: '9811122244',
            name: 'Unbox Arun',
            serial: 'SN360ARUN',
            deliveredAt: now()->subDays(3),
        );
        $this->deliveredOrder(
            orderId: 'RDE360203',
            phone: '9811122255',
            name: 'Unbox Old',
            serial: 'SN360OLD',
            deliveredAt: now()->subDays(10),
        );
        $this->deliveredOrder(
            orderId: 'RDE360204',
            phone: '9811122266',
            name: 'Unbox Transit',
            serial: 'SN360TRANSIT',
            deliveredAt: now()->subDay(),
            normalized: 'in_transit',
            state: HardwareFulfilmentState::Shipped,
        );

        $rows = $this->actingAs($agent)->getJson(route('dashboard.hardware.rows', [
            'hw_filter' => 'delivered_7d',
        ]));

        $rows->assertOk();
        $html = (string) $rows->json('rows_html');
        $this->assertStringContainsString('RDE360201', $html);
        $this->assertStringContainsString('RDE360202', $html);
        $this->assertStringNotContainsString('RDE360203', $html);
        $this->assertStringNotContainsString('RDE360204', $html);
        $this->assertLessThan(strpos($html, 'RDE360202'), strpos($html, 'RDE360201'));
        $this->assertSame(2, $rows->json('filter_counts.delivered_7d'));

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'delivered_7d', 'q' => 'RDE360201']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'delivered_7d', 'q' => 'SN360PRIYA']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'delivered_7d', 'q' => '9811122233']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'delivered_7d', 'q' => 'Unbox Priya']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);

        $this->assertNotNull($newest);
        $this->assertNotNull($olderInWindow);
    }

    private function deliveredOrder(
        string $orderId,
        string $phone,
        string $name,
        string $serial,
        \DateTimeInterface $deliveredAt,
        string $normalized = 'delivered',
        HardwareFulfilmentState $state = HardwareFulfilmentState::Shipped,
    ): HardwareFulfilment {
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => $name,
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'statutory:p36:delivered:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
            'customer_name' => $name,
            'customer_phone' => $phone,
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => $state,
            'support_order_id' => $order->id,
            'ingested_at' => now()->subDays(8),
            'shipped_at' => now()->subDays(2),
        ]);

        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'line_no' => 1,
            'position' => 1,
            'serial_number' => $serial,
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => now()->subDays(4),
        ]);

        Shipment::query()->create([
            'shipment_no' => 'HW-'.$orderId,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'awb' => 'AWB'.$orderId,
            'courier_name' => 'Delhivery',
            'provider_track_normalized' => $normalized,
            'provider_delivered_at' => $normalized === 'delivered' ? $deliveredAt : null,
            'idempotency_key' => 'ship:'.$orderId,
            'correlation_id' => (string) Str::uuid(),
        ]);

        return $fulfilment;
    }
}
