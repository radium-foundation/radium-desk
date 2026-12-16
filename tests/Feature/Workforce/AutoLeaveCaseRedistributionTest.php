<?php

namespace Tests\Feature\Workforce;

use App\Enums\BusinessHoldType;
use App\Enums\IncidentStatus;
use App\Enums\SupportAppointmentStatus;
use App\Enums\SupportAppointmentTimeSlot;
use App\Enums\TeamAvailabilityStatus;
use App\Enums\WaitingReason;
use App\Models\AuditLog;
use App\Models\BusinessHold;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\SupportAppointment;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Operations\PresenceEngineService;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginAutoLeaveRecorder;
use App\Services\ServiceCaseActivityTimelineService;
use App\Services\SettingService;
use App\Services\Workforce\AutoLeaveCaseRedistributionService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Cases\CreatesOpenServiceCase;
use Tests\TestCase;

class AutoLeaveCaseRedistributionTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    private User $system;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 11:00:00', 'Asia/Kolkata'));
        $this->seedDeskRoles();
        $this->seed(SettingsSeeder::class);
        $this->system = $this->systemUser();
        app(SettingService::class)->set('notifications.assignment_enabled', '0');
        config([
            'workforce.auto_leave_reassign.enabled' => true,
            'service_case_assignment.round_robin_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_redistribution_moves_open_work_and_todays_appointments_only(): void
    {
        $absent = $this->agent('Absent Agent', loggedIn: false);
        $cover = $this->agent('Cover Agent', loggedIn: true);
        $actor = $this->system;

        $open = $this->assignedCase($actor, $absent, 'Open case', orderOverrides: $this->actionRequiredOrder());
        $today = $this->assignedCase($actor, $absent, 'Today appointment');
        $this->appointment($today, '2026-12-16');
        $future = $this->assignedCase($actor, $absent, 'Future appointment');
        $this->appointment($future, '2026-12-17');
        $waiting = $this->assignedCase($actor, $absent, 'Waiting case');
        IncidentWaitingState::query()->create([
            'incident_id' => $waiting->id,
            'waiting_reason' => WaitingReason::SerialNumber,
            'started_at' => now()->subHour(),
            'reminder_policy_key' => 'serial_number_default',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        $hold = $this->assignedCase($actor, $absent, 'Hold case');
        BusinessHold::query()->create([
            'incident_id' => $hold->id,
            'hold_type' => BusinessHoldType::Refund,
            'activated_at' => now()->subHour(),
            'activated_by' => $actor->id,
        ]);
        $closed = $this->assignedCase($actor, $absent, 'Closed case', IncidentStatus::Closed);

        $result = app(AutoLeaveCaseRedistributionService::class)->redistribute($absent->id, now());

        $this->assertTrue($result->enabled);
        $this->assertSame(2, $result->reassigned);
        $this->assertSame($cover->id, $open->fresh()->assigned_to_user_id);
        $this->assertSame($cover->id, $today->fresh()->assigned_to_user_id);
        $this->assertSame($absent->id, $future->fresh()->assigned_to_user_id);
        $this->assertSame($absent->id, $waiting->fresh()->assigned_to_user_id);
        $this->assertSame($absent->id, $hold->fresh()->assigned_to_user_id);
        $this->assertSame($absent->id, $closed->fresh()->assigned_to_user_id);

        $summary = AutoLeaveCaseRedistributionService::timelineSummary('Absent Agent', 'Cover Agent');
        $audit = AuditLog::query()
            ->where('auditable_type', (new Incident)->getMorphClass())
            ->where('auditable_id', $open->id)
            ->where('event', 'service_case.reassigned')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($summary, $audit->new_values['timeline_summary'] ?? null);

        $titles = app(ServiceCaseActivityTimelineService::class)
            ->forIncident($open->fresh())
            ->map(fn ($entry): string => (string) $entry->title)
            ->all();

        $this->assertContains($summary, $titles);

        $again = app(AutoLeaveCaseRedistributionService::class)->redistribute($absent->id, now());
        $this->assertSame(0, $again->reassigned);
        $this->assertSame($cover->id, $open->fresh()->assigned_to_user_id);
        $this->assertNotNull($future->fresh()->assigned_to_user_id);
    }

    public function test_redistribution_leaves_cases_when_nobody_is_logged_in_or_the_flag_is_off(): void
    {
        $absent = $this->agent('Alone Agent', loggedIn: false);
        $this->agent('Offline Cover', loggedIn: false);
        $actor = $this->system;
        $open = $this->assignedCase($actor, $absent, 'Stays put');

        $idle = app(AutoLeaveCaseRedistributionService::class)->redistribute($absent->id, now());

        $this->assertSame(0, $idle->reassigned);
        $this->assertSame($absent->id, $open->fresh()->assigned_to_user_id);

        $this->agent('Now Online', loggedIn: true);
        config(['workforce.auto_leave_reassign.enabled' => false]);

        $disabled = app(AutoLeaveCaseRedistributionService::class)->redistribute($absent->id, now());

        $this->assertFalse($disabled->enabled);
        $this->assertSame(0, $disabled->reassigned);
        $this->assertSame($absent->id, $open->fresh()->assigned_to_user_id);
    }

    public function test_ensure_marked_triggers_redistribution_once_for_a_new_incident(): void
    {
        $absent = $this->agent('Marked Agent', loggedIn: false);
        $cover = $this->agent('Receiving Agent', loggedIn: true);
        $open = $this->assignedCase($this->system, $absent, 'Marked open case', orderOverrides: $this->actionRequiredOrder());

        app(ShiftNoLoginAutoLeaveRecorder::class)->ensureMarked(
            $absent->id,
            '2026-12-16',
            '10:00',
            20,
            0,
        );

        $this->assertSame($cover->id, $open->fresh()->assigned_to_user_id);
        $this->assertSame(1, WorkforceAutoLeaveIncident::query()->where('user_id', $absent->id)->count());
        $this->assertSame(
            'auto_leave_non_login',
            WorkforceAttendanceDay::query()->where('user_id', $absent->id)->value('status_reason'),
        );

        app(ShiftNoLoginAutoLeaveRecorder::class)->ensureMarked(
            $absent->id,
            '2026-12-16',
            '10:00',
            20,
            0,
        );

        $this->assertSame($cover->id, $open->fresh()->assigned_to_user_id);
        $this->assertSame(1, WorkforceAutoLeaveIncident::query()->where('user_id', $absent->id)->count());
    }

    private function agent(string $name, bool $loggedIn): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        if ($loggedIn) {
            app(PresenceEngineService::class)->startSession($user, now());
        }

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $orderOverrides
     */
    private function assignedCase(User $actor, User $assignee, string $title, IncidentStatus $status = IncidentStatus::Open, array $orderOverrides = []): Incident
    {
        [, $incident] = $this->openCase($actor, [
            'serial_number' => 'SN-AL-'.uniqid(),
            'transaction_id' => null,
            ...$orderOverrides,
        ], [
            'title' => $title,
            'status' => $status,
            'assigned_to_user_id' => $assignee->id,
        ]);

        return $incident->fresh();
    }

    /**
     * @return array<string, string>
     */
    private function actionRequiredOrder(): array
    {
        return [
            'serial_number' => 'B47C11929',
            'device_model' => 'Access FM220 L1',
            'product_name' => 'Access FM220 L1',
        ];
    }

    private function appointment(Incident $incident, string $date): void
    {
        SupportAppointment::query()->create([
            'incident_id' => $incident->id,
            'preferred_date' => $date,
            'preferred_time_slot' => SupportAppointmentTimeSlot::Morning,
            'phone_number' => '9876543210',
            'normalized_phone' => '9876543210',
            'status' => SupportAppointmentStatus::Scheduled,
        ]);
    }
}
