<?php

namespace Tests\Feature;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\OperationQueue;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Enums\WaitingReason;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\IncidentReferenceService;
use App\Services\IncidentWaitingStateService;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Services\StuckSerialWaitingRepairService;
use Database\Seeders\DeviceModelSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RepairStuckSerialWaitingCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(DeviceModelSeeder::class);

        config([
            'cashfree.system_user_email' => 'superadmin@radium.local',
        ]);
    }

    public function test_dry_run_prints_order_ids_without_clearing_waiting(): void
    {
        [, $incident, $order] = $this->createStuckCase();

        $this->artisan('desk:repair-stuck-serial-waiting')
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('eligible: 1')
            ->expectsOutputToContain('repaired: 0')
            ->expectsOutputToContain('RB2837')
            ->assertSuccessful();

        $this->assertNotNull($incident->fresh(['activeWaitingState'])->activeWaitingState);
        $this->assertSame('RB2837', $order->order_id);
    }

    public function test_apply_clears_waiting_idempotently_and_returns_action_required(): void
    {
        [, $incident] = $this->createStuckCase();

        $this->artisan('desk:repair-stuck-serial-waiting', ['--apply' => true])
            ->expectsOutputToContain('eligible: 1')
            ->expectsOutputToContain('repaired: 1')
            ->assertSuccessful();

        app(DashboardSnapshotStore::class)->forget();

        $fresh = $incident->fresh(['order', 'assignee.roles', 'activeWaitingState', 'supportAppointments']);
        $this->assertNull($fresh->activeWaitingState);
        $this->assertSame(
            OperationQueue::ActionRequired,
            app(OperationsQueueClassifier::class)->classify($fresh),
        );
        $this->assertDatabaseHas('audit_logs', [
            'event' => StuckSerialWaitingRepairService::AUDIT_EVENT,
            'auditable_id' => $incident->id,
        ]);

        $this->artisan('desk:repair-stuck-serial-waiting', ['--apply' => true])
            ->expectsOutputToContain('eligible: 0')
            ->expectsOutputToContain('repaired: 0')
            ->assertSuccessful();
    }

    /**
     * @return array{0: User, 1: Incident, 2: Order}
     */
    private function createStuckCase(): array
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        User::factory()->create([
            'email' => 'superadmin@radium.local',
            'is_active' => true,
        ])->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $deviceModel = DeviceModel::query()->where('name', 'MFS110')->firstOrFail();

        $order = Order::query()->create([
            'order_id' => 'RB2837',
            'serial_number' => '7881953',
            'device_model' => $deviceModel->name,
            'product_name' => $deviceModel->name,
            'device_model_id' => $deviceModel->id,
            'status' => 'active',
            'created_by' => $admin->id,
            'serial_entered_by_user_id' => $admin->id,
            'serial_entered_at' => now(),
        ]);

        app(RadiumBoxOrderEnrichmentSyncStore::class)->markReconciliationRequired(
            $order->id,
            'Too Many Attempts.',
        );
        $order->forceFill([
            'radiumbox_sync_status' => RadiumBoxEnrichmentSyncStatus::ReconciliationRequired,
        ])->save();

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Stuck serial waiting',
            'description' => 'Valid serial still waiting.',
            'status' => IncidentStatus::Open,
            'assigned_to_user_id' => $admin->id,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        app(IncidentWaitingStateService::class)->start(
            incident: $incident,
            reason: WaitingReason::SerialNumber,
            actor: $admin,
        );

        return [$admin, $incident, $order];
    }
}
