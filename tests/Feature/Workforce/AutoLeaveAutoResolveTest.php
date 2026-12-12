<?php

namespace Tests\Feature\Workforce;

use App\Enums\AttendanceDayStatus;
use App\Enums\AttendanceMatrixCellKind;
use App\Enums\WorkCalendarDayStatus;
use App\Enums\LateLoginBlockStatus;
use App\Enums\LateLoginBlockTrigger;
use App\Enums\WorkSessionOrigin;
use App\Models\LateLoginUnblock;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Models\WorkSession;
use App\Services\Operations\LateLoginGateService;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginAutoLeaveRecorder;
use App\Services\Workforce\AutoLeaveAutoResolver;
use App\Services\Workforce\PayrollMonthLockService;
use App\Support\Workforce\AttendanceMatrixCellMapper;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AutoLeaveAutoResolveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
        config([
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_unblock_resolves_active_auto_leave_to_late_and_preserves_minutes_late(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:35:00', 'Asia/Kolkata'));

        $agent = $this->scheduledAgent();
        $shipra = $this->shipra();
        $this->seedAutoLeave($agent, '2026-12-09', minutesLate: 30);

        $block = LateLoginUnblock::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-09',
            'status' => LateLoginBlockStatus::Blocked,
            'trigger_type' => LateLoginBlockTrigger::Severe30,
            'minutes_late' => 30,
            'monthly_late_count' => 1,
            'blocked_at' => now(),
        ]);

        app(LateLoginGateService::class)->unblock($block, $shipra, 'Approved');

        $incident = WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-09')->first();
        $this->assertNotNull($incident?->reversed_at);
        $this->assertSame($shipra->id, $incident->reversed_by_user_id);
        $this->assertSame('auto_resolved_on_unblock', $incident->reversal_reason);

        $day = WorkforceAttendanceDay::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-09')->first();
        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::Late, $day->status);
        $this->assertSame(30, $day->minutes_late);
        $this->assertFalse($day->is_on_leave);

        $stillCounts = app(ShiftNoLoginAutoLeaveRecorder::class)->priorIncidentCounts(
            [$agent->id],
            Carbon::parse('2026-12-10', 'Asia/Kolkata'),
        );
        $this->assertSame(1, $stillCounts[$agent->id] ?? 0);
    }

    public function test_desktop_login_resolves_auto_leave_to_late_without_blocking_login(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:25:00', 'Asia/Kolkata'));

        $agent = $this->scheduledAgent();
        $this->seedAutoLeave($agent, '2026-12-03');

        $this->login($agent)
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($agent);
        $this->assertDatabaseHas('work_sessions', ['user_id' => $agent->id]);

        $incident = WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-03')->first();
        $this->assertNotNull($incident?->reversed_at);
        $this->assertSame('auto_resolved_on_login', $incident->reversal_reason);

        $day = WorkforceAttendanceDay::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-03')->first();
        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::Late, $day->status);
        $this->assertGreaterThan(0, (int) $day->minutes_late);
        $this->assertSame(
            AttendanceMatrixCellKind::Late,
            app(AttendanceMatrixCellMapper::class)->kindFor($day, Carbon::parse('2026-12-03'), Carbon::parse('2026-12-03')),
        );
    }

    public function test_payroll_locked_month_is_never_modified_by_resolver(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:25:00', 'Asia/Kolkata'));

        $super = User::factory()->create(['is_active' => true]);
        $super->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        app(PayrollMonthLockService::class)->lock(Carbon::parse('2026-12-01'), $super, 'Locked');

        $agent = $this->scheduledAgent();
        $this->seedAutoLeave($agent, '2026-12-03');

        $result = app(AutoLeaveAutoResolver::class)->resolveIfActive(
            $agent,
            Carbon::parse('2026-12-03', 'Asia/Kolkata'),
            'auto_resolved_on_login',
        );

        $this->assertNull($result);
        $this->assertNull(
            WorkforceAutoLeaveIncident::query()
                ->where('user_id', $agent->id)
                ->whereDate('work_date', '2026-12-03')
                ->value('reversed_at')
        );
    }

    public function test_resolve_worked_auto_leaves_command_skips_genuine_no_shows(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Kolkata'));

        $worked = $this->scheduledAgent('worked@example.com');
        $noShow = $this->scheduledAgent('noshow@example.com');

        $this->seedAutoLeave($worked, '2026-12-05');
        $this->seedAutoLeave($noShow, '2026-12-06');

        WorkSession::query()->create([
            'user_id' => $worked->id,
            'work_date' => '2026-12-05',
            'login_at' => Carbon::parse('2026-12-05 10:22:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-05 18:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'on_time_login' => false,
        ]);

        Artisan::call('desk:resolve-worked-auto-leaves', ['--month' => '2026-12']);
        $this->assertStringContainsString('With desktop work session (resolve candidates): 1', Artisan::output());
        $this->assertNull(WorkforceAutoLeaveIncident::query()->where('user_id', $worked->id)->whereDate('work_date', '2026-12-05')->value('reversed_at'));
        $this->assertNull(WorkforceAutoLeaveIncident::query()->where('user_id', $noShow->id)->whereDate('work_date', '2026-12-06')->value('reversed_at'));

        Artisan::call('desk:resolve-worked-auto-leaves', ['--month' => '2026-12', '--apply' => true]);

        $this->assertNotNull(WorkforceAutoLeaveIncident::query()->where('user_id', $worked->id)->whereDate('work_date', '2026-12-05')->value('reversed_at'));
        $this->assertNull(WorkforceAutoLeaveIncident::query()->where('user_id', $noShow->id)->whereDate('work_date', '2026-12-06')->value('reversed_at'));

        $resolvedDay = WorkforceAttendanceDay::query()->where('user_id', $worked->id)->whereDate('work_date', '2026-12-05')->first();
        $this->assertSame(AttendanceDayStatus::Late, $resolvedDay?->status);
    }

    public function test_attendance_page_hides_empty_late_login_panel_and_renders_compact_ui(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 11:00:00', 'Asia/Kolkata'));

        $admin = User::factory()->create(['is_active' => true, 'name' => 'Ops Admin']);
        $admin->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        $agent = $this->scheduledAgent('matrix@example.com');
        $agent->update(['name' => 'Matrix Agent']);

        $this->seedAutoLeave($agent, '2026-12-03');

        $this->actingAs($admin)
            ->get(route('workforce-management.attendance.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertDontSee('No blocked logins today', false)
            ->assertSee('wm-action-strip', false)
            ->assertSee('data-auto-leave-override', false)
            ->assertSee('wm-matrix-col--today', false)
            ->assertSee('attendance-matrix-scan-col', false)
            ->assertSee('wm-toolbar--with-payroll', false);
    }

    private function seedAutoLeave(User $user, string $workDate, int $minutesLate = 0): WorkforceAutoLeaveIncident
    {
        $incident = WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'shift_start' => '10:00:00',
            'grace_minutes' => 20,
            'prior_incidents' => 0,
            'marked_at' => now(),
        ]);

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
            'minutes_late' => $minutesLate,
            'computed_at' => now(),
            'source_version' => 1,
        ]);

        return $incident;
    }

    private function login(User $user): TestResponse
    {
        return $this->from(route('login'))->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
            'desk_device_hint' => 'desktop',
        ]);
    }

    private function scheduledAgent(string $email = 'agent@example.com'): User
    {
        $agent = User::factory()->create([
            'is_active' => true,
            'email' => $email,
            'name' => 'Late Agent',
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $agent->id,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'weekly_off_days' => [Carbon::SUNDAY],
            'effective_from' => '2000-01-01',
        ]);

        return $agent->fresh();
    }

    private function shipra(): User
    {
        $shipra = User::factory()->create([
            'is_active' => true,
            'email' => 'shipra@radiumbox.com',
            'name' => 'Shipra',
        ]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $shipra;
    }
}