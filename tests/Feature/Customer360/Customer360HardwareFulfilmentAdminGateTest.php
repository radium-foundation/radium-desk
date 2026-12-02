<?php

namespace Tests\Feature\Customer360;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360HardwareFulfilmentAdminGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_sees_download_links_agent_does_not(): void
    {
        [$incident, $fulfilment, $labelUrl] = $this->labelReadyFixture();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $incident->forceFill(['assigned_to_user_id' => $agent->id])->save();

        $this->actingAs($admin)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('id="c360-hardware-label-download"', false)
            ->assertSee('data-c360-hardware-tracking-share', false);

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Live Package Status', false)
            ->assertDontSee('id="c360-hardware-label-download"', false)
            ->assertDontSee('data-c360-hardware-tracking-share', false);

        $this->actingAs($admin)
            ->get(route('inventory.hardware-fulfilments.label.download', $fulfilment))
            ->assertRedirect($labelUrl);

        $this->actingAs($agent)
            ->get(route('inventory.hardware-fulfilments.label.download', $fulfilment->fresh()))
            ->assertForbidden();
    }

    /**
     * @return array{0: Incident, 1: HardwareFulfilment, 2: string}
     */
    private function labelReadyFixture(): array
    {
        $creator = User::factory()->create(['is_active' => true]);
        $creator->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $labelUrl = 'https://courier.example/labels/p30-76.pdf';

        $order = Order::query()->create([
            'order_id' => 'RBP-P30-76-GATE',
            'product_name' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456701',
            'customer_email' => 'gate@example.com',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware admin gate',
            'description' => 'Hardware admin gate.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
            'assigned_to_user_id' => $creator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-GATE',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $order->order_id,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:gate',
            'payload_hash' => hash('sha256', 'gate'),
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
            'shipment_no' => 'HW-GATE',
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'ext-gate',
            'external_shipment_id' => 'shp-gate',
            'awb' => '77190077602',
            'label_url' => $labelUrl,
            'provider_track_normalized' => 'in_transit',
            'provider_tracked_at' => now(),
            'idempotency_key' => 'hw:track:'.Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
        ]);

        $fulfilment->forceFill([
            'state' => HardwareFulfilmentState::AwbAssigned,
            'shipment_id' => $shipment->id,
            'awb' => $shipment->awb,
        ])->save();

        return [$incident, $fulfilment, $labelUrl];
    }
}
