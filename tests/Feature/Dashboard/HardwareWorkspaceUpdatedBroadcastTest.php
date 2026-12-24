<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentState;
use App\Events\Dashboard\HardwareWorkspaceUpdated;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareWorkspaceUpdatedBroadcastTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
    }

    public function test_state_change_broadcasts_compact_json_to_online_hardware_admins(): void
    {
        Event::fake([HardwareWorkspaceUpdated::class]);
        $admin = $this->onlineAdmin();
        $this->seedCatalog();
        $fulfilment = $this->fulfilment('RDE990101', HardwareFulfilmentState::Ingested);

        app(HardwareFulfilmentWorkflowService::class)->transition(
            $fulfilment,
            HardwareFulfilmentState::ReadyForFulfilment,
            payload: ['reason' => 'isolated_ready_for_fulfilment'],
        );

        Event::assertDispatched(HardwareWorkspaceUpdated::class, function (HardwareWorkspaceUpdated $event) use ($admin, $fulfilment): bool {
            $payload = $event->broadcastWith();
            $encoded = json_encode($payload);

            return $event->recipient->is($admin)
                && $event->broadcastAs() === 'HardwareWorkspaceUpdated'
                && $payload === [
                    'fulfilment_id' => $fulfilment->id,
                    'source_id' => 'RDE990101',
                    'reason' => 'isolated_ready_for_fulfilment',
                    'updated_at' => $payload['updated_at'],
                ]
                && ! array_key_exists('html', $payload)
                && is_string($encoded)
                && ! str_contains($encoded, '<');
        });
    }

    public function test_mark_shipped_transition_broadcasts_ready_for_pickup_reason(): void
    {
        Event::fake([HardwareWorkspaceUpdated::class]);
        $this->onlineAdmin();
        $this->seedCatalog();
        $fulfilment = $this->fulfilment('RDE990104', HardwareFulfilmentState::AwbAssigned, awb: 'AWB990104');
        $fulfilment->forceFill(['provider_awb' => 'AWB990104'])->save();
        $shipment = Shipment::query()->where('hardware_fulfilment_id', $fulfilment->id)->first();
        if ($shipment !== null) {
            $shipment->forceFill(['awb' => 'AWB990104'])->save();
        }

        app(HardwareFulfilmentWorkflowService::class)->markShipped($fulfilment->fresh(['shipment']), 'user', 1);

        Event::assertDispatched(HardwareWorkspaceUpdated::class, function (HardwareWorkspaceUpdated $event) use ($fulfilment): bool {
            return $event->broadcastWith()['fulfilment_id'] === $fulfilment->id
                && $event->broadcastWith()['reason'] === 'isolated_mark_shipped';
        });
    }

    public function test_broadcast_is_skipped_when_the_flag_is_off_or_the_user_is_offline(): void
    {
        Event::fake([HardwareWorkspaceUpdated::class]);
        config(['dashboard.hardware_workspace_broadcast_enabled' => false]);
        $this->onlineAdmin();
        $this->seedCatalog();
        $fulfilment = $this->fulfilment('RDE990102', HardwareFulfilmentState::Ingested);

        app(HardwareFulfilmentWorkflowService::class)->transition(
            $fulfilment,
            HardwareFulfilmentState::ReadyForFulfilment,
        );

        Event::assertNotDispatched(HardwareWorkspaceUpdated::class);

        config(['dashboard.hardware_workspace_broadcast_enabled' => true]);
        DB::table('sessions')->delete();
        $offline = User::factory()->create(['is_active' => true]);
        $offline->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $second = $this->fulfilment('RDE990103', HardwareFulfilmentState::Ingested);

        app(HardwareFulfilmentWorkflowService::class)->transition(
            $second,
            HardwareFulfilmentState::CancelledPreShipment,
            payload: ['reason' => 'pre_shipment_cancelled'],
        );

        Event::assertNotDispatched(HardwareWorkspaceUpdated::class);
    }

    private function onlineAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        DB::table('sessions')->insert([
            'id' => 'p18-'.$admin->id,
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->getTimestamp(),
        ]);

        return $admin;
    }
}
