<?php

namespace Tests\Feature\Operations;

use App\Enums\CompanyHolidayType;
use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkSessionOrigin;
use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\CompanyHoliday;
use App\Models\LeaveRequest;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Operations\AttendanceDayCalculator;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginTelegramService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Cases\CreatesOpenServiceCase;
use Tests\TestCase;

class ShiftNoLoginTelegramTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    private const CHAT = '-1001234567890';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedDeskRoles();
        config([
            'team_telegram_broadcasts.no_login_enabled' => true,
            'team_telegram_broadcasts.no_login_group_enabled' => true,
            'team_telegram_broadcasts.no_login_excluded_emails' => '',
            'agent_performance_telegram.group_chat_id' => self::CHAT,
            'services.telegram.bot_token' => 'test-bot-token',
        ]);
        $this->enableTelegramNotifications();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200),
        ]);
    }

    public function test_nine_am_shift_first_miss_is_due_at_nine_twenty(): void
    {
        $agent = $this->agent('Kanchan', '09:00:00');

        $early = $this->alerts()->run('2026-12-03', '2026-12-03 09:19:00', true);
        $due = $this->alerts()->run('2026-12-03', '2026-12-03 09:20:00', true);

        $this->assertSame([], $early['messages']);
        $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login', $due['messages'][0]);
        $this->assertStringContainsString('Auto Leave · 3 Dec 2026', $due['messages'][0]);
        $this->assertStringNotContainsString('1h+ past shift start', $due['messages'][0]);
        $this->assertStringNotContainsString('Absent', $due['messages'][0]);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertNotNull($agent->id);
    }

    public function test_ten_am_shift_becomes_due_at_ten_twenty_and_ten_thirty_does_not_slip_through(): void
    {
        $this->agent('Avinash', '10:00:00');

        $early = $this->alerts()->run('2026-12-03', '2026-12-03 10:19:00', true);
        $due = $this->alerts()->run('2026-12-03', '2026-12-03 10:20:00', true);
        $later = $this->alerts()->run('2026-12-03', '2026-12-03 10:30:00', true);

        $this->assertSame([], $early['messages']);
        $this->assertStringContainsString('• Avinash — Marked Auto Leave due to non-login', $due['messages'][0]);
        $this->assertStringContainsString('(20 min)', $due['messages'][0]);
        $this->assertStringContainsString('• Avinash — Marked Auto Leave due to non-login', $later['messages'][0]);
        $this->assertStringContainsString('Auto Leave · 3 Dec 2026', $due['messages'][0]);
        $this->assertStringNotContainsString('1h+ past shift start', $due['messages'][0]);
    }

    public function test_six_pm_shift_becomes_due_at_six_twenty_on_that_work_date(): void
    {
        $this->agent('Night', '18:00:00', '10:00:00');

        $early = $this->alerts()->run('2026-12-03', '2026-12-03 18:19:00', true);
        $due = $this->alerts()->run('2026-12-03', '2026-12-03 18:20:00', true);

        $this->assertSame([], $early['messages']);
        $this->assertStringContainsString('• Night — Marked Auto Leave due to non-login', $due['messages'][0]);
        $this->assertStringContainsString('Auto Leave · 3 Dec 2026', $due['messages'][0]);
        $this->assertStringNotContainsString('1h+ past shift start', $due['messages'][0]);
    }

    public function test_employees_keep_their_own_shift_times(): void
    {
        $this->agent('Early', '09:00:00');
        $this->agent('Later', '10:00:00');

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 10:00:00', true);

        $this->assertStringContainsString('• Early', $result['messages'][0]);
        $this->assertStringNotContainsString('Later', $result['messages'][0]);
    }

    public function test_effective_dated_schedule_is_the_only_covering_row(): void
    {
        $agent = $this->agent('Moved', '09:00:00');
        TeamMemberWorkSchedule::query()->where('user_id', $agent->id)->update([
            'effective_to' => '2026-12-02',
        ]);
        $this->schedule($agent, '10:00:00', '18:00:00', [0], '2026-12-03', null);

        $old = $this->alerts()->run('2026-12-03', '2026-12-03 09:30:00', true);
        $current = $this->alerts()->run('2026-12-03', '2026-12-03 10:35:00', true);

        $this->assertSame([], $old['messages']);
        $this->assertStringContainsString('• Moved', $current['messages'][0]);
    }

    public function test_sunday_off_monday_off_and_other_weekly_offs_are_skipped(): void
    {
        $sunday = $this->agent('Sunday Off', '09:00:00', '18:00:00', [0]);
        $this->assertSame([], $this->alerts()->run('2026-12-06', '2026-12-06 12:00:00', true)['messages']);
        $sunday->forceFill(['is_active' => false])->save();

        $monday = $this->agent('Monday Off', '09:00:00', '18:00:00', [1]);
        $this->assertSame([], $this->alerts()->run('2026-12-07', '2026-12-07 12:00:00', true)['messages']);
        $monday->forceFill(['is_active' => false])->save();

        $this->agent('Wednesday Off', '09:00:00', '18:00:00', [3]);
        $this->assertSame([], $this->alerts()->run('2026-12-02', '2026-12-02 12:00:00', true)['messages']);
    }

    public function test_company_holiday_skips_the_alert(): void
    {
        $this->agent('Holiday', '09:00:00');
        CompanyHoliday::query()->create([
            'holiday_date' => '2026-12-03',
            'name' => 'Company Day',
            'type' => CompanyHolidayType::Company,
        ]);

        $this->assertSame([], $this->alerts()->run('2026-12-03', '2026-12-03 12:00:00', true)['messages']);
    }

    public function test_approved_full_day_and_half_day_leave_are_excluded(): void
    {
        $full = $this->agent('Full Leave', '09:00:00');
        $half = $this->agent('Half Leave', '09:00:00');
        $this->leave($full, LeaveRequestStatus::Approved, LeaveDuration::FullDay);
        $this->leave($half, LeaveRequestStatus::Approved, LeaveDuration::HalfDay);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', true);

        $this->assertSame([], $result['messages']);
    }

    public function test_pending_rejected_and_cancelled_leave_do_not_excuse(): void
    {
        $pending = $this->agent('Pending', '09:00:00');
        $rejected = $this->agent('Rejected', '09:00:00');
        $cancelled = $this->agent('Cancelled', '09:00:00');
        $this->leave($pending, LeaveRequestStatus::Pending, LeaveDuration::FullDay);
        $this->leave($rejected, LeaveRequestStatus::Rejected, LeaveDuration::FullDay);
        $this->leave($cancelled, LeaveRequestStatus::Cancelled, LeaveDuration::HalfDay);

        $message = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', true)['messages'][0];

        $this->assertStringContainsString('• Pending', $message);
        $this->assertStringContainsString('• Rejected', $message);
        $this->assertStringContainsString('• Cancelled', $message);
    }

    public function test_missing_or_duplicate_schedules_fail_closed_for_that_employee(): void
    {
        $missing = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'No Schedule');
        $duplicate = $this->agent('Two Schedules', '09:00:00');
        $this->schedule($duplicate, '10:00:00', '18:00:00', [0]);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 12:00:00', true);

        $this->assertSame([], $result['messages']);
        $this->assertNotNull($missing->id);
    }

    public function test_inactive_and_non_attendance_tracked_staff_are_excluded(): void
    {
        $inactive = $this->agent('Inactive', '09:00:00');
        $inactive->forceFill(['is_active' => false])->save();
        $this->staff(RolePermissionSeeder::ROLE_SUPERADMIN, 'Owner');

        $this->assertSame([], $this->alerts()->run('2026-12-03', '2026-12-03 12:00:00', true)['messages']);
    }

    public function test_started_session_open_overnight_session_and_logout_today_are_recognized(): void
    {
        $started = $this->agent('Started', '09:00:00');
        $open = $this->agent('Open Overnight', '09:00:00');
        $carried = $this->agent('Carried', '09:00:00');
        $historical = $this->agent('Historical', '09:00:00');
        $nonAttributable = $this->agent('Ignored Session', '09:00:00');
        $this->seedSession($started, '2026-12-03', '2026-12-03 09:05:00', '2026-12-03 12:00:00');
        $this->seedSession($open, '2026-12-02', '2026-12-02 22:00:00', null);
        $this->seedSession($carried, '2026-12-02', '2026-12-02 22:00:00', '2026-12-03 00:10:00');
        $this->seedSession($historical, '2026-12-01', '2026-12-01 10:00:00', '2026-12-02 18:00:00');
        $this->seedSession($nonAttributable, '2026-12-03', '2026-12-03 09:00:00', '2026-12-03 12:00:00', false);

        $message = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', true)['messages'][0];

        $this->assertStringContainsString('• Historical', $message);
        $this->assertStringContainsString('• Ignored', $message);
        $this->assertStringNotContainsString('• Started', $message);
        $this->assertStringNotContainsString('• Open', $message);
        $this->assertStringNotContainsString('• Carried', $message);
    }

    public function test_midnight_boundary_uses_asia_kolkata(): void
    {
        $before = $this->agent('Before Midnight', '09:00:00');
        $onDate = $this->agent('On Date', '09:00:00');
        $this->seedSession($before, '2026-12-02', '2026-12-02 18:00:00', '2026-12-02 23:59:00');
        $this->seedSession($onDate, '2026-12-02', '2026-12-02 18:00:00', '2026-12-03 00:00:00');

        $message = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', true)['messages'][0];

        $this->assertStringContainsString('• Before', $message);
        $this->assertStringNotContainsString('• On', $message);
    }

    public function test_pre_send_recheck_drops_a_session_started_after_the_first_read(): void
    {
        $agent = $this->agent('Late Start', '09:00:00');
        $reads = 0;
        DB::listen(function ($query) use (&$reads, $agent): void {
            if (! str_contains($query->sql, 'work_sessions')) {
                return;
            }

            $reads++;

            if ($reads === 1) {
                $this->seedSession($agent, '2026-12-03', '2026-12-03 10:05:00', null);
            }
        });

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 10:30:00', false);

        $this->assertSame('skipped', $result['status']);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_leave_approved_after_the_due_time_is_excluded_before_send(): void
    {
        $agent = $this->agent('Newly Approved', '09:00:00');
        $leave = $this->leave($agent, LeaveRequestStatus::Pending, LeaveDuration::FullDay);
        $reads = 0;
        DB::listen(function ($query) use (&$reads, $leave): void {
            if (! str_contains($query->sql, 'leave_requests')) {
                return;
            }

            $reads++;

            if ($reads === 1) {
                $leave->forceFill(['status' => LeaveRequestStatus::Approved])->save();
            }
        });

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 10:30:00', false);

        $this->assertSame('skipped', $result['status']);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_missing_group_destination_and_disabled_flag_fail_closed(): void
    {
        $this->agent('Kanchan', '09:00:00');
        config(['team_telegram_broadcasts.no_login_enabled' => false]);

        $disabled = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);

        $this->assertSame('disabled', $disabled['status']);
        Http::assertNothingSent();

        config([
            'team_telegram_broadcasts.no_login_enabled' => true,
            'team_telegram_broadcasts.no_login_group_enabled' => true,
            'agent_performance_telegram.group_chat_id' => ' ',
        ]);
        $missing = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);

        $this->assertSame('failed', $missing['status']);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_excluded_emails_are_trimmed_case_insensitive_and_do_not_suppress_others(): void
    {
        $this->agent('Jyotsana', '09:00:00', '18:00:00', [0], 'jyotsana@example.com');
        $this->agent('Shipra', '09:00:00', '18:00:00', [0], 'shipra@example.com');
        $kept = $this->agent('Kanchan', '09:00:00');
        config([
            'team_telegram_broadcasts.no_login_excluded_emails' => '  JYOTSANA@example.com, , shipra@example.com ',
        ]);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', true);

        $this->assertStringContainsString('• Kanchan', $result['messages'][0]);
        $this->assertStringNotContainsString('Jyotsana', $result['messages'][0]);
        $this->assertStringNotContainsString('Shipra', $result['messages'][0]);
        $this->assertNotSame('', $kept->email);
    }

    public function test_empty_exclusion_list_excludes_nobody(): void
    {
        $this->agent('Kanchan', '09:00:00', '18:00:00', [0], 'kanchan@example.com');
        config(['team_telegram_broadcasts.no_login_excluded_emails' => '']);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', true);

        $this->assertStringContainsString('• Kanchan', $result['messages'][0]);
    }

    public function test_receipts_are_per_staff_and_shift_and_a_second_poll_does_not_resend(): void
    {
        $first = $this->agent('Kanchan', '09:00:00');
        $second = $this->agent('Avinash', '10:00:00');

        $sent = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);
        $again = $this->alerts()->run('2026-12-03', '2026-12-03 11:05:00', false);

        $this->assertSame('sent', $sent['status']);
        $this->assertSame('skipped', $again['status']);
        Http::assertSentCount(1);
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()->where('audience', 'staff:'.$first->id)->where('window_key', '2026-12-03|09:00')->exists());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()->where('audience', 'staff:'.$second->id)->where('window_key', '2026-12-03|10:00')->exists());
        Http::assertSent(fn ($request): bool => ! array_key_exists('parse_mode', $request->data()));
    }

    public function test_a_later_shift_for_the_same_employee_is_not_suppressed(): void
    {
        $agent = $this->agent('Kanchan', '09:00:00');
        $this->alerts()->run('2026-12-03', '2026-12-03 10:00:00', false);
        TeamMemberWorkSchedule::query()->where('user_id', $agent->id)->update([
            'effective_to' => '2026-12-02',
        ]);
        $this->schedule($agent, '14:00:00', '22:00:00', [0], '2026-12-03', null);

        $later = $this->alerts()->run('2026-12-03', '2026-12-03 15:00:00', false);

        $this->assertSame('sent', $later['status']);
        Http::assertSentCount(2);
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->where('audience', 'staff:'.$agent->id)->count());
        $this->assertTrue(AgentPerformanceTelegramReceipt::query()->where('window_key', '2026-12-03|14:00')->exists());
    }

    public function test_failed_http_delivery_writes_no_success_receipt(): void
    {
        $this->agent('Kanchan', '09:00:00');
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'rejected'], 500),
        ]);

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);

        $this->assertSame('failed', $result['status']);
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_concurrent_run_does_not_send_while_the_lock_is_held(): void
    {
        $this->agent('Kanchan', '09:00:00');
        $lock = Cache::lock('operations:team-broadcast:shift-no-login:2026-12-03', 120);
        $this->assertTrue($lock->get());

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);

        $this->assertSame('failed', $result['status']);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
        $lock->release();
    }

    public function test_group_toggle_off_skips_the_team_post_while_approved_leave_still_sends(): void
    {
        config(['team_telegram_broadcasts.no_login_group_enabled' => false]);
        $agent = $this->agent('Kanchan', '09:00:00');
        Http::fake();

        $result = $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('Shift no-login group Telegram is disabled.', $result['reason']);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertSame(1, DB::table('workforce_auto_leave_incidents')->where('user_id', $agent->id)->count());

        $this->leave($agent, LeaveRequestStatus::Approved, LeaveDuration::FullDay);
        config(['team_telegram_broadcasts.leave_enabled' => true]);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]], 200),
        ]);

        $exit = Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-03']);

        $this->assertSame(0, $exit);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'Kanchan')
            && str_contains((string) ($request->data()['text'] ?? ''), 'On Leave'));
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()
            ->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_TEAM_DAILY_LEAVE)
            ->count());
    }

    public function test_dry_run_has_zero_http_receipts_and_dispatches(): void
    {
        $this->agent('Kanchan', '09:00:00');
        Queue::fake();
        Bus::fake();

        $exit = Artisan::call('operations:send-shift-no-login-telegram', [
            '--date' => '2026-12-03',
            '--now' => '2026-12-03 10:00:00',
            '--dry-run' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Auto Leave · 3 Dec 2026', $output);
        $this->assertStringContainsString('• Kanchan — Marked Auto Leave due to non-login', $output);
        $this->assertStringNotContainsString('1h+ past shift start', $output);
        $this->assertStringContainsString('Dry-run only. No Telegram messages were sent and no receipts were written.', $output);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertSame(0, DB::table('workforce_auto_leave_incidents')->count());
        $this->assertSame(0, DB::table('workforce_attendance_days')->count());
    }

    public function test_real_send_marks_auto_leave_without_the_attendance_calculator_or_payroll(): void
    {
        $this->app->bind(AttendanceDayCalculator::class, function (): never {
            throw new RuntimeException('AttendanceDayCalculator was invoked.');
        });
        $this->agent('Kanchan', '09:00:00');
        $before = $this->protectedCounts();

        $this->alerts()->run('2026-12-03', '2026-12-03 11:00:00', false);

        $after = $this->protectedCounts();
        $this->assertSame($before['leave'], $after['leave']);
        $this->assertSame($before['payroll'], $after['payroll']);
        $this->assertSame($before['sessions'], $after['sessions']);
        $this->assertSame($before['attendance'] + 1, $after['attendance']);
        $this->assertSame(1, DB::table('workforce_auto_leave_incidents')->count());
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());
    }

    private function alerts(): ShiftNoLoginTelegramService
    {
        return app(ShiftNoLoginTelegramService::class);
    }

    /**
     * @param  list<int>  $weeklyOff
     */
    private function agent(
        string $name,
        string $start,
        string $end = '18:00:00',
        array $weeklyOff = [0],
        ?string $email = null,
    ): User {
        $user = $this->staff(RolePermissionSeeder::ROLE_AGENT, $name);

        if ($email !== null) {
            $user->forceFill(['email' => $email])->save();
        }

        $this->schedule($user, $start, $end, $weeklyOff);

        return $user;
    }

    /**
     * @param  list<int>  $weeklyOff
     */
    private function schedule(
        User $user,
        string $start,
        string $end,
        array $weeklyOff,
        string $from = '2000-01-01',
        ?string $to = null,
    ): void {
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'effective_from' => $from,
            'effective_to' => $to,
            'work_start_time' => $start,
            'work_end_time' => $end,
            'weekly_off_days' => $weeklyOff,
        ]);
    }

    private function leave(User $user, LeaveRequestStatus $status, LeaveDuration $duration): LeaveRequest
    {
        return LeaveRequest::query()->create([
            'user_id' => $user->id,
            'start_date' => '2026-12-03',
            'end_date' => '2026-12-03',
            'reason' => 'Leave',
            'duration' => $duration,
            'status' => $status,
        ]);
    }

    private function seedSession(User $user, string $workDate, string $loginAt, ?string $logoutAt, bool $attributable = true): void
    {
        WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'login_at' => Carbon::parse($loginAt, 'Asia/Kolkata'),
            'logout_at' => $logoutAt === null ? null : Carbon::parse($logoutAt, 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => $attributable,
            'active_duration_seconds' => 60,
            'idle_duration_seconds' => 0,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function protectedCounts(): array
    {
        return [
            'leave' => LeaveRequest::query()->count(),
            'attendance' => DB::table('workforce_attendance_days')->count(),
            'payroll' => DB::table('workforce_payroll_month_runs')->count(),
            'sessions' => WorkSession::query()->count(),
        ];
    }
}
