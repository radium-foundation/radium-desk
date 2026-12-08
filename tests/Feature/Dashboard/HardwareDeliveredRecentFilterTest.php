<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareReviewFollowupStatus;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\HardwareReviewFollowup;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    public function test_review_tab_lists_paid_hardware_orders_from_7_dec_2026_ist(): void
    {
        $agent = User::factory()->create(['is_active' => true, 'name' => 'Agent Priya']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->hardwareOrder(
            orderId: 'RDE360201',
            phone: '9811122233',
            name: 'Unbox Priya',
            serial: 'SN360PRIYA',
            createdAt: Carbon::parse('2026-12-07 11:00:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::Shipped,
            normalized: 'delivered',
        );
        $this->hardwareOrder(
            orderId: 'RDE360205',
            phone: '9811122277',
            name: 'Unbox Transit',
            serial: 'SN360TRANSIT',
            createdAt: Carbon::parse('2026-12-07 10:00:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::Shipped,
            normalized: 'in_transit',
        );
        $this->hardwareOrder(
            orderId: 'RDE360202',
            phone: '9811122244',
            name: 'Unbox Arun',
            serial: 'SN360ARUN',
            createdAt: Carbon::parse('2026-12-07 09:00:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::ReadyForFulfilment,
            normalized: null,
        );
        $this->hardwareOrder(
            orderId: 'RDE360203',
            phone: '9811122255',
            name: 'Unbox Old',
            serial: 'SN360OLD',
            createdAt: Carbon::parse('2026-12-06 23:00:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::Shipped,
            normalized: 'delivered',
        );
        $unpaid = $this->hardwareOrder(
            orderId: 'RDE360204',
            phone: '9811122266',
            name: 'Unbox Unpaid',
            serial: 'SN360UNPAID',
            createdAt: Carbon::parse('2026-12-07 12:00:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::ReadyForFulfilment,
            normalized: null,
            paymentStatus: 'pending',
        );
        $this->hardwareOrder(
            orderId: 'RDE360206',
            phone: '9811122288',
            name: 'Unbox Cancelled',
            serial: 'SN360CANCEL',
            createdAt: Carbon::parse('2026-12-07 12:30:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::CancelledPreShipment,
            normalized: null,
        );
        $dismissed = $this->hardwareOrder(
            orderId: 'RDE360207',
            phone: '9811122299',
            name: 'Unbox Dismissed',
            serial: 'SN360DONE',
            createdAt: Carbon::parse('2026-12-07 13:00:00', 'Asia/Kolkata'),
            state: HardwareFulfilmentState::Shipped,
            normalized: 'delivered',
        );
        HardwareReviewFollowup::query()->create([
            'hardware_fulfilment_id' => $dismissed->id,
            'order_id' => $dismissed->support_order_id,
            'status' => HardwareReviewFollowupStatus::Dismissed,
            'dismissed_at' => now(),
        ]);

        $rows = $this->actingAs($agent)->getJson(route('dashboard.hardware.rows', [
            'hw_filter' => 'review',
        ]));

        $rows->assertOk()
            ->assertJsonPath('filter', 'review')
            ->assertJsonPath('filter_counts.review', 3);

        $html = (string) $rows->json('rows_html');
        $this->assertStringContainsString('RDE360201', $html);
        $this->assertStringContainsString('RDE360205', $html);
        $this->assertStringContainsString('RDE360202', $html);
        $this->assertStringNotContainsString('RDE360203', $html);
        $this->assertStringNotContainsString('RDE360204', $html);
        $this->assertStringNotContainsString('RDE360206', $html);
        $this->assertStringNotContainsString('RDE360207', $html);
        $this->assertLessThan(strpos($html, 'RDE360205'), strpos($html, 'RDE360201'));
        $this->assertLessThan(strpos($html, 'RDE360202'), strpos($html, 'RDE360205'));
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'dashboard-hardware-status-pill'));
        $this->assertStringContainsString('data-hardware-review-claim', $html);
        $this->assertStringNotContainsString('data-hardware-review-dismiss', $html);
        $this->assertNotNull($unpaid);

        $alias = $this->actingAs($agent)->getJson(route('dashboard.hardware.rows', [
            'hw_filter' => 'delivered_7d',
        ]));
        $alias->assertOk()->assertJsonPath('filter', 'review');
        $this->assertStringContainsString('RDE360201', (string) $alias->json('rows_html'));
        $this->assertStringNotContainsString('RDE360203', (string) $alias->json('rows_html'));

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'RDE360201']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'SN360PRIYA']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360205', false);

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => '9811122233']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);

        $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'review', 'q' => 'Unbox Priya']))
            ->assertOk()
            ->assertSee('RDE360201', false)
            ->assertDontSee('RDE360202', false);
    }

    private function hardwareOrder(
        string $orderId,
        string $phone,
        string $name,
        string $serial,
        Carbon $createdAt,
        HardwareFulfilmentState $state,
        ?string $normalized,
        string $paymentStatus = 'paid',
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
            'idempotency_key' => 'statutory:p40:review:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => $paymentStatus,
            'currency' => 'INR',
            'ordered_at' => $createdAt,
            'received_at' => $createdAt,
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
            'ingested_at' => $createdAt,
            'shipped_at' => $state === HardwareFulfilmentState::Shipped ? $createdAt : null,
        ]);
        $fulfilment->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        HardwareFulfilmentSerial::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'line_no' => 1,
            'position' => 1,
            'serial_number' => $serial,
            'status' => HardwareFulfilmentSerialStatus::Allocated,
            'allocated_at' => $createdAt,
        ]);

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware review',
            'description' => 'Hardware review.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        if ($normalized !== null) {
            Shipment::query()->create([
                'shipment_no' => 'HW-'.$orderId,
                'commerce_order_id' => $commerce->id,
                'hardware_fulfilment_id' => $fulfilment->id,
                'provider' => 'shiprocket',
                'status' => ShipmentStatus::AwbAssigned,
                'awb' => 'AWB'.$orderId,
                'courier_name' => 'Delhivery',
                'provider_track_normalized' => $normalized,
                'provider_delivered_at' => $normalized === 'delivered' ? $createdAt : null,
                'idempotency_key' => 'ship:'.$orderId,
                'correlation_id' => (string) Str::uuid(),
            ]);
        }

        return $fulfilment->fresh();
    }
}
