<?php

namespace Tests\Feature;

use App\Enums\AssignmentOrigin;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\OperationQueue;
use App\Models\AuditLog;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\AlreadyWhitelistedUnlockService;
use App\Services\Dashboard\DashboardSnapshot;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\IncidentReferenceService;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\OrderTransactionService;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Services\ServiceCaseAssignmentService;
use App\Services\SettingService;
use Database\Seeders\DeviceModelSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AlreadyWhitelistedReadyQueueReentryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(DeviceModelSeeder::class);

        config([
            'service_case_assignment.automation_grace_period_enabled' => false,
            'service_case_assignment.round_robin_enabled' => true,
            'smart_assignment.enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(DashboardSnapshotStore::class)->forget();
        app(AlreadyWhitelistedUnlockService::class)->forget();

        parent::tearDown();
    }

    public function test_already_whitelisted_helper_is_strict(): void
    {
        $order = new Order(['transaction_id' => ' AW-RDS12629 ']);
        $this->assertTrue($order->isAlreadyWhitelistedRef());

        $order->transaction_id = 'aw-rds12629';
        $this->assertTrue($order->isAlreadyWhitelistedRef());

        $order->transaction_id = 'OEM-12345';
        $this->assertFalse($order->isAlreadyWhitelistedRef());

        $order->transaction_id = null;
        $this->assertFalse($order->isAlreadyWhitelistedRef());
    }

    public function test_untouched_open_aw_order_stays_completed_and_does_not_flood_ready_queue(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('aw-admin@radium.local', 'Avinash Jha');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($admin, $admin, 'AW-RDS12629');

        $classifier = app(OperationsQueueClassifier::class);

        $this->assertTrue($incident->order->isAlreadyWhitelistedRef());
        $this->assertTrue($incident->order->isTransactionLocked());
        $this->assertTrue($classifier->isCompleted($incident));
        $this->assertSame(OperationQueue::Completed, $classifier->classify($incident));
        $this->assertFalse($classifier->matchesMyWork($incident, $admin));
        $this->assertFalse($this->inAdminReady($incident));
        $this->assertFalse($this->inMyWork($incident, $admin));
    }

    public function test_assigning_open_aw_case_to_rd_admin_unlocks_ready_queue_and_my_work_with_amber_badge(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $avinash = $this->createAdmin('avinash-aw@radium.local', 'Avinash Jha');
        $shipra = $this->createOperationsAdmin('shipra-aw@radium.local', 'Shipra');
        $dileep = $this->createAdmin('dileep-aw@radium.local', 'Dileep Sen');
        $jayram = $this->createAgent('jayram-aw@radium.local', 'Jayram Kumar');
        $this->configureShiftAdmin($avinash->id);

        foreach ([$avinash, $shipra, $dileep] as $rdAdmin) {
            $incident = $this->createOpenAwCase($jayram, $jayram, 'AW-RDS'.uniqid());

            $this->assertFalse($this->inAdminReady($incident));

            $incident = app(ServiceCaseAssignmentService::class)->reassign($incident, $rdAdmin, $jayram);
            $fresh = $incident->fresh(['order', 'assignee.roles']);

            $this->assertTrue(
                app(AlreadyWhitelistedUnlockService::class)->isUnlockedForFreshRd($fresh),
                $rdAdmin->name.' assignment should auto-unlock AW-* for fresh RD',
            );
            $this->assertFalse(app(OperationsQueueClassifier::class)->isCompleted($fresh));
            $this->assertSame(OperationQueue::ActionRequired, app(OperationsQueueClassifier::class)->classify($fresh));
            $this->assertTrue(app(OperationsQueueClassifier::class)->matchesMyWork($fresh, $rdAdmin));
            $this->assertTrue(app(ServiceCaseAssignmentService::class)->isVisibleInAdminReadyQueue($fresh));
            $this->assertTrue($this->inAdminReady($fresh));
            $this->assertTrue($this->inMyWork($fresh, $rdAdmin));

            $this->assertDatabaseHas('audit_logs', [
                'event' => AlreadyWhitelistedUnlockService::AW_UNLOCKED_FOR_RD_EVENT,
                'auditable_type' => $fresh->getMorphClass(),
                'auditable_id' => $fresh->id,
            ]);

            $unlockLog = AuditLog::query()
                ->where('event', AlreadyWhitelistedUnlockService::AW_UNLOCKED_FOR_RD_EVENT)
                ->where('auditable_id', $fresh->id)
                ->latest('id')
                ->first();

            $this->assertSame('assigned_to_rd_admin', $unlockLog?->new_values['trigger'] ?? null);
            $this->assertSame($fresh->order->transaction_id, $unlockLog?->new_values['prior_transaction_id'] ?? null);

            $rowHtml = view('dashboard.partials.service-case-row', [
                'serviceCase' => $fresh,
                'canManageTransactions' => true,
                'canSelectRows' => true,
                'commercialState' => null,
            ])->render();

            $priorLabel = 'Prior: '.$fresh->order->transaction_id;
            $this->assertStringContainsString('data-aw-prior-badge', $rowHtml);
            $this->assertStringContainsString('high-priority-dot--aw-prior', $rowHtml);
            $this->assertStringContainsString('dashboard-aw-prior-badge', $rowHtml);
            $this->assertStringNotContainsString('high-priority-dot--combined', $rowHtml);
            $this->assertStringContainsString('title="'.$priorLabel.'"', $rowHtml);
            $this->assertStringContainsString('aria-label="'.$priorLabel.'"', $rowHtml);
            $this->assertStringContainsString('visually-hidden">'.$priorLabel.'</span>', $rowHtml);
            $this->assertSame(1, $this->priorityDotCount($rowHtml));
        }
    }

    public function test_high_priority_only_ready_queue_row_renders_single_red_dot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('hp-only@radium.local', 'Avinash Jha');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($admin, $admin, 'OEM-HP-ONLY-1');
        $incident->forceFill(['high_priority' => true])->save();
        $fresh = $incident->fresh(['order', 'assignee.roles']);

        $rowHtml = view('dashboard.partials.service-case-row', [
            'serviceCase' => $fresh,
            'canManageTransactions' => true,
            'canSelectRows' => true,
            'commercialState' => null,
        ])->render();

        $this->assertStringContainsString('data-bs-title="High Priority"', $rowHtml);
        $this->assertStringContainsString('aria-label="High Priority"', $rowHtml);
        $this->assertStringNotContainsString('data-aw-prior-badge', $rowHtml);
        $this->assertStringNotContainsString('high-priority-dot--aw-prior', $rowHtml);
        $this->assertStringNotContainsString('high-priority-dot--combined', $rowHtml);
        $this->assertSame(1, $this->priorityDotCount($rowHtml));
    }

    public function test_high_priority_and_unlocked_aw_ready_queue_row_renders_single_purple_dot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('hp-aw@radium.local', 'Avinash Jha');
        $jayram = $this->createAgent('jayram-hp-aw@radium.local', 'Jayram Kumar');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($jayram, $jayram, 'AW-RDSHPAW');
        $incident->forceFill(['high_priority' => true])->save();

        $incident = app(ServiceCaseAssignmentService::class)->reassign($incident, $admin, $jayram);
        $fresh = $incident->fresh(['order', 'assignee.roles']);

        $this->assertTrue(app(AlreadyWhitelistedUnlockService::class)->isUnlockedForFreshRd($fresh));

        $combinedLabel = 'High Priority · Prior: '.$fresh->order->transaction_id;
        $rowHtml = view('dashboard.partials.service-case-row', [
            'serviceCase' => $fresh,
            'canManageTransactions' => true,
            'canSelectRows' => true,
            'commercialState' => null,
        ])->render();

        $this->assertStringContainsString('data-aw-prior-badge', $rowHtml);
        $this->assertStringContainsString('high-priority-dot--combined', $rowHtml);
        $this->assertStringNotContainsString('high-priority-dot--aw-prior', $rowHtml);
        $this->assertStringContainsString('title="'.$combinedLabel.'"', $rowHtml);
        $this->assertStringContainsString('aria-label="'.$combinedLabel.'"', $rowHtml);
        $this->assertStringContainsString('visually-hidden">'.$combinedLabel.'</span>', $rowHtml);
        $this->assertSame(1, $this->priorityDotCount($rowHtml));
    }

    public function test_support_reassignment_does_not_auto_unlock_aw_order(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('aw-support-admin@radium.local', 'Avinash Jha');
        $jayram = $this->createAgent('jayram-keep@radium.local', 'Jayram Kumar');
        $vanshika = $this->createAgent('vanshika-aw@radium.local', 'Vanshika Baniwal');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($jayram, $jayram, 'AW-RDSKEEP');
        $incident = app(ServiceCaseAssignmentService::class)->reassign($incident, $vanshika, $jayram);
        $fresh = $incident->fresh(['order', 'assignee.roles']);

        $this->assertFalse(app(AlreadyWhitelistedUnlockService::class)->isUnlockedForFreshRd($fresh));
        $this->assertTrue(app(OperationsQueueClassifier::class)->isCompleted($fresh));
        $this->assertFalse($this->inAdminReady($fresh));
        $this->assertDatabaseMissing('audit_logs', [
            'event' => AlreadyWhitelistedUnlockService::AW_UNLOCKED_FOR_RD_EVENT,
            'auditable_id' => $fresh->id,
        ]);
    }

    public function test_explicit_unlock_for_fresh_rd_puts_open_aw_order_in_ready_queue(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('aw-unlock-admin@radium.local', 'Avinash Jha');
        $jayram = $this->createAgent('jayram-unlock@radium.local', 'Jayram Kumar');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($jayram, $jayram, 'AW-RDSUNLOCK');

        $this->actingAs($jayram)
            ->post(route('incidents.aw-unlock', $incident))
            ->assertForbidden();

        $this->actingAs($admin)
            ->from(route('dashboard'))
            ->post(route('incidents.aw-unlock', $incident))
            ->assertRedirect(route('dashboard'));

        $fresh = $incident->fresh(['order', 'assignee.roles']);

        $this->assertTrue(app(AlreadyWhitelistedUnlockService::class)->isUnlockedForFreshRd($fresh));
        $this->assertTrue(app(ServiceCaseAssignmentService::class)->isVisibleInAdminReadyQueue($fresh));
        $this->assertTrue($this->inAdminReady($fresh));
        $this->assertTrue(app(OperationsQueueClassifier::class)->matchesMyWork($fresh, $jayram));

        $unlockLog = AuditLog::query()
            ->where('event', AlreadyWhitelistedUnlockService::AW_UNLOCKED_FOR_RD_EVENT)
            ->where('auditable_id', $fresh->id)
            ->first();

        $this->assertSame('explicit_unlock', $unlockLog?->new_values['trigger'] ?? null);
        $this->assertSame('AW-RDSUNLOCK', $unlockLog?->new_values['prior_transaction_id'] ?? null);
        $this->assertSame($admin->id, $unlockLog?->new_values['actor_id'] ?? null);
    }

    public function test_admin_can_replace_unlocked_aw_ref_with_real_oem_ref_then_order_locks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('aw-replace-admin@radium.local', 'Avinash Jha');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($admin, $admin, 'AW-RDS12629');

        app(AlreadyWhitelistedUnlockService::class)->unlock(
            $incident,
            $admin,
            AlreadyWhitelistedUnlockService::TRIGGER_EXPLICIT,
        );

        $this->actingAs($admin)
            ->post(route('orders.transaction.store', $incident->order), [
                'transaction_id' => 'OEM-REAL-12629',
            ])
            ->assertRedirect(route('orders.show', $incident->order));

        $order = $incident->order->fresh();
        $freshIncident = $incident->fresh(['order']);

        $this->assertSame('OEM-REAL-12629', $order->transaction_id);
        $this->assertFalse($order->isAlreadyWhitelistedRef());
        $this->assertTrue($order->isTransactionLocked());
        $this->assertSame(IncidentStatus::Closed, $freshIncident->status);
        $this->assertTrue(app(OperationsQueueClassifier::class)->isCompleted($freshIncident));
        $this->assertFalse($this->inAdminReady($freshIncident));

        $assignedLog = AuditLog::query()
            ->where('event', 'service_reference.assigned')
            ->where('auditable_id', $order->id)
            ->latest('id')
            ->first();

        $this->assertSame('AW-RDS12629', $assignedLog?->old_values['transaction_id'] ?? null);
        $this->assertSame('AW-RDS12629', $assignedLog?->new_values['old_transaction_id'] ?? null);
        $this->assertSame('OEM-REAL-12629', $assignedLog?->new_values['new_transaction_id'] ?? null);
        $this->assertTrue((bool) ($assignedLog?->new_values['replaced_aw_ref'] ?? false));
    }

    public function test_non_aw_oem_refs_remain_strictly_locked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('aw-locked-admin@radium.local', 'Avinash Jha');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($admin, $admin, 'OEM-LOCKED-99');
        $fresh = $incident->fresh(['order', 'assignee.roles']);

        $this->assertFalse($fresh->order->isAlreadyWhitelistedRef());
        $this->assertTrue(app(OperationsQueueClassifier::class)->isCompleted($fresh));

        $this->actingAs($admin)
            ->post(route('incidents.aw-unlock', $fresh))
            ->assertSessionHasErrors('incident');

        $this->expectException(ValidationException::class);

        app(OrderTransactionService::class)->assignTransactionId(
            $fresh->order,
            'OEM-OTHER-99',
            $admin,
            broadcast: false,
        );
    }

    public function test_unlocked_aw_order_cannot_be_replaced_with_another_aw_ref(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00', 'Asia/Kolkata'));

        $admin = $this->createAdmin('aw-reject-admin@radium.local', 'Avinash Jha');
        $this->configureShiftAdmin($admin->id);

        $incident = $this->createOpenAwCase($admin, $admin, 'AW-RDSOLD');
        app(AlreadyWhitelistedUnlockService::class)->unlock($incident, $admin);

        $this->actingAs($admin)
            ->post(route('orders.transaction.store', $incident->order), [
                'transaction_id' => 'AW-RDSNEW',
            ])
            ->assertSessionHasErrors('transaction_id');

        $this->assertSame('AW-RDSOLD', $incident->order->fresh()->transaction_id);
    }

    private function priorityDotCount(string $rowHtml): int
    {
        return preg_match_all('/<span[^>]*\bhigh-priority-dot\b/', $rowHtml);
    }

    private function createOpenAwCase(User $actor, User $assignee, string $transactionId): Incident
    {
        $model = DeviceModel::query()->where('name', 'MFS110')->firstOrFail();

        $order = Order::query()->create([
            'order_id' => 'RDS-AW-'.uniqid(),
            'serial_number' => '7881953',
            'product_name' => $model->name,
            'device_model' => $model->name,
            'device_model_id' => $model->id,
            'cashfree_payment_id' => 'cf_'.uniqid(),
            'status' => 'active',
            'transaction_id' => $transactionId,
            'completed_at' => now()->subDay(),
            'transaction_assigned_by' => $actor->id,
            'created_by' => $actor->id,
        ]);

        $this->markSynced($order->id);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Cashfree,
            'title' => 'AW re-entry case',
            'description' => 'AW re-entry case',
            'status' => IncidentStatus::Open,
            'assigned_to_user_id' => $assignee->id,
            'assignment_origin' => AssignmentOrigin::Manual,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $incident->fresh(['order', 'assignee.roles']);
    }

    private function inAdminReady(Incident $incident): bool
    {
        app(DashboardSnapshotStore::class)->forget();
        app(AlreadyWhitelistedUnlockService::class)->forget();

        return DashboardSnapshot::load()
            ->incidentsForQueue(OperationQueue::ActionRequired->value)
            ->contains(fn (Incident $row): bool => $row->id === $incident->id);
    }

    private function inMyWork(Incident $incident, User $user): bool
    {
        app(DashboardSnapshotStore::class)->forget();
        app(AlreadyWhitelistedUnlockService::class)->forget();

        return DashboardSnapshot::load()
            ->incidentsForQueue(OperationQueue::MyWork->value, $user)
            ->contains(fn (Incident $row): bool => $row->id === $incident->id);
    }

    private function markSynced(int $orderId): void
    {
        app(RadiumBoxOrderEnrichmentSyncStore::class)->markSynced($orderId, [
            'lookup_result' => 'data_received',
        ]);
    }

    private function createAdmin(string $email, string $name): User
    {
        $admin = User::factory()->create([
            'email' => $email,
            'name' => $name,
            'is_active' => true,
        ]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $admin;
    }

    private function createOperationsAdmin(string $email, string $name): User
    {
        $admin = User::factory()->create([
            'email' => $email,
            'name' => $name,
            'is_active' => true,
        ]);
        $admin->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $admin;
    }

    private function createAgent(string $email, string $name): User
    {
        $agent = User::factory()->create([
            'email' => $email,
            'name' => $name,
            'is_active' => true,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $agent;
    }

    private function configureShiftAdmin(int $adminId): void
    {
        app(SettingService::class)->setMany([
            'assignment.timezone' => 'Asia/Kolkata',
            'assignment.day_shift_start' => '09:00',
            'assignment.day_shift_end' => '18:30',
            'assignment.day_shift_admin_user_id' => (string) $adminId,
            'assignment.night_shift_admin_user_id' => (string) $adminId,
            'assignment.fallback_admin_1_user_id' => '',
            'assignment.fallback_admin_2_user_id' => '',
        ]);
    }
}
