<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\ServiceCaseSlaStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Remark;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareFulfilmentServiceCaseSyncService;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class HardwareFulfilmentServiceCaseSyncTest extends TestCase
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

    public function test_awb_assigned_sync_copies_serial_advances_incident_and_clears_overdue_ro(): void
    {
        [$order, $incident, $fulfilment] = $this->stuckHardwareCase('RBP3386', 'SN-RBP3386-1');

        $incident->forceFill(['created_at' => now()->subDays(5)])->save();
        $this->assertSame(ServiceCaseSlaStatus::Overdue, $incident->fresh()->slaStatus());

        $result = app(HardwareFulfilmentServiceCaseSyncService::class)->sync($fulfilment, persist: true);

        $this->assertTrue($result['copied_serial']);
        $this->assertSame('SN-RBP3386-1', $order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
        $this->assertSame(ServiceCaseSlaStatus::WithinSla, $incident->fresh()->slaStatus());
        $this->assertSame(1, Remark::query()->where('remarkable_id', $incident->id)->where('body', HardwareFulfilmentServiceCaseSyncService::NOTE_BODY)->count());
    }

    public function test_sync_is_idempotent_and_does_not_duplicate_notes(): void
    {
        [$order, $incident, $fulfilment] = $this->stuckHardwareCase('RBP3007', 'SN-RBP3007-1');
        $sync = app(HardwareFulfilmentServiceCaseSyncService::class);

        $sync->sync($fulfilment, persist: true);
        $firstUpdatedAt = $incident->fresh()->updated_at?->toJSON();
        $sync->sync($fulfilment->fresh(), persist: true);

        $this->assertSame('SN-RBP3007-1', $order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
        $this->assertSame(1, Remark::query()->where('remarkable_id', $incident->id)->where('body', HardwareFulfilmentServiceCaseSyncService::NOTE_BODY)->count());
        $this->assertSame($firstUpdatedAt, $incident->fresh()->updated_at?->toJSON());
    }

    public function test_safety_guard_does_not_overwrite_other_incident_status_or_existing_serial(): void
    {
        [$order, $incident, $fulfilment] = $this->stuckHardwareCase('RBP3594', 'SN-RBP3594-1');
        $order->forceFill(['serial_number' => 'KEEP-SERIAL'])->save();
        $incident->forceFill(['status' => IncidentStatus::InProgress])->save();

        $closedOrder = $this->supportOrder('RBP3212');
        $closedIncident = $this->incident($closedOrder, IncidentStatus::Closed);
        $closedFulfilment = $this->fulfilment($closedOrder, HardwareFulfilmentState::AwbAssigned, 'SN-RBP3212-1');

        $sync = app(HardwareFulfilmentServiceCaseSyncService::class);
        $sync->sync($fulfilment->fresh(), persist: true);
        $sync->sync($closedFulfilment, persist: true);

        $this->assertSame('KEEP-SERIAL', $order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::InProgress, $incident->fresh()->status);
        $this->assertSame(0, Remark::query()->where('remarkable_id', $incident->id)->count());

        $this->assertSame('SN-RBP3212-1', $closedOrder->fresh()->serial_number);
        $this->assertSame(IncidentStatus::Closed, $closedIncident->fresh()->status);
        $this->assertSame(0, Remark::query()->where('remarkable_id', $closedIncident->id)->count());
    }

    public function test_dry_run_command_makes_zero_writes_and_apply_updates_matching_rows(): void
    {
        [$order, $incident] = $this->stuckHardwareCase('RBP3218', 'SN-RBP3218-1');
        $incident->forceFill(['created_at' => now()->subDays(3)])->save();

        $this->artisan('desk:sync-hf-awb-service-cases --dry-run')
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('RBP3218')
            ->expectsOutputToContain('Writes: 0')
            ->assertSuccessful();

        $this->assertNull($order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::AwaitingProductDetails, $incident->fresh()->status);
        $this->assertSame(0, Remark::query()->count());

        $this->artisan('desk:sync-hf-awb-service-cases')
            ->expectsOutputToContain('Writes: 0')
            ->assertSuccessful();

        $this->assertNull($order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::AwaitingProductDetails, $incident->fresh()->status);

        $this->artisan('desk:sync-hf-awb-service-cases --apply')
            ->expectsOutputToContain('Apply mode')
            ->expectsOutputToContain('RBP3218')
            ->assertSuccessful();

        $this->assertSame('SN-RBP3218-1', $order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
        $this->assertSame(ServiceCaseSlaStatus::WithinSla, $incident->fresh()->slaStatus());
    }

    public function test_workflow_awb_transition_hooks_sync_without_failing_assignment(): void
    {
        [$order, $incident, $fulfilment] = $this->stuckHardwareCase(
            'RBP3229',
            'SN-RBP3229-1',
            HardwareFulfilmentState::ShipmentCreated,
        );

        app(HardwareFulfilmentWorkflowService::class)->transition(
            $fulfilment,
            HardwareFulfilmentState::AwbAssigned,
            payload: ['reason' => 'hardware_awb_assigned'],
        );

        $this->assertSame(HardwareFulfilmentState::AwbAssigned, $fulfilment->fresh()->state);
        $this->assertSame('SN-RBP3229-1', $order->fresh()->serial_number);
        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
    }

    public function test_command_is_registered(): void
    {
        $this->assertSame(0, Artisan::call('desk:sync-hf-awb-service-cases', ['--help' => true]));
    }

    /**
     * @return array{0: Order, 1: Incident, 2: HardwareFulfilment}
     */
    private function stuckHardwareCase(
        string $orderId,
        string $serial,
        HardwareFulfilmentState $state = HardwareFulfilmentState::AwbAssigned,
    ): array {
        $order = $this->supportOrder($orderId);
        $incident = $this->incident($order, IncidentStatus::AwaitingProductDetails);
        $fulfilment = $this->fulfilment($order, $state, $serial);

        return [$order, $incident, $fulfilment];
    }

    private function supportOrder(string $orderId): Order
    {
        return Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => null,
            'product_name' => 'Hardware device',
            'device_model' => 'Hardware device',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '9811100001',
            'status' => 'active',
            'created_by' => $this->actor->id,
        ]);
    }

    private function incident(Order $order, IncidentStatus $status): Incident
    {
        return Incident::query()->create([
            'order_id' => $order->id,
            'order_record_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Cashfree,
            'title' => 'Hardware fulfilment '.$order->order_id,
            'description' => 'Hardware fulfilment service case.',
            'status' => $status,
            'created_by' => $this->actor->id,
            'updated_by' => $this->actor->id,
            'assigned_to_user_id' => $this->actor->id,
        ]);
    }

    private function fulfilment(Order $order, HardwareFulfilmentState $state, string $serial): HardwareFulfilment
    {
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$order->order_id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $order->order_id,
            'idempotency_key' => 'statutory:hf-awb-sync:'.$order->order_id,
            'payload_hash' => hash('sha256', $order->order_id),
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
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder->value,
            'source_id' => $order->order_id,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => $state,
            'support_order_id' => $order->id,
            'awb' => 'AWB-'.$order->order_id,
            'awb_assigned_at' => $state === HardwareFulfilmentState::ShipmentCreated ? null : now(),
            'metadata' => ['invoice_serials' => [$serial]],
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

        return $fulfilment->fresh(['serials']);
    }
}
