<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Support\AppDateFormatter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360ShipmentJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_customer_360_renders_five_step_shipment_journey_for_a_hardware_order(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $deliveredAt = Carbon::parse('2026-12-06 14:30:00', 'Asia/Kolkata');

        $incident = $this->hardwareIncident(
            agent: $agent,
            orderId: 'RDE360301',
            serial: 'SN360JOURNEY',
            awb: 'AWB360301',
            deliveredAt: $deliveredAt,
        );

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSeeInOrder([
                'Shipment details',
                'Ordered',
                'Serial',
                'SN360JOURNEY',
                'Shipped',
                'Delhivery',
                'AWB360301',
                'https://shiprocket.co/tracking/AWB360301',
                'Out for Delivery',
                'Delivered',
                AppDateFormatter::datetime($deliveredAt),
                'Recent conversations',
            ])
            ->assertSee('data-c360-shipment-journey', false)
            ->assertSee('Shipment Timeline', false)
            ->assertSee('of 5 stages', false)
            ->assertSee('Current status', false)
            ->assertSee('data-c360-last-scan-toggle', false)
            ->assertDontSee('<details class="c360-last-scan-steps" open', false)
            ->assertSee('bi-chevron-down', false)
            ->assertSee('bi-check-circle', false)
            ->assertSee('data-c360-shipment-step="delivered"', false)
            ->assertSee('data-c360-shipment-state="current"', false)
            ->assertSee('aria-label="Send Review"', false)
            ->assertSee('>Review</button>', false)
            ->assertDontSee('Shipment Journey', false)
            ->assertDontSee('Warehouse Steps', false)
            ->assertDontSee('Hardware cannot start yet.', false)
            ->assertDontSee('dashboard-hardware-status', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'data-c360-shipment-journey'));
    }

    public function test_customer_360_omits_shipment_journey_on_a_service_case_without_hardware(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'CASE360302',
            'product_name' => 'DSC support',
            'device_model' => 'Service',
            'customer_name' => 'Service Customer',
            'customer_phone' => '9810099988',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Service only case',
            'description' => 'No hardware fulfilment.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('data-c360-shipment-journey', false)
            ->assertDontSee('Shipment Journey', false)
            ->assertSee('Recent conversations', false);
    }

    private function hardwareIncident(
        User $agent,
        string $orderId,
        string $serial,
        string $awb,
        Carbon $deliveredAt,
    ): Incident {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Journey Buyer',
            'customer_phone' => '9810033333',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware journey',
            'description' => 'Hardware journey.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:p36:journey:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'customer_name' => 'Journey Buyer',
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $orderId,
            'commerce_order_id' => $commerce->id,
            'support_order_id' => $order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::Shipped,
            'ingested_at' => now()->subDays(5),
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
            'awb' => $awb,
            'courier_name' => 'Delhivery',
            'provider_track_normalized' => 'delivered',
            'provider_delivered_at' => $deliveredAt,
            'last_scan_activity' => 'Delivered',
            'idempotency_key' => 'ship:journey:'.$orderId,
            'correlation_id' => (string) Str::uuid(),
        ]);

        return $incident;
    }
}
