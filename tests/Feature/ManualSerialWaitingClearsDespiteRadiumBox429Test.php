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
use App\Services\OrderSerialService;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Services\ServiceCaseAssignmentEligibilityService;
use Database\Seeders\DeviceModelSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualSerialWaitingClearsDespiteRadiumBox429Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(DeviceModelSeeder::class);
    }

    public function test_manual_valid_serial_clears_waiting_and_returns_action_required_when_radiumbox_reconciliation_required(): void
    {
        $admin = User::factory()->create(['name' => 'Jayram Kumar']);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $deviceModel = DeviceModel::query()->where('name', 'MFS110')->firstOrFail();

        $order = Order::query()->create([
            'order_id' => 'RB2837',
            'serial_number' => null,
            'device_model' => $deviceModel->name,
            'product_name' => $deviceModel->name,
            'device_model_id' => $deviceModel->id,
            'status' => 'active',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        app(RadiumBoxOrderEnrichmentSyncStore::class)->markReconciliationRequired(
            $order->id,
            'Too Many Attempts.',
        );

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Need corrected serial',
            'description' => 'Waiting for serial.',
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

        $this->assertSame(
            RadiumBoxEnrichmentSyncStatus::ReconciliationRequired,
            app(RadiumBoxOrderEnrichmentSyncStore::class)->status($order->id),
        );
        $this->assertFalse(
            app(ServiceCaseAssignmentEligibilityService::class)->passesValidationForOrder($order->fresh()),
        );

        app(OrderSerialService::class)->assignSerialNumber($order, '7881953', $admin);

        app(DashboardSnapshotStore::class)->forget();

        $freshOrder = $order->fresh();
        $freshIncident = $incident->fresh(['order', 'assignee.roles', 'activeWaitingState', 'supportAppointments']);

        $this->assertSame('7881953', $freshOrder->serial_number);
        $this->assertSame($admin->id, $freshOrder->serial_entered_by_user_id);
        $this->assertTrue(
            app(ServiceCaseAssignmentEligibilityService::class)->passesLocalIdentityValidationForOrder($freshOrder),
        );
        $this->assertTrue(
            app(ServiceCaseAssignmentEligibilityService::class)->passesValidationForOrder($freshOrder),
        );
        $this->assertNull($freshIncident->activeWaitingState);
        $this->assertSame(
            OperationQueue::ActionRequired,
            app(OperationsQueueClassifier::class)->classify($freshIncident),
        );
        $this->assertTrue(
            app(ServiceCaseAssignmentEligibilityService::class)->isReadyForReferenceEntry($freshOrder, $freshIncident),
        );
        $this->assertSame(
            RadiumBoxEnrichmentSyncStatus::ReconciliationRequired,
            app(RadiumBoxOrderEnrichmentSyncStore::class)->status($freshOrder->id),
        );
    }

    public function test_invalid_serial_stays_gated_when_radiumbox_returns_429(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $order = Order::query()->create([
            'order_id' => 'RB-INVALID-429',
            'serial_number' => '54SAXXC5514586',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $admin->id,
            'serial_entered_by_user_id' => $admin->id,
            'serial_entered_at' => now(),
        ]);

        app(RadiumBoxOrderEnrichmentSyncStore::class)->markFailed($order->id, 'Too Many Attempts.');

        $this->assertFalse(
            app(ServiceCaseAssignmentEligibilityService::class)->passesLocalIdentityValidationForOrder($order->fresh()),
        );
        $this->assertFalse(
            app(ServiceCaseAssignmentEligibilityService::class)->passesValidationForOrder($order->fresh()),
        );
    }
}
