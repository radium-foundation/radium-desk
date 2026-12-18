<?php

namespace Tests\Feature\Workforce;

use App\Enums\AttendanceDayStatus;
use App\Enums\LeaveApprovalSource;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkCalendarDayStatus;
use App\Enums\WorkforceAuditEvent;
use App\Http\Middleware\RequirePendingAutoLeaveExplanation;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Operations\LeaveRequestService;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginAutoLeaveRecorder;
use App\Services\Workforce\ApprovedLeaveAutoLeaveReversal;
use App\Services\Workforce\AutoLeaveRepeatAbsence;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ApprovedLeaveAutoLeaveReversalTest extends TestCase
{
    use RefreshDatabase;

    private LeaveRequestService $leaveService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->leaveService = app(LeaveRequestService::class);
        $this->withoutVite();
        $this->configurePolicy();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_approving_manual_exception_reverses_overlapping_auto_leave_and_clears_the_explanation_gate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 11:31:00', 'Asia/Kolkata'));

        $approver = $this->approver();
        $agent = $this->supportAgent();
        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-12-17',
            'end_date' => '2026-12-17',
            'reason' => 'Personal work',
            'manual_exception' => true,
        ]);

        $this->assertSame(LeaveRequestStatus::Pending, $leave->status);
        $this->assertTrue($leave->is_manual_exception);

        $overlapping = $this->seedAutoLeave($agent, '2026-12-17');

        $approved = $this->leaveService->approve($leave, $approver, 'Personal work');

        $overlapping->refresh();
        $this->assertSame(LeaveRequestStatus::Approved, $approved->status);
        $this->assertSame(LeaveApprovalSource::ManualException, $approved->approval_source);
        $this->assertNotNull($overlapping->reversed_at);
        $this->assertSame($approver->id, $overlapping->reversed_by_user_id);
        $this->assertSame(
            WorkforceAutoLeaveIncident::approvedLeaveReversalReason($approved->id),
            $overlapping->reversal_reason,
        );

        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-17')
            ->first();
        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::OnLeave, $day->status);
        $this->assertTrue($day->is_on_leave);
        $this->assertNotSame(WorkforceAutoLeaveIncident::STATUS_REASON, $day->status_reason);

        $this->assertTrue(AuditLog::query()
            ->where('auditable_type', WorkforceAutoLeaveIncident::class)
            ->where('auditable_id', $overlapping->id)
            ->where('event', WorkforceAuditEvent::AutoLeaveReversedByApprovedLeave->value)
            ->exists());

        Carbon::setTestNow(Carbon::parse('2026-12-18 09:30:00', 'Asia/Kolkata'));
        config([
            'workforce.auto_leave_explanation.enabled' => true,
            'workforce.auto_leave_explanation.starts_at' => '2026-12-01',
        ]);

        $this->assertFalse(app(RequirePendingAutoLeaveExplanation::class)->hasPendingExplanation($agent));
        $this->actingAs($agent)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, AutoLeaveRepeatAbsence::unreversedCount(
            $agent->id,
            Carbon::parse('2026-12-18', 'Asia/Kolkata'),
        ));
        $this->assertSame(0, app(ShiftNoLoginAutoLeaveRecorder::class)->priorIncidentCounts(
            [$agent->id],
            Carbon::parse('2026-12-18', 'Asia/Kolkata'),
        )[$agent->id] ?? 0);

        $reversedAt = $overlapping->reversed_at?->toIso8601String();
        app(ApprovedLeaveAutoLeaveReversal::class)->reverseForApprovedLeave($approved->fresh(), $approver->id);
        $this->assertSame($reversedAt, $overlapping->fresh()->reversed_at?->toIso8601String());
    }

    public function test_non_overlapping_auto_leave_is_not_reversed_and_still_gates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 11:31:00', 'Asia/Kolkata'));

        $approver = $this->approver();
        $agent = $this->supportAgent();
        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-12-17',
            'end_date' => '2026-12-17',
            'reason' => 'Personal work',
            'manual_exception' => true,
        ]);

        $other = $this->seedAutoLeave($agent, '2026-12-15');
        $this->leaveService->approve($leave, $approver, 'Personal work');

        $other->refresh();
        $this->assertNull($other->reversed_at);

        $otherDay = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-15')
            ->first();
        $this->assertSame(WorkforceAutoLeaveIncident::STATUS_REASON, $otherDay?->status_reason);

        Carbon::setTestNow(Carbon::parse('2026-12-18 09:30:00', 'Asia/Kolkata'));
        config([
            'workforce.auto_leave_explanation.enabled' => true,
            'workforce.auto_leave_explanation.starts_at' => '2026-12-01',
        ]);

        $this->assertTrue(app(RequirePendingAutoLeaveExplanation::class)->hasPendingExplanation($agent));
        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertRedirect(route('workforce.absence-explanation'));

        $this->assertSame(1, AutoLeaveRepeatAbsence::unreversedCount(
            $agent->id,
            Carbon::parse('2026-12-18', 'Asia/Kolkata'),
        ));
    }

    public function test_reversal_leaves_a_worked_attendance_row_unchanged_and_still_excuses_the_ladder(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00', 'Asia/Kolkata'));

        $agent = $this->supportAgent();
        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-12-17',
            'end_date' => '2026-12-17',
            'reason' => 'Personal work',
            'manual_exception' => true,
        ]);
        $leave->forceFill([
            'status' => LeaveRequestStatus::Approved,
            'approval_source' => LeaveApprovalSource::ManualException,
            'reviewed_at' => now(),
        ])->save();

        $incident = $this->seedAutoLeave($agent, '2026-12-17');
        WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-17')
            ->update([
                'status' => AttendanceDayStatus::OnTime->value,
                'status_reason' => null,
                'is_on_leave' => false,
                'on_time_login' => true,
            ]);

        $resolved = WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-10',
            'shift_start' => '10:00',
            'grace_minutes' => 20,
            'prior_incidents' => 0,
            'marked_at' => now(),
            'reversed_at' => now(),
            'reversal_reason' => 'auto_resolved_on_login',
        ]);

        app(ApprovedLeaveAutoLeaveReversal::class)->reverseForApprovedLeave($leave->fresh(), $agent->id);

        $incident->refresh();
        $this->assertNotNull($incident->reversed_at);

        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-17')
            ->first();
        $this->assertSame(AttendanceDayStatus::OnTime, $day?->status);
        $this->assertFalse((bool) $day?->is_on_leave);

        $counts = app(ShiftNoLoginAutoLeaveRecorder::class)->priorIncidentCounts(
            [$agent->id],
            Carbon::parse('2026-12-18', 'Asia/Kolkata'),
        );
        $this->assertSame(1, $counts[$agent->id] ?? 0);
        $this->assertNotNull($resolved->id);
    }

    public function test_auto_approval_reverses_an_overlapping_active_auto_leave(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-04 10:00:00', 'Asia/Kolkata'));
        config(['leave_policy.auto_approval.enabled' => true]);

        $agent = $this->supportAgent();
        $incident = $this->seedAutoLeave($agent, '2026-08-06');

        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-08-06',
            'end_date' => '2026-08-06',
            'reason' => 'Personal',
        ]);

        $this->assertSame(LeaveRequestStatus::Approved, $leave->status);
        $this->assertSame(LeaveApprovalSource::Auto, $leave->approval_source);
        $incident->refresh();
        $this->assertNotNull($incident->reversed_at);
        $this->assertSame(
            WorkforceAutoLeaveIncident::approvedLeaveReversalReason($leave->id),
            $incident->reversal_reason,
        );
        $this->assertNull($incident->reversed_by_user_id);
    }

    public function test_reconcile_command_dry_run_writes_nothing_and_apply_is_idempotent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'Asia/Kolkata'));

        $approver = $this->approver();
        $agent = $this->supportAgent();
        $other = $this->supportAgent();

        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-12-17',
            'end_date' => '2026-12-17',
            'reason' => 'Personal work',
            'manual_exception' => true,
        ]);
        $this->leaveService->approve($leave, $approver, 'Personal work');

        $incident = $this->seedAutoLeave($agent, '2026-12-17');
        $otherIncident = $this->seedAutoLeave($other, '2026-12-16');
        $otherLeave = $this->leaveService->submit($other, [
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
            'reason' => 'Errand',
            'manual_exception' => true,
        ]);
        $this->leaveService->approve($otherLeave, $approver, 'Errand');
        $otherIncident->refresh();
        $this->assertNotNull($otherIncident->reversed_at);

        $stray = $this->seedAutoLeave($other, '2026-12-17');

        $this->artisan('workforce:reconcile-approved-leave-auto-leaves', [
            '--dry-run' => true,
            '--user' => $agent->id,
            '--date' => '2026-12-17',
        ])->expectsOutputToContain(sprintf(
            'incident_id=%d user_id=%d work_date=2026-12-17 leave_request_id=%d',
            $incident->id,
            $agent->id,
            $leave->id,
        ))->expectsOutputToContain('Dry run only')->assertSuccessful();

        $this->assertNull($incident->fresh()->reversed_at);
        $this->assertNull($stray->fresh()->reversed_at);

        $this->artisan('workforce:reconcile-approved-leave-auto-leaves', [
            '--apply' => true,
            '--user' => $agent->id,
            '--date' => '2026-12-17',
        ])->expectsOutputToContain('Reversed: 1')->assertSuccessful();

        $reversedAt = $incident->fresh()->reversed_at?->toIso8601String();
        $this->assertNotNull($reversedAt);
        $this->assertNull($stray->fresh()->reversed_at);

        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-17')
            ->first();
        $this->assertSame(AttendanceDayStatus::OnLeave, $day?->status);
        $this->assertNotSame(WorkforceAutoLeaveIncident::STATUS_REASON, $day?->status_reason);

        $this->artisan('workforce:reconcile-approved-leave-auto-leaves', [
            '--apply' => true,
            '--user' => $agent->id,
            '--date' => '2026-12-17',
        ])->expectsOutputToContain('Matches: 0')->expectsOutputToContain('Reversed: 0')->assertSuccessful();

        $this->assertSame($reversedAt, $incident->fresh()->reversed_at?->toIso8601String());
    }

    private function configurePolicy(): void
    {
        config([
            'leave_policy.coverage.triad_emails' => [
                'triad1@test.com',
                'triad2@test.com',
                'triad3@test.com',
            ],
            'leave_policy.coverage.admin_pair_emails' => [],
            'leave_policy.coverage.support_max_one_emails' => [],
            'leave_policy.coverage.mumbai_pair_emails' => [],
            'leave_policy.auto_approval.enabled' => false,
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
            'workforce_calendar.retroactive_leave_days' => 14,
        ]);

        foreach (['triad1@test.com', 'triad2@test.com', 'triad3@test.com'] as $email) {
            User::factory()->create(['email' => $email, 'is_active' => true]);
        }
    }

    private function approver(): User
    {
        $approver = User::factory()->create([
            'email' => 'shipra@radiumbox.com',
            'is_active' => true,
        ]);
        $approver->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $approver;
    }

    private function supportAgent(): User
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $agent;
    }

    private function seedAutoLeave(User $user, string $workDate): WorkforceAutoLeaveIncident
    {
        $incident = WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'shift_start' => '09:00',
            'grace_minutes' => 10,
            'prior_incidents' => 1,
            'marked_at' => now(),
        ]);

        WorkforceAttendanceDay::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->delete();

        WorkforceAttendanceDay::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'status' => AttendanceDayStatus::OnLeave,
            'status_reason' => WorkforceAutoLeaveIncident::STATUS_REASON,
            'calendar_status' => WorkCalendarDayStatus::LeaveApproved,
            'is_on_leave' => true,
            'is_working_day' => true,
            'is_company_holiday' => false,
            'has_schedule' => true,
            'computed_at' => now(),
            'source_version' => 1,
        ]);

        return $incident;
    }
}
