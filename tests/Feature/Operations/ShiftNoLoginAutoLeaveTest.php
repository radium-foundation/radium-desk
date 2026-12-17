<?php

namespace Tests\Feature\Operations;

use App\Enums\AttendanceDayStatus;
use App\Enums\AttendanceMatrixCellKind;
use App\Enums\WorkCalendarDayStatus;
use App\Enums\CompanyHolidayType;
use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkforceAuditEvent;
use App\Enums\WorkSessionOrigin;
use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\AuditLog;
use App\Models\CompanyHoliday;
use App\Models\LeaveRequest;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Models\WorkSession;
use App\Services\Operations\AttendanceRegisterService;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginAutoLeaveRecorder;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginTelegramService;
use App\Services\Workforce\AutoLeavePresentOverrideService;
use App\Support\Workforce\AttendanceMatrixCellMapper;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Cases\CreatesOpenServiceCase;
use Tests\TestCase;

class ShiftNoLoginAutoLeaveTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    private const CHAT = '-1001234567890';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedDeskRoles();
        $this->withoutVite();
        config(['workforce.leave_approver.email' => 'shipra@radiumbox.com']);
        config([
            'team_telegram_broadcasts.no_login_enabled' => true,
            'team_telegram_broadcasts.no_login_group_enabled' => true,
            'team_telegram_broadcasts.no_login_excluded_emails' => '',
            'agent_performance_telegram.group_chat_id' => self::CHAT,
            'services.telegram.bot_token' => 'test-bot-token',
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
        ]);
        $this->enableTelegramNotifications();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 91]], 200),
        ]);
    }

    public function test_daily_leave_notice_is_0950_ist_and_no_login_checks_every_five_minutes(): void
    {
        $events = collect(app(Schedule::class)->events());
        $leave = $events->first(fn ($event): bool => str_contains($event->command ?? '', 'operations:send-daily-leave-telegram')
            && ! str_contains($event->command ?? '', 'no-login'));
        $noLogin = $events->first(fn ($event): bool => str_contains($event->command ?? '', 'operations:send-shift-no-login-telegram'));

        $this->assertNotNull($leave);
        $this->assertNotNull($noLogin);
        $this->assertSame('50 9 * * 1-6', $leave->getExpression());
        $this->assertSame('Asia/Kolkata', $leave->timezone);
        $this->assertSame('*/5 * * * *', $noLogin->getExpression());
        $this->assertSame('Asia/Kolkata', $noLogin->timezone);
    }

    public function test_monthly_grace_tightens_and_resets_on_the_first_of_the_next_month(): void
    {
        $agent = $this->agent('Kanchan');
        $cases = [
            ['2026-12-01', '10:19:00', '10:20:00', 20, 0],
            ['2026-12-02', '10:14:00', '10:15:00', 15, 1],
            ['2026-12-03', '10:09:00', '10:10:00', 10, 2],
            ['2026-12-04', '10:04:00', '10:05:00', 5, 3],
            ['2026-12-05', '10:04:00', '10:05:00', 5, 4],
        ];

        foreach ($cases as [$date, $early, $due, $grace, $prior]) {
            $before = $this->alerts()->run($date, $date.' '.$early, true);
            $this->assertSame([], $before['messages'], $date.' should still be inside the grace window.');

            $marked = $this->alerts()->run($date, $date.' '.$due, false);
            $this->assertSame('sent', $marked['status'], $date);
            $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login', $marked['messages'][0]);

            $incident = WorkforceAutoLeaveIncident::query()->whereDate('work_date', $date)->first();
            $this->assertNotNull($incident);
            $this->assertSame($grace, $incident->grace_minutes);
            $this->assertSame($prior, $incident->prior_incidents);
            $this->assertNull($incident->reversed_at);
        }

        $this->assertSame([], $this->alerts()->run('2026-12-06', '2026-12-06 12:00:00', true)['messages']);
        $this->assertSame(5, WorkforceAutoLeaveIncident::query()->count());

        $nextMonthEarly = $this->alerts()->run('2027-01-01', '2027-01-01 10:19:00', true);
        $nextMonth = $this->alerts()->run('2027-01-01', '2027-01-01 10:20:00', false);

        $this->assertSame([], $nextMonthEarly['messages']);
        $this->assertSame('sent', $nextMonth['status']);
        $january = WorkforceAutoLeaveIncident::query()->whereDate('work_date', '2027-01-01')->first();
        $this->assertNotNull($january);
        $this->assertSame(20, $january->grace_minutes);
        $this->assertSame(0, $january->prior_incidents);
        $this->assertNotNull($agent->id);
    }

    public function test_desktop_login_before_the_threshold_prevents_auto_leave_and_mobile_does_not(): void
    {
        $desktop = $this->agent('Desktop Dev');
        $mobile = $this->agent('Mobile Meera');
        $this->seedSession($desktop, '2026-12-03', '2026-12-03 10:10:00', null, true);
        $this->seedSession($mobile, '2026-12-03', '2026-12-03 10:00:00', null, false);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 10:35:00', false);

        $this->assertStringContainsString('• Mobile — Marked Auto Leave due to non-login', $result['messages'][0]);
        $this->assertStringNotContainsString('Desktop', $result['messages'][0]);
        $this->assertSame(1, WorkforceAutoLeaveIncident::query()->count());
        $this->assertTrue(WorkforceAutoLeaveIncident::query()->where('user_id', $mobile->id)->exists());
        $this->assertFalse(WorkforceAutoLeaveIncident::query()->where('user_id', $desktop->id)->exists());

        $day = WorkforceAttendanceDay::query()->where('user_id', $mobile->id)->first();
        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::OnLeave, $day->status);
        $this->assertSame(WorkforceAutoLeaveIncident::STATUS_REASON, $day->status_reason);
        $this->assertSame(
            AttendanceMatrixCellKind::AutoLeave,
            app(AttendanceMatrixCellMapper::class)->kindFor($day, Carbon::parse('2026-12-03'), Carbon::parse('2026-12-03')),
        );
    }

    public function test_repeated_ticks_and_dry_run_do_not_duplicate_the_mark_or_the_alert(): void
    {
        $this->agent('Kanchan');

        $first = $this->alerts()->run('2026-12-03', '2026-12-03 10:35:00', false);
        $again = $this->alerts()->run('2026-12-03', '2026-12-03 10:40:00', false);

        $this->assertSame('sent', $first['status']);
        $this->assertSame('skipped', $again['status']);
        Http::assertSentCount(1);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertSame(1, WorkforceAutoLeaveIncident::query()->count());
        $this->assertSame(1, WorkforceAttendanceDay::query()->count());

        $exit = Artisan::call('operations:send-shift-no-login-telegram', [
            '--date' => '2026-12-04',
            '--now' => '2026-12-04 10:35:00',
            '--dry-run' => true,
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login', $output);
        $this->assertStringContainsString('Dry-run only.', $output);
        Http::assertSentCount(1);
        $this->assertSame(1, WorkforceAutoLeaveIncident::query()->count());
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_late_desktop_login_auto_resolves_to_late_until_hr_or_super_admin_marks_present(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 11:00:00', 'Asia/Kolkata'));
        $agent = $this->agent('Kanchan');
        $shipra = $this->staff(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN, 'Shipra');
        $shipra->forceFill(['email' => 'shipra@radiumbox.com'])->save();
        $super = $this->staff(RolePermissionSeeder::ROLE_SUPERADMIN, 'Ravi');
        $other = $this->agent('Avinash');

        $this->seedSession($agent, '2026-12-02', '2026-12-02 10:00:00', '2026-12-02 18:00:00', true);
        $this->seedSession($other, '2026-12-03', '2026-12-03 10:00:00', '2026-12-03 18:00:00', true);
        $this->alerts()->run('2026-12-03', '2026-12-03 10:35:00', false);
        $this->alerts()->run('2026-12-02', '2026-12-02 10:35:00', false);
        $this->assertNull(WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-03')->first()?->reversed_at);

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-03',
            'login_at' => Carbon::parse('2026-12-03 10:50:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-03 18:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'on_time_login' => false,
            'active_duration_seconds' => 600,
        ]);

        app(\App\Services\Workforce\AutoLeaveAutoResolver::class)->resolveIfActive(
            $agent,
            Carbon::parse('2026-12-03', 'Asia/Kolkata'),
            'auto_resolved_on_login',
            null,
            Carbon::parse('2026-12-03 10:50:00', 'Asia/Kolkata'),
        );

        $day = WorkforceAttendanceDay::query()
            ->where('user_id', $agent->id)
            ->whereDate('work_date', '2026-12-03')
            ->first();

        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::Late, $day->status);
        $this->assertGreaterThan(0, (int) $day->minutes_late);
        $this->assertNotNull(WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-03')->first()?->reversed_at);

        $refreshed = app(AttendanceRegisterService::class)->refreshDay(
            $agent->fresh(),
            Carbon::parse('2026-12-03', 'Asia/Kolkata'),
            Carbon::parse('2026-12-03 18:00:00', 'Asia/Kolkata'),
            false,
        );

        $this->assertNotNull($refreshed);
        $this->assertSame(AttendanceDayStatus::Late, $refreshed->status);

        $this->actingAs($agent)
            ->post(route('workforce-management.attendance.auto-leave-present'), [
                'user_id' => $agent->id,
                'work_date' => '2026-12-03',
                'month' => '2026-12',
                'reason' => 'I logged in late',
            ])
            ->assertForbidden();

        Carbon::setTestNow(Carbon::parse('2026-12-04 11:00:00', 'Asia/Kolkata'));
        WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-04',
            'shift_start' => '10:00:00',
            'grace_minutes' => 15,
            'prior_incidents' => 1,
            'marked_at' => now(),
        ]);
        WorkforceAttendanceDay::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-04',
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
        $this->assertNull(WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-04')->first()?->reversed_at);

        app(AutoLeavePresentOverrideService::class)->markPresent(
            actor: $shipra,
            userId: $agent->id,
            workDate: '2026-12-04',
            reason: 'Client visit was approved',
        );

        $incident = WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-04')->first();
        $this->assertNotNull($incident);
        $this->assertNotNull($incident->reversed_at);
        $this->assertSame($shipra->id, $incident->reversed_by_user_id);
        $this->assertSame('Client visit was approved', $incident->reversal_reason);

        $present = WorkforceAttendanceDay::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-04')->first();
        $this->assertNotNull($present);
        $this->assertSame(AttendanceDayStatus::OnTime, $present->status);
        $this->assertSame(WorkforceAutoLeaveIncident::OVERRIDE_STATUS_REASON, $present->status_reason);
        $this->assertSame(
            AttendanceMatrixCellKind::Present,
            app(AttendanceMatrixCellMapper::class)->kindFor($present, Carbon::parse('2026-12-04'), Carbon::parse('2026-12-04')),
        );

        $kept = app(AttendanceRegisterService::class)->refreshDay(
            $agent->fresh(),
            Carbon::parse('2026-12-04', 'Asia/Kolkata'),
        );
        $this->assertSame(AttendanceDayStatus::OnTime, $kept?->status);
        $this->assertSame(1, WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-04')->count());

        $audit = AuditLog::query()
            ->where('event', WorkforceAuditEvent::AutoLeaveMarkedPresent->value)
            ->where('auditable_id', $incident->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($shipra->id, $audit->user_id);
        $this->assertSame('present', $audit->new_values['new_status'] ?? null);
        $this->assertSame('Client visit was approved', $audit->new_values['reason'] ?? null);
        $this->assertSame($shipra->id, $audit->new_values['reversed_by_user_id'] ?? null);

        $stillCounts = app(ShiftNoLoginAutoLeaveRecorder::class)->priorIncidentCounts(
            [$agent->id],
            Carbon::parse('2026-12-05', 'Asia/Kolkata'),
        );
        $this->assertSame(2, $stillCounts[$agent->id] ?? 0);

        WorkSession::query()->whereNull('logout_at')->update([
            'logout_at' => Carbon::parse('2026-12-03 18:00:00', 'Asia/Kolkata'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:00', 'Asia/Kolkata'));
        $secondEarly = $this->alerts()->run('2026-12-05', '2026-12-05 10:09:00', true);
        $second = $this->alerts()->run('2026-12-05', '2026-12-05 10:10:00', false);
        $this->assertSame([], $secondEarly['messages']);
        $this->assertSame('sent', $second['status']);
        $this->assertSame(10, WorkforceAutoLeaveIncident::query()->where('user_id', $agent->id)->whereDate('work_date', '2026-12-05')->first()?->grace_minutes);

        app(AutoLeavePresentOverrideService::class)->markPresent(
            actor: $super,
            userId: $other->id,
            workDate: '2026-12-02',
            reason: 'Super admin correction',
        );

        $avinash = WorkforceAutoLeaveIncident::query()->where('user_id', $other->id)->whereDate('work_date', '2026-12-02')->first();
        $this->assertNotNull($avinash?->reversed_at);
        $this->assertSame($super->id, $avinash->reversed_by_user_id);
        $this->assertSame(
            AttendanceDayStatus::OnTime,
            WorkforceAttendanceDay::query()->where('user_id', $other->id)->whereDate('work_date', '2026-12-02')->first()?->status,
        );
    }

    public function test_first_strike_triggers_at_ten_twenty_and_ten_thirty_does_not_slip_through(): void
    {
        $this->agent('Kanchan');

        $this->assertSame([], $this->alerts()->run('2026-12-03', '2026-12-03 10:19:00', true)['messages']);

        $preview = $this->alerts()->run('2026-12-03', '2026-12-03 10:30:00', true);
        $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login (20 min)', $preview['messages'][0]);
        $this->assertSame(0, WorkforceAutoLeaveIncident::query()->count());

        $marked = $this->alerts()->run('2026-12-03', '2026-12-03 10:20:00', false);

        $this->assertSame('sent', $marked['status']);
        $incident = WorkforceAutoLeaveIncident::query()->first();
        $this->assertNotNull($incident);
        $this->assertSame(20, $incident->grace_minutes);
        $this->assertSame(0, $incident->prior_incidents);
    }

    public function test_three_prior_late_desktop_logins_cut_the_fourth_day_to_ten_minutes(): void
    {
        $absent = $this->agent('Kanchan');
        $present = $this->agent('Meera');

        foreach (['2026-12-01' => '10:12:00', '2026-12-02' => '10:14:00', '2026-12-03' => '10:15:00'] as $date => $time) {
            $this->seedSession($absent, $date, $date.' '.$time, $date.' 18:00:00', true);
            $this->seedSession($present, $date, $date.' '.$time, $date.' 18:00:00', true);
        }

        $this->seedSession($present, '2026-12-04', '2026-12-04 10:09:00', null, true);

        $this->assertSame([], $this->alerts()->run('2026-12-04', '2026-12-04 10:09:00', true)['messages']);

        $due = $this->alerts()->run('2026-12-04', '2026-12-04 10:10:00', false);

        $this->assertSame('sent', $due['status']);
        $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login (late-login limit, 10 min)', $due['messages'][0]);
        $this->assertStringNotContainsString('Meera', $due['messages'][0]);

        $incident = WorkforceAutoLeaveIncident::query()->where('user_id', $absent->id)->whereDate('work_date', '2026-12-04')->first();
        $this->assertNotNull($incident);
        $this->assertSame(10, $incident->grace_minutes);
        $this->assertSame(0, $incident->prior_incidents);
        $this->assertFalse(WorkforceAutoLeaveIncident::query()->where('user_id', $present->id)->exists());
    }

    public function test_two_prior_late_logins_keep_the_twenty_minute_cutoff(): void
    {
        $agent = $this->agent('Kanchan');
        $this->seedSession($agent, '2026-12-01', '2026-12-01 10:12:00', '2026-12-01 18:00:00', true);
        $this->seedSession($agent, '2026-12-02', '2026-12-02 10:14:00', '2026-12-02 18:00:00', true);

        $this->assertSame([], $this->alerts()->run('2026-12-03', '2026-12-03 10:10:00', true)['messages']);
        $this->assertSame([], $this->alerts()->run('2026-12-03', '2026-12-03 10:19:00', true)['messages']);

        $due = $this->alerts()->run('2026-12-03', '2026-12-03 10:20:00', false);

        $this->assertSame('sent', $due['status']);
        $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login (20 min)', $due['messages'][0]);
        $this->assertStringNotContainsString('late-login limit', $due['messages'][0]);
        $incident = WorkforceAutoLeaveIncident::query()->whereDate('work_date', '2026-12-03')->first();
        $this->assertNotNull($incident);
        $this->assertSame(20, $incident->grace_minutes);
        $this->assertSame(0, $incident->prior_incidents);
    }

    public function test_exactly_ten_minutes_and_non_desktop_sessions_are_not_late_days(): void
    {
        $agent = $this->agent('Kanchan');
        $this->seedSession($agent, '2026-12-01', '2026-12-01 10:10:00', '2026-12-01 18:00:00', true);
        $this->seedSession($agent, '2026-12-02', '2026-12-02 10:20:00', '2026-12-02 18:00:00', false);
        $this->seedSession($agent, '2026-12-03', '2026-12-03 10:12:00', '2026-12-03 18:00:00', true);

        $counts = app(ShiftNoLoginAutoLeaveRecorder::class)->priorLateLoginDayCounts(
            [$agent->id],
            Carbon::parse('2026-12-04', 'Asia/Kolkata'),
        );

        $this->assertSame(1, $counts[$agent->id] ?? 0);
        $this->assertSame([], $this->alerts()->run('2026-12-04', '2026-12-04 10:19:00', true)['messages']);

        $due = $this->alerts()->run('2026-12-04', '2026-12-04 10:20:00', false);
        $this->assertSame('sent', $due['status']);
        $this->assertSame(20, WorkforceAutoLeaveIncident::query()->whereDate('work_date', '2026-12-04')->first()?->grace_minutes);
    }

    public function test_leave_week_off_holiday_and_auto_leave_days_are_not_late_login_days(): void
    {
        $agent = $this->agent('Kanchan');
        $this->seedSession($agent, '2026-12-01', '2026-12-01 10:12:00', '2026-12-01 18:00:00', true);
        $this->seedSession($agent, '2026-12-02', '2026-12-02 10:14:00', '2026-12-02 18:00:00', true);
        LeaveRequest::query()->create([
            'user_id' => $agent->id,
            'start_date' => '2026-12-03',
            'end_date' => '2026-12-03',
            'reason' => 'Approved leave',
            'duration' => LeaveDuration::FullDay,
            'status' => LeaveRequestStatus::Approved,
        ]);
        $this->seedSession($agent, '2026-12-03', '2026-12-03 10:30:00', '2026-12-03 18:00:00', true);

        $marked = $this->alerts()->run('2026-12-04', '2026-12-04 10:20:00', false);
        $this->assertSame('sent', $marked['status']);
        $this->assertSame(20, WorkforceAutoLeaveIncident::query()->whereDate('work_date', '2026-12-04')->first()?->grace_minutes);
        $this->seedSession($agent, '2026-12-04', '2026-12-04 10:40:00', '2026-12-04 18:00:00', true);

        CompanyHoliday::query()->create([
            'holiday_date' => '2026-12-05',
            'name' => 'Company Day',
            'type' => CompanyHolidayType::Company,
        ]);
        $this->seedSession($agent, '2026-12-05', '2026-12-05 10:30:00', '2026-12-05 18:00:00', true);
        $this->seedSession($agent, '2026-12-06', '2026-12-06 10:30:00', '2026-12-06 18:00:00', true);

        $counts = app(ShiftNoLoginAutoLeaveRecorder::class)->priorLateLoginDayCounts(
            [$agent->id],
            Carbon::parse('2026-12-08', 'Asia/Kolkata'),
        );
        $this->assertSame(2, $counts[$agent->id] ?? 0);

        $this->assertSame([], $this->alerts()->run('2026-12-08', '2026-12-08 10:14:00', true)['messages']);
        $due = $this->alerts()->run('2026-12-08', '2026-12-08 10:15:00', false);
        $this->assertSame('sent', $due['status']);
        $incident = WorkforceAutoLeaveIncident::query()->whereDate('work_date', '2026-12-08')->first();
        $this->assertNotNull($incident);
        $this->assertSame(15, $incident->grace_minutes);
        $this->assertSame(1, $incident->prior_incidents);
    }

    public function test_late_login_limit_does_not_loosen_the_five_minute_rung(): void
    {
        $agent = $this->agent('Kanchan');

        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->assertSame('sent', $this->alerts()->run($date, $date.' 10:30:00', false)['status']);
        }

        $this->seedSession($agent, '2026-12-04', '2026-12-04 10:12:00', '2026-12-04 18:00:00', true);
        $this->seedSession($agent, '2026-12-05', '2026-12-05 10:14:00', '2026-12-05 18:00:00', true);
        $this->seedSession($agent, '2026-12-07', '2026-12-07 10:15:00', '2026-12-07 18:00:00', true);

        $this->assertSame([], $this->alerts()->run('2026-12-08', '2026-12-08 10:04:00', true)['messages']);
        $due = $this->alerts()->run('2026-12-08', '2026-12-08 10:05:00', false);
        $this->assertSame('sent', $due['status']);
        $this->assertStringContainsString('(5 min)', $due['messages'][0]);
        $this->assertStringNotContainsString('late-login limit', $due['messages'][0]);
        $this->assertSame(5, WorkforceAutoLeaveIncident::query()->whereDate('work_date', '2026-12-08')->first()?->grace_minutes);
    }

    public function test_agents_and_admins_with_a_shift_are_evaluated_and_super_admin_is_exempt(): void
    {
        $this->agent('Pooja');
        $this->scheduledStaff(RolePermissionSeeder::ROLE_ADMIN, 'Neha');
        $owner = $this->scheduledStaff(RolePermissionSeeder::ROLE_SUPERADMIN, 'Ravi');
        $owner->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 10:20:00', true);
        $message = $result['messages'][0] ?? '';

        $this->assertStringContainsString('• Pooja — Marked Auto Leave due to non-login', $message);
        $this->assertStringContainsString('• Neha — Marked Auto Leave due to non-login', $message);
        $this->assertStringNotContainsString('Ravi', $message);
    }

    private function alerts(): ShiftNoLoginTelegramService
    {
        return app(ShiftNoLoginTelegramService::class);
    }

    private function agent(string $name): User
    {
        return $this->scheduledStaff(RolePermissionSeeder::ROLE_AGENT, $name);
    }

    private function scheduledStaff(string $role, string $name): User
    {
        $user = $this->staff($role, $name);
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'effective_from' => '2000-01-01',
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'weekly_off_days' => [0],
        ]);

        return $user;
    }

    private function seedSession(User $user, string $workDate, string $loginAt, ?string $logoutAt, bool $attributable): void
    {
        WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'login_at' => Carbon::parse($loginAt, 'Asia/Kolkata'),
            'logout_at' => $logoutAt === null ? null : Carbon::parse($logoutAt, 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => $attributable,
            'active_duration_seconds' => 600,
            'idle_duration_seconds' => 0,
            'last_activity_at' => Carbon::parse($loginAt, 'Asia/Kolkata'),
        ]);
    }
}
