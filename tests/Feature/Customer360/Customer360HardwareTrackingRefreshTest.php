<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Jobs\Shipping\RefreshShipmentProviderTrackJob;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360HardwareTrackingRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_authorized_operate_user_queues_refresh_and_writes_audit_event(): void
    {
        Queue::fake();

        [$operateUser, $incident, $shipment] = $this->fixture();

        $response = $this->actingAs($operateUser)->postJson(
            route('dashboard.service-cases.customer-360.hardware-tracking-refresh', $incident),
        );

        $response->assertAccepted();
        Queue::assertPushed(RefreshShipmentProviderTrackJob::class, fn (RefreshShipmentProviderTrackJob $job) => $job->shipmentId === $shipment->id);

        $event = ShipmentEvent::query()
            ->where('shipment_id', $shipment->id)
            ->where('activity', 'agent_track_refresh')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('desk', $event->source);
        $this->assertSame($operateUser->id, $event->payload['requested_by_user_id'] ?? null);
    }

    public function test_view_only_agent_cannot_refresh_tracking(): void
    {
        Queue::fake();
        [, $incident] = $this->fixture();
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agent->givePermissionTo('orders.view');

        $response = $this->actingAs($agent)->postJson(
            route('dashboard.service-cases.customer-360.hardware-tracking-refresh', $incident),
        );

        $response->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_cooldown_returns_429_without_duplicate_dispatch(): void
    {
        Queue::fake();
        [$operateUser, $incident, $shipment] = $this->fixture();
        $shipment->forceFill(['provider_tracked_at' => now()->subMinutes(20)])->save();

        $first = $this->actingAs($operateUser)->postJson(
            route('dashboard.service-cases.customer-360.hardware-tracking-refresh', $incident),
        );
        $first->assertAccepted();

        Queue::fake();

        $second = $this->actingAs($operateUser)->postJson(
            route('dashboard.service-cases.customer-360.hardware-tracking-refresh', $incident),
        );
        $second->assertStatus(429);
        Queue::assertNothingPushed();
    }

    /**
     * @return array{0: User, 1: Incident, 2: Shipment}
     */
    private function fixture(): array
    {
        $operateUser = User::factory()->create();
        $operateUser->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);

        $order = Order::factory()->create([
            'order_id' => 'RBP300771',
            'created_by' => $operateUser->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'title' => 'Hardware tracking test',
            'description' => 'Hardware tracking test',
            'category' => 'General',
            'source' => IncidentSource::Call,
            'status' => 'open',
            'created_by' => $operateUser->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$order->order_id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $order->order_id,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:'.$order->order_id,
            'payload_hash' => hash('sha256', $order->order_id),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $order->order_id,
            'commerce_order_id' => $commerce->id,
            'support_order_id' => $order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'ingested_at' => now(),
        ]);

        $shipment = Shipment::query()->create([
            'shipment_no' => 'HW-'.$order->order_id,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'ext-order-1',
            'external_shipment_id' => 'ext-ship-1',
            'awb' => '77190077100',
            'idempotency_key' => 'hw:track:'.Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
        ]);

        return [$operateUser, $incident, $shipment];
    }
}
