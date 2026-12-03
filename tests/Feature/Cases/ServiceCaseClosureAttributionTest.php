<?php

namespace Tests\Feature\Cases;

use App\Data\Automation\PlannedAutomationAction;
use App\Data\Workspace\WorkspaceRequestContext;
use App\Enums\AutomationPolicyActionType;
use App\Enums\IncidentStatus;
use App\Enums\ServiceCaseCloseNotificationPreference;
use App\Enums\ServiceCaseCloseReasonForClosing;
use App\Enums\ServiceCaseClosureActorClass;
use App\Enums\ServiceCaseClosureSource;
use App\Enums\WaitingReason;
use App\Enums\WorkspaceContext;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\ServiceCaseCloseOutcome;
use App\Models\ServiceCaseClosureAttribution;
use App\Models\User;
use App\Services\Automation\CustomerWaitingLifecycleService;
use App\Services\Cases\ServiceCaseClosureAttributionService;
use App\Services\ServiceCaseStatusService;
use App\Services\WorkspaceCloseCaseV2Service;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ServiceCaseClosureAttributionTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'));
        config(['cashfree.system_user_email' => 'superadmin@radium.local']);
        $this->seedDeskRoles();
        $this->systemUser();
    }

    public function test_manual_v2_close_records_manual_attribution_and_preserves_historical_outcomes(): void
    {
        $admin = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Closer');
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Owner');
        [, $historical] = $this->openCase($admin, ['order_id' => 'RD-HIST']);
        $historicalOutcome = ServiceCaseCloseOutcome::query()->create([
            'incident_id' => $historical->id,
            'reason_for_closing' => ServiceCaseCloseReasonForClosing::IssueResolved->value,
            'closing_summary' => 'Historical outcome.',
            'notification_preference' => ServiceCaseCloseNotificationPreference::No->value,
            'closed_by' => $admin->id,
            'closed_at' => now()->subYear(),
        ]);

        [, $incident] = $this->openCase($admin, ['order_id' => 'RD-MANUAL'], [
            'assigned_to_user_id' => $agent->id,
        ]);

        Auth::login($admin);

        $response = app(WorkspaceCloseCaseV2Service::class)->close(
            incident: $incident,
            actor: $admin,
            payload: [
                'reason_for_closing' => ServiceCaseCloseReasonForClosing::IssueResolved->value,
                'notification_preference' => ServiceCaseCloseNotificationPreference::No->value,
                'body' => 'Resolved on the call.',
            ],
            requestContext: new WorkspaceRequestContext(WorkspaceContext::ServiceCase, $incident->id),
        );

        $this->assertTrue($response->success);
        $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);

        $attribution = ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->first();
        $this->assertNotNull($attribution);
        $this->assertSame(ServiceCaseClosureSource::Manual, $attribution->source);
        $this->assertNull($attribution->rule_code);
        $this->assertSame(ServiceCaseClosureActorClass::Admin, $attribution->actor_class);
        $this->assertSame($admin->id, $attribution->actor_user_id);
        $this->assertSame($agent->id, $attribution->missed_by_user_id);
        $this->assertNotNull($attribution->close_outcome_id);
        $this->assertSame(
            ServiceCaseCloseReasonForClosing::IssueResolved,
            $attribution->closeOutcome->reason_for_closing,
        );
        $this->assertSame(1, ServiceCaseCloseOutcome::query()->where('incident_id', $incident->id)->count());

        app(ServiceCaseClosureAttributionService::class)->record(
            incident: $incident->fresh(),
            actor: $admin,
            source: ServiceCaseClosureSource::Manual,
            outcome: $attribution->closeOutcome,
            closedAt: $attribution->closed_at,
        );

        $this->assertSame(1, ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->count());
        $this->assertSame(
            ServiceCaseCloseReasonForClosing::IssueResolved,
            $historicalOutcome->fresh()->reason_for_closing,
        );
        $this->assertSame([
            'issue_resolved',
            'customer_not_responding',
            'customer_cancelled',
            'reference_number_pending',
            'serial_number_pending',
            'warranty_rejected',
            'replacement_issued',
            'payment_collected_offline',
            'duplicate_case',
            'approved_by_admin',
            'other',
        ], ServiceCaseCloseReasonForClosing::values());
    }

    public function test_customer_waiting_auto_close_records_customer_inactive_without_a_human_outcome(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Waiting Owner');
        [, $incident] = $this->openCase($agent, ['order_id' => 'RD-WAIT'], [
            'assigned_to_user_id' => $agent->id,
        ]);

        $waitingState = IncidentWaitingState::query()->create([
            'incident_id' => $incident->id,
            'waiting_reason' => WaitingReason::Photos,
            'started_at' => Carbon::parse('2026-12-01 09:00:00', 'Asia/Kolkata'),
            'customer_followup_sent_at' => Carbon::parse('2026-12-01 10:00:00', 'Asia/Kolkata'),
            'sla_paused' => true,
            'reminder_policy_key' => 'customer_waiting_default',
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $result = app(CustomerWaitingLifecycleService::class)->autoCloseForNoResponse(
            new PlannedAutomationAction(
                waitingState: $waitingState,
                policyKey: 'customer_waiting_default',
                scheduleStep: 1,
                actionType: AutomationPolicyActionType::AutoClose,
                actionKey: 'customer_not_responding',
                channel: null,
                scheduledAt: now(),
            ),
        );

        $this->assertTrue($result->success);
        $attribution = ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->sole();
        $this->assertSame(ServiceCaseClosureSource::AutoClosedCustomerInactive, $attribution->source);
        $this->assertNull($attribution->rule_code);
        $this->assertSame(ServiceCaseClosureActorClass::System, $attribution->actor_class);
        $this->assertSame(
            (int) User::query()->where('email', 'superadmin@radium.local')->value('id'),
            $attribution->actor_user_id,
        );
        $this->assertSame($agent->id, $attribution->missed_by_user_id);
        $this->assertNull($attribution->close_outcome_id);
        $this->assertSame(0, ServiceCaseCloseOutcome::query()->where('incident_id', $incident->id)->count());
    }

    public function test_reopen_and_reclose_writes_a_second_attribution(): void
    {
        $admin = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Recloser');
        [, $incident] = $this->openCase($admin, ['order_id' => 'RD-RECLOSE'], [
            'assigned_to_user_id' => $admin->id,
        ]);

        $this->closeManually($incident, $admin);
        Carbon::setTestNow(Carbon::parse('2026-12-03 13:00:00', 'Asia/Kolkata'));
        app(ServiceCaseStatusService::class)->reopen($incident->fresh(), $admin);
        Carbon::setTestNow(Carbon::parse('2026-12-03 14:00:00', 'Asia/Kolkata'));
        $this->closeManually($incident->fresh(), $admin);

        $rows = ServiceCaseClosureAttribution::query()->where('incident_id', $incident->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertTrue($rows[1]->closed_at->gt($rows[0]->closed_at));
    }

    public function test_non_closure_and_already_closed_waiting_do_not_add_attribution(): void
    {
        $admin = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Editor');
        [, $incident] = $this->openCase($admin, ['order_id' => 'RD-STATUS']);

        app(ServiceCaseStatusService::class)->updateStatus($incident, IncidentStatus::InProgress, $admin);

        $this->assertSame(0, ServiceCaseClosureAttribution::query()->count());
        $this->assertSame(IncidentStatus::InProgress, $incident->fresh()->status);

        $this->closeManually($incident->fresh(), $admin);
        $this->assertSame(1, ServiceCaseClosureAttribution::query()->count());

        $waitingState = IncidentWaitingState::query()->create([
            'incident_id' => $incident->id,
            'waiting_reason' => WaitingReason::Photos,
            'started_at' => now()->subDays(2),
            'customer_followup_sent_at' => now()->subDay(),
            'sla_paused' => true,
            'reminder_policy_key' => 'customer_waiting_default',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $result = app(CustomerWaitingLifecycleService::class)->autoCloseForNoResponse(
            new PlannedAutomationAction(
                waitingState: $waitingState,
                policyKey: 'customer_waiting_default',
                scheduleStep: 1,
                actionType: AutomationPolicyActionType::AutoClose,
                actionKey: 'customer_not_responding',
                channel: null,
                scheduledAt: now(),
            ),
        );

        $this->assertTrue($result->success);
        $this->assertSame(1, ServiceCaseClosureAttribution::query()->count());
        $this->assertSame(
            ServiceCaseClosureSource::Manual,
            ServiceCaseClosureAttribution::query()->sole()->source,
        );
    }

    public function test_attribution_and_timeout_tables_roll_back_independently(): void
    {
        $this->assertTrue(Schema::hasTable('service_case_closure_attributions'));
        $this->assertTrue(Schema::hasTable('work_session_timeout_events'));
        $this->assertTrue(Schema::hasTable('service_case_close_outcomes'));
        $this->assertFalse(Schema::hasColumn('service_case_close_outcomes', 'rule_code'));

        $attribution = require database_path('migrations/2026_12_03_120000_create_service_case_closure_attributions_table.php');
        $timeout = require database_path('migrations/2026_12_03_120100_create_work_session_timeout_events_table.php');

        $timeout->down();
        $attribution->down();

        $this->assertFalse(Schema::hasTable('work_session_timeout_events'));
        $this->assertFalse(Schema::hasTable('service_case_closure_attributions'));
        $this->assertTrue(Schema::hasTable('service_case_close_outcomes'));
        $this->assertTrue(Schema::hasTable('incidents'));

        $attribution->up();
        $timeout->up();

        $this->assertTrue(Schema::hasTable('service_case_closure_attributions'));
        $this->assertTrue(Schema::hasTable('work_session_timeout_events'));
    }

    private function closeManually(Incident $incident, User $actor): void
    {
        Auth::login($actor);

        $response = app(WorkspaceCloseCaseV2Service::class)->close(
            incident: $incident,
            actor: $actor,
            payload: [
                'reason_for_closing' => ServiceCaseCloseReasonForClosing::IssueResolved->value,
                'notification_preference' => ServiceCaseCloseNotificationPreference::No->value,
                'body' => 'Resolved on the call.',
            ],
            requestContext: new WorkspaceRequestContext(WorkspaceContext::ServiceCase, $incident->id),
        );

        $this->assertTrue($response->success, $response->message);
    }
}
