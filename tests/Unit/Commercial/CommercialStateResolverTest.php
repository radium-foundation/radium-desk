<?php

namespace Tests\Unit\Commercial;

use App\Enums\ApprovedRefundMethod;
use App\Enums\CommercialAction;
use App\Enums\CommercialState;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\RefundStatus;
use App\Enums\ServiceCaseCloseNotificationPreference;
use App\Enums\ServiceCaseCloseReasonForClosing;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\ServiceCaseCloseOutcome;
use App\Models\User;
use App\Services\Automation\CustomerWaitingLifecycleService;
use App\Services\Commercial\CommercialServiceRestorationService;
use App\Services\Commercial\CommercialStateResolver;
use App\Services\HardwareFulfilment\DeliveredHardwareIncidentAutoCloseService;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialStateResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'commercial_state.enabled' => true,
            'cashfree.system_user_email' => 'ira-system@radium.local',
            'automation.display_name' => 'Ira',
        ]);
    }

    public function test_open_allows_all_commercial_actions(): void
    {
        [$incident] = $this->createIncident();

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident);

        $this->assertSame(CommercialState::Open, $snapshot->state);
        $this->assertFalse($snapshot->showBanner);
        $this->assertSame([], $snapshot->blockedActions);

        foreach (CommercialAction::cases() as $action) {
            $this->assertFalse($snapshot->blocks($action), $action->value);
        }
    }

    public function test_case_closed_shows_banner_and_allows_reopen_without_blocking_commercial_actions(): void
    {
        [$incident] = $this->createIncident(status: IncidentStatus::Closed);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident);

        $this->assertSame(CommercialState::CaseClosed, $snapshot->state);
        $this->assertTrue($snapshot->showBanner);
        $this->assertTrue($snapshot->allowsReopen);
        $this->assertTrue($snapshot->timelineIsHistorical);
        $this->assertSame([], $snapshot->blockedActions);
    }

    public function test_case_closed_closed_by_uses_status_changed_audit_before_assignee_fallback(): void
    {
        [$incident, $order, $assignee, $closer] = $this->createIncidentWithUsers();

        $incident->update([
            'status' => IncidentStatus::Closed->value,
            'assigned_to_user_id' => $assignee->id,
        ]);

        AuditLog::query()->create([
            'user_id' => $closer->id,
            'event' => 'service_case.status_changed',
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'old_values' => ['status' => IncidentStatus::Open->value],
            'new_values' => ['status' => IncidentStatus::Closed->value],
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh(['assignee', 'closeOutcomes.closer']));

        $closedBy = collect($snapshot->details)->firstWhere('label', 'Closed By');

        $this->assertNotNull($closedBy);
        $this->assertSame($closer->name, $closedBy['value']);
        $this->assertNotSame($assignee->name, $closedBy['value']);
    }

    public function test_delivery_auto_close_resolves_closed_by_as_ira_even_when_assignee_is_human(): void
    {
        [$incident, , $assignee] = $this->createIncidentWithUsers();

        $incident->update([
            'status' => IncidentStatus::Closed->value,
            'assigned_to_user_id' => $assignee->id,
        ]);

        AuditLog::query()->create([
            'user_id' => null,
            'event' => DeliveredHardwareIncidentAutoCloseService::AUDIT_EVENT,
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'old_values' => ['status' => IncidentStatus::Open->value],
            'new_values' => ['status' => IncidentStatus::Closed->value],
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh(['assignee', 'closeOutcomes.closer']));
        $closedBy = collect($snapshot->details)->firstWhere('label', 'Closed By');

        $this->assertNotNull($closedBy);
        $this->assertSame('Ira', $closedBy['value']);
        $this->assertNotSame($assignee->name, $closedBy['value']);
    }

    public function test_customer_waiting_auto_close_resolves_closed_by_as_ira(): void
    {
        [$incident, , $assignee] = $this->createIncidentWithUsers();
        $system = User::factory()->create([
            'name' => 'Ravi',
            'email' => 'ira-system@radium.local',
        ]);

        $incident->update([
            'status' => IncidentStatus::Closed->value,
            'assigned_to_user_id' => $assignee->id,
        ]);

        AuditLog::query()->create([
            'user_id' => $system->id,
            'event' => 'service_case.status_changed',
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'old_values' => ['status' => IncidentStatus::Open->value],
            'new_values' => ['status' => IncidentStatus::Closed->value],
        ]);
        AuditLog::query()->create([
            'user_id' => $system->id,
            'event' => CustomerWaitingLifecycleService::EVENT_AUTO_CLOSED,
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'old_values' => ['status' => IncidentStatus::Open->value],
            'new_values' => ['status' => IncidentStatus::Closed->value],
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh(['assignee', 'closeOutcomes.closer']));
        $closedBy = collect($snapshot->details)->firstWhere('label', 'Closed By');

        $this->assertNotNull($closedBy);
        $this->assertSame('Ira', $closedBy['value']);
    }

    public function test_automation_system_user_close_resolves_closed_by_as_ira(): void
    {
        [$incident, , $assignee] = $this->createIncidentWithUsers();
        $system = User::factory()->create([
            'name' => 'Ravi',
            'email' => 'ira-system@radium.local',
        ]);

        $incident->update([
            'status' => IncidentStatus::Closed->value,
            'assigned_to_user_id' => $assignee->id,
        ]);

        ServiceCaseCloseOutcome::query()->create([
            'incident_id' => $incident->id,
            'reason_for_closing' => ServiceCaseCloseReasonForClosing::IssueResolved,
            'closing_summary' => 'Closed by automation.',
            'notification_preference' => ServiceCaseCloseNotificationPreference::No,
            'closed_by' => $system->id,
            'closed_at' => now(),
        ]);

        $outcome = $incident->fresh(['closeOutcomes.closer'])->closeOutcomes->first();
        $this->assertNotNull($outcome);
        $this->assertStringContainsString('Ira', $outcome->timelineBody());
        $this->assertStringNotContainsString('Ravi', $outcome->timelineBody());

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh(['assignee', 'closeOutcomes.closer']));
        $closedBy = collect($snapshot->details)->firstWhere('label', 'Closed By');

        $this->assertNotNull($closedBy);
        $this->assertSame('Ira', $closedBy['value']);
    }

    public function test_manual_human_close_still_shows_agent_name(): void
    {
        [$incident, , $assignee, $closer] = $this->createIncidentWithUsers();

        $incident->update([
            'status' => IncidentStatus::Closed->value,
            'assigned_to_user_id' => $assignee->id,
        ]);

        ServiceCaseCloseOutcome::query()->create([
            'incident_id' => $incident->id,
            'reason_for_closing' => ServiceCaseCloseReasonForClosing::IssueResolved,
            'closing_summary' => 'Closed by agent.',
            'notification_preference' => ServiceCaseCloseNotificationPreference::No,
            'closed_by' => $closer->id,
            'closed_at' => now(),
        ]);

        AuditLog::query()->create([
            'user_id' => $closer->id,
            'event' => 'service_case.status_changed',
            'auditable_type' => $incident->getMorphClass(),
            'auditable_id' => $incident->id,
            'old_values' => ['status' => IncidentStatus::Open->value],
            'new_values' => ['status' => IncidentStatus::Closed->value],
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh(['assignee', 'closeOutcomes.closer']));
        $closedBy = collect($snapshot->details)->firstWhere('label', 'Closed By');

        $this->assertNotNull($closedBy);
        $this->assertSame($closer->name, $closedBy['value']);
    }

    public function test_case_closed_closed_by_falls_back_to_assignee_when_no_outcome_or_audit(): void
    {
        [$incident, , $assignee] = $this->createIncidentWithUsers();

        $incident->update([
            'status' => IncidentStatus::Closed->value,
            'assigned_to_user_id' => $assignee->id,
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh(['assignee', 'closeOutcomes.closer']));

        $closedBy = collect($snapshot->details)->firstWhere('label', 'Closed By');

        $this->assertNotNull($closedBy);
        $this->assertSame($assignee->name, $closedBy['value']);
    }

    public function test_refund_initiated_blocks_assign_paid_service_and_paid_appointment_only(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $this->createRefund($order, $incident, $agent, RefundStatus::Pending);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame(CommercialState::RefundInitiated, $snapshot->state);
        $this->assertTrue($snapshot->blocks(CommercialAction::AssignServiceReference));
        $this->assertTrue($snapshot->blocks(CommercialAction::PaidService));
        $this->assertTrue($snapshot->blocks(CommercialAction::PaidAppointment));
        $this->assertFalse($snapshot->blocks(CommercialAction::ChargeCustomer));
        $this->assertSame('Refund pending', $snapshot->dashboardBadgeLabel);
    }

    public function test_refund_completed_blocks_all_commercial_actions_including_charge_customer(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $this->createRefund($order, $incident, $agent, RefundStatus::Completed);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame(CommercialState::RefundCompleted, $snapshot->state);
        $this->assertTrue($snapshot->blocks(CommercialAction::AssignServiceReference));
        $this->assertTrue($snapshot->blocks(CommercialAction::PaidService));
        $this->assertTrue($snapshot->blocks(CommercialAction::PaidAppointment));
        $this->assertTrue($snapshot->blocks(CommercialAction::ChargeCustomer));
        $this->assertSame('Refunded', $snapshot->dashboardBadgeLabel);
    }

    public function test_refund_completed_outranks_case_closed(): void
    {
        [$incident, $order, $agent] = $this->createIncident(status: IncidentStatus::Closed);
        $this->createRefund($order, $incident, $agent, RefundStatus::Completed);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame(CommercialState::RefundCompleted, $snapshot->state);
    }

    public function test_refund_completed_surfaces_method_payout_ref_and_deduction(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $refund = $this->createRefund(
            $order,
            $incident,
            $agent,
            RefundStatus::Completed,
            ApprovedRefundMethod::Cashfree,
        );
        $refund->update([
            'total_paid_amount' => 699.00,
            'refund_amount' => 581.00,
            'total_deduction' => 0.00,
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm,
            'execution_transaction_id' => 'REF_87a23c02-d6c0-41de-8f69-81bfe5553088',
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());
        $details = collect($snapshot->details);

        $this->assertSame(
            'OPM (Cashfree)',
            $details->firstWhere('label', 'Method')['value'] ?? null,
        );
        $this->assertSame(
            '₹581.00 (₹118.00 deducted)',
            $details->firstWhere('label', 'Amount')['value'] ?? null,
        );
        $this->assertSame(
            'REF_87a23c02-d6c0-41de-8f69-81bfe5553088',
            $details->firstWhere('label', 'Payout / Ref ID')['value'] ?? null,
        );
    }

    public function test_refund_completed_wallet_method_uses_wallet_ref_label(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $refund = $this->createRefund(
            $order,
            $incident,
            $agent,
            RefundStatus::Completed,
            ApprovedRefundMethod::Wallet,
        );
        $refund->update([
            'execution_transaction_id' => 'WL-REF-001',
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());
        $details = collect($snapshot->details);

        $this->assertSame(
            'Radium Money (Wallet)',
            $details->firstWhere('label', 'Method')['value'] ?? null,
        );
        $this->assertSame(
            'WL-REF-001',
            $details->firstWhere('label', 'Wallet Ref')['value'] ?? null,
        );
    }

    public function test_active_wallet_restoration_yields_service_restored_and_unblocks_actions(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $refund = $this->createRefund(
            $order,
            $incident,
            $agent,
            RefundStatus::Closed,
            ApprovedRefundMethod::Wallet,
        );

        app(CommercialServiceRestorationService::class)->restore($order, $refund, $admin, [
            'finance_verified' => true,
            'wallet_reversed_externally' => true,
            'wallet_reversal_reference' => 'RD273105-REV',
        ]);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame(CommercialState::ServiceRestored, $snapshot->state);
        $this->assertSame([], $snapshot->blockedActions);
        $this->assertTrue($snapshot->allowsCommercialWork());
        $this->assertSame('Service restored', $snapshot->dashboardBadgeLabel);
        $this->assertNotNull($snapshot->restorationId);
    }

    public function test_refund_initiated_outranks_case_closed(): void
    {
        [$incident, $order, $agent] = $this->createIncident(status: IncidentStatus::Closed);
        $this->createRefund($order, $incident, $agent, RefundStatus::PendingExecution);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame(CommercialState::RefundInitiated, $snapshot->state);
    }

    public function test_pending_refund_banner_shows_approval_pending_copy(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $this->createRefund($order, $incident, $agent, RefundStatus::Pending);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame('Refund Requested', $snapshot->headline);
        $this->assertStringContainsString('Commercial decision pending', $snapshot->summary);
        $this->assertContains('Approval Pending', array_column($snapshot->details, 'label'));
    }

    public function test_pending_execution_refund_banner_shows_execution_copy(): void
    {
        [$incident, $order, $agent] = $this->createIncident();
        $this->createRefund($order, $incident, $agent, RefundStatus::PendingExecution);

        $snapshot = app(CommercialStateResolver::class)->forIncident($incident->fresh());

        $this->assertSame('Refund Approved — Pending Execution', $snapshot->headline);
        $this->assertStringContainsString('awaiting payout execution', $snapshot->summary);
        $this->assertContains('Execution Status', array_column($snapshot->details, 'label'));
    }

    /**
     * @return array{0: Incident, 1: Order, 2: User}
     */
    private function createIncident(IncidentStatus $status = IncidentStatus::Open): array
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-CS-'.uniqid(),
            'serial_number' => 'SN-CS-'.uniqid(),
            'product_name' => 'Radium Device',
            'device_model' => 'Model X',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Internal->value,
            'title' => 'Commercial state fixture',
            'description' => 'Commercial state fixture description.',
            'status' => $status->value,
            'created_by' => $agent->id,
        ]);

        return [$incident, $order, $agent];
    }

    /**
     * @return array{0: Incident, 1: Order, 2: User, 3: User}
     */
    private function createIncidentWithUsers(): array
    {
        $assignee = User::factory()->create(['name' => 'Assignee Agent']);
        $assignee->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $closer = User::factory()->create(['name' => 'Closer Agent']);
        $closer->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $creator = User::factory()->create();
        $creator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-CS-'.uniqid(),
            'serial_number' => 'SN-CS-'.uniqid(),
            'product_name' => 'Radium Device',
            'device_model' => 'Model X',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Internal->value,
            'title' => 'Commercial state fixture',
            'description' => 'Commercial state fixture description.',
            'status' => IncidentStatus::Open->value,
            'created_by' => $creator->id,
        ]);

        return [$incident, $order, $assignee, $closer];
    }

    private function createRefund(
        Order $order,
        Incident $incident,
        User $agent,
        RefundStatus $status,
        ?ApprovedRefundMethod $method = null,
    ): RefundRequest {
        return RefundRequest::query()->create([
            'order_id' => $order->id,
            'incident_id' => $incident->id,
            'reference_no' => 'REF-CS-'.uniqid(),
            'amount' => 1500,
            'reason' => 'Customer requested refund for commercial state test.',
            'status' => $status,
            'approved_refund_method' => $method,
            'requested_by' => $agent->id,
        ]);
    }
}
