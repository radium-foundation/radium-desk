<?php

namespace Tests\Feature\Workforce;

use App\Data\Workforce\AttendanceMatrixCell;
use App\Enums\AttendanceDayStatus;
use App\Enums\AttendanceMatrixCellKind;
use App\Enums\WorkCalendarDayStatus;
use App\Enums\WorkforceAuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Workforce\Payroll\PayrollPayableDayPolicy;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AutoLeaveExplanationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 11:00:00', 'Asia/Kolkata'));
        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
        config([
            'workforce.auto_leave_explanation.enabled' => true,
            'workforce.auto_leave_explanation.starts_at' => '2026-12-01',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_prior_unexplained_auto_leave_blocks_the_dashboard_until_a_valid_submit(): void
    {
        $agent = $this->agent('Returning Agent');
        $incident = $this->autoLeave($agent, '2026-12-15');
        WorkforceAttendanceDay::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-15',
            'status' => AttendanceDayStatus::OnLeave,
            'status_reason' => WorkforceAutoLeaveIncident::STATUS_REASON,
            'calendar_status' => WorkCalendarDayStatus::LeaveApproved,
            'is_working_day' => true,
            'is_company_holiday' => false,
            'is_on_leave' => true,
            'has_schedule' => true,
            'computed_at' => now(),
            'source_version' => 1,
        ]);

        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertRedirect(route('workforce.absence-explanation'));

        $this->actingAs($agent)
            ->getJson(route('dashboard'))
            ->assertStatus(423);

        $this->actingAs($agent)
            ->get(route('workforce.absence-explanation'))
            ->assertOk()
            ->assertSee('Absence explanation')
            ->assertSee('15 Dec 2026')
            ->assertSee('Medical')
            ->assertDontSee('Skip');

        $this->actingAs($agent)
            ->post(route('workforce.absence-explanation.store'), [
                'incident_id' => $incident->id,
                'explanation_category' => 'medical',
                'explanation_text' => 'short',
                'informed_manager' => '0',
            ])
            ->assertSessionHasErrors('explanation_text');

        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertRedirect(route('workforce.absence-explanation'));

        $this->actingAs($agent)
            ->post(route('workforce.absence-explanation.store'), [
                'incident_id' => $incident->id,
                'explanation_category' => 'medical',
                'explanation_text' => 'Fever kept me from reaching the office.',
                'informed_manager' => '1',
                'informed_manager_name' => 'Shipra',
            ])
            ->assertRedirect(route('dashboard'));

        $incident->refresh();
        $this->assertSame('medical', $incident->explanation_category);
        $this->assertSame('Fever kept me from reaching the office.', $incident->explanation_text);
        $this->assertTrue($incident->informed_manager);
        $this->assertSame('Shipra', $incident->informed_manager_name);
        $this->assertNotNull($incident->explanation_submitted_at);
        $this->assertNull($incident->reversed_at);

        $day = WorkforceAttendanceDay::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-15')->first();
        $this->assertSame(AttendanceDayStatus::OnLeave, $day?->status);
        $this->assertSame(WorkforceAutoLeaveIncident::STATUS_REASON, $day?->status_reason);
        $this->assertTrue((bool) $day?->is_on_leave);

        $this->assertTrue(AuditLog::query()->where('event', WorkforceAuditEvent::AutoLeaveExplanationSubmitted->value)->exists());

        $summary = app(PayrollPayableDayPolicy::class)->summarize([
            '2026-12-15' => new AttendanceMatrixCell(
                userId: $agent->id,
                workDate: '2026-12-15',
                kind: AttendanceMatrixCellKind::AutoLeave,
                shortLabel: 'AL',
                tone: 'info',
                tooltip: 'Auto Leave',
                interactive: false,
                disabled: false,
                attendanceStatus: AttendanceDayStatus::OnLeave,
                drawerPayload: [],
            ),
        ]);
        $this->assertSame(0.0, $summary['payable_days']);
        $this->assertSame(1.0, $summary['non_payable_days']);

        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertOk();
    }

    public function test_logout_is_allowed_while_the_explanation_is_pending(): void
    {
        $agent = $this->agent('Leaving Agent');
        $this->autoLeave($agent, '2026-12-15');

        $this->actingAs($agent)
            ->post(route('logout'))
            ->assertRedirect();

        $this->assertGuest();
    }

    public function test_gate_respects_starts_at_flag_off_today_and_reversed_incidents(): void
    {
        $agent = $this->agent('Boundary Agent');

        config(['workforce.auto_leave_explanation.starts_at' => '2026-12-10']);
        $this->autoLeave($agent, '2026-12-09');

        $this->actingAs($agent)->get(route('dashboard'))->assertOk();

        $this->autoLeave($agent, '2026-12-15');
        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertRedirect(route('workforce.absence-explanation'));

        WorkforceAutoLeaveIncident::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-15')
            ->update(['reversed_at' => now()]);

        $this->actingAs($agent)->get(route('dashboard'))->assertOk();

        $this->autoLeave($agent, '2026-12-16');
        $this->actingAs($agent)->get(route('dashboard'))->assertOk();

        WorkforceAutoLeaveIncident::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-16')
            ->update(['reversed_at' => null]);
        $this->autoLeave($agent, '2026-12-14');
        config(['workforce.auto_leave_explanation.enabled' => false]);

        $this->actingAs($agent)->get(route('dashboard'))->assertOk();
    }

    public function test_superadmin_bypass_skips_the_explanation_gate(): void
    {
        $owner = User::factory()->create(['name' => 'Owner']);
        $owner->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        $this->autoLeave($owner, '2026-12-15');

        $this->actingAs($owner)->get(route('dashboard'))->assertOk();
    }

    private function agent(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function autoLeave(User $user, string $workDate): WorkforceAutoLeaveIncident
    {
        return WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'shift_start' => '10:00',
            'grace_minutes' => 20,
            'prior_incidents' => 0,
            'marked_at' => now(),
        ]);
    }
}
