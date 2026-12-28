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

class Customer360HardwareDrawerPackageTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_rbp2946_shaped_hardware_drawer_returns_ok_with_live_package_status(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP2946',
            shipmentAttributes: [
                'awb' => '14112367185402',
                'provider_track_normalized' => 'pickup_queued',
                'provider_tracked_at' => now(),
                'last_scan_at' => null,
                'provider_edd_at' => null,
                'courier_name' => 'Delhivery',
            ],
        );

        $response = $this->actingAs($agent)->get(route('dashboard.service-cases.customer-360', $incident));

        $response->assertOk();
        $response->assertSee('c360-shipment-status', false);
        $response->assertSee('14112367185402', false);
        $response->assertSee('data-customer-360-section="hardware-fulfilment"', false);
    }

    public function test_hardware_drawer_with_populated_tracking_dates_formats_displays_without_error(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP-P30-74-FULL',
            shipmentAttributes: [
                'awb' => '77190077101',
                'provider_track_normalized' => 'in_transit',
                'provider_tracked_at' => now()->subHour(),
                'last_scan_at' => now()->subMinutes(30),
                'last_scan_activity' => 'In Transit',
                'last_scan_location' => 'Hub',
                'provider_edd_at' => now()->addDays(2),
            ],
        );

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Last scan', false)
            ->assertSee('data-c360-last-scan-toggle', false)
            ->assertSee('bi-truck', false)
            ->assertSee('In Transit · Hub', false)
            ->assertSee('Shipment Timeline', false)
            ->assertSee('of 5 stages', false)
            ->assertSee('Current status', false)
            ->assertSee('Serial Assigned', false)
            ->assertDontSee('<details class="c360-last-scan-steps" open', false)
            ->assertDontSee('Hardware cannot start yet.', false)
            ->assertDontSee('Warehouse Steps', false)
            ->assertSee('EDD', false);
    }

    public function test_hardware_drawer_with_null_optional_tracking_fields_returns_ok(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP-P30-74-SPARSE',
            shipmentAttributes: [
                'awb' => '77190077102',
                'provider_track_normalized' => 'pickup_queued',
                'provider_tracked_at' => now(),
                'last_scan_at' => null,
                'last_scan_activity' => null,
                'provider_edd_at' => null,
                'tracking_url' => null,
            ],
        );

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('c360-shipment-status', false)
            ->assertDontSee('EDD', false);
    }

    public function test_hardware_drawer_without_shipment_record_still_returns_ok_when_no_awb(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP-P30-74-NOSHIP',
            createShipment: false,
        );

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('Live Package Status', false);
    }

    public function test_shiprocket_awb_without_tracking_url_renders_public_track_package_link(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP2705',
            shipmentAttributes: [
                'awb' => '7845 123/9',
                'provider' => 'shiprocket',
                'tracking_url' => null,
                'provider_track_normalized' => 'pickup_queued',
                'provider_tracked_at' => now()->subDays(5),
            ],
        );

        $response = $this->actingAs($agent)->get(route('dashboard.service-cases.customer-360', $incident));

        $response->assertOk();
        $response->assertSee('aria-label="Track package"', false);
        $response->assertSee('href="https://shiprocket.co/tracking/7845%20123%2F9"', false);
        $response->assertSee('c360-live-package-actions', false);
        $response->assertSee('justify-content-start', false);
        $response->assertDontSee('Warehouse Steps', false);
        $response->assertDontSee('<details class="mt-3">', false);
        $response->assertDontSee('<details class="mt-3" open', false);

        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('justify-content: flex-start;', $css);
        $this->assertStringNotContainsString(
            '[data-c360-stitch-card="shipment"] .d-flex.flex-wrap.gap-2.align-items-center {',
            $css,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\[aria-label="Live package status actions"\][\s\S]{0,240}justify-content:\s*space-between/',
            $css,
        );
    }

    public function test_external_courier_without_tracking_url_does_not_invent_a_shiprocket_link(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP2829',
            shipmentAttributes: [
                'awb' => 'EXT998877',
                'provider' => 'external',
                'tracking_url' => null,
                'provider_track_normalized' => 'in_transit',
                'provider_tracked_at' => now(),
            ],
        );

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('https://shiprocket.co/tracking/', false)
            ->assertDontSee('aria-label="Track package"', false);
    }

    public function test_cancelled_hardware_fulfilment_drawer_returns_ok(): void
    {
        [$agent, $incident] = $this->hardwareDrawerFixture(
            orderId: 'RBP-P30-74-CANCEL',
            fulfilmentState: HardwareFulfilmentState::CancelledPreShipment,
            shipmentAttributes: [
                'awb' => '77190077103',
                'provider_tracked_at' => now(),
            ],
        );

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('Cancelled before pickup — ready for refund / Radium Money')
            ->assertDontSee('Allocate a stock serial to continue.')
            ->assertDontSee('Allocate Serial');
    }

    /**
     * @param  array<string, mixed>  $shipmentAttributes
     * @return array{0: User, 1: Incident, 2?: HardwareFulfilment}
     */
    private function hardwareDrawerFixture(
        string $orderId,
        HardwareFulfilmentState $fulfilmentState = HardwareFulfilmentState::AwbAssigned,
        bool $createShipment = true,
        array $shipmentAttributes = [],
    ): array {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110 L1',
            'device_model' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '9123456700',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware drawer package tracking',
            'description' => 'Hardware drawer package tracking.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $orderId,
            'commerce_order_id' => $commerce->id,
            'support_order_id' => $order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => $fulfilmentState,
            'ingested_at' => now(),
        ]);

        if ($createShipment) {
            Shipment::query()->create(array_merge([
                'shipment_no' => 'HW-'.$orderId,
                'commerce_order_id' => $commerce->id,
                'hardware_fulfilment_id' => $fulfilment->id,
                'provider' => 'shiprocket',
                'status' => ShipmentStatus::AwbAssigned,
                'external_order_id' => 'ext-order-'.$orderId,
                'external_shipment_id' => 'ext-ship-'.$orderId,
                'awb' => $shipmentAttributes['awb'] ?? '77190077000',
                'idempotency_key' => 'hw:track:'.Str::uuid(),
                'correlation_id' => (string) Str::uuid(),
            ], $shipmentAttributes));
        }

        return [$agent, $incident, $fulfilment];
    }
}
