<?php

namespace Tests\Feature\Operations;

use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkSessionOrigin;
use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\BonvoiceCallEvent;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Dashboard\TeamActivityCallMetricsService;
use App\Services\Operations\AgentPerformance\AgentPerformanceAggregator;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceSuperAdminFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceTelegramService;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Feature\Cases\CreatesOpenServiceCase;
use Tests\TestCase;

class TeamTelegramBroadcastTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    private const CHAT = '-1001736729458';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedDeskRoles();
        config([
            'agent_performance_telegram.enabled' => true,
            'agent_performance_telegram.superadmin_enabled' => false,
            'agent_performance_telegram.group_enabled' => true,
            'agent_performance_telegram.group_daily_enabled' => true,
            'agent_performance_telegram.group_chat_id' => self::CHAT,
            'team_telegram_broadcasts.leave_enabled' => false,
            'team_telegram_broadcasts.birthday_enabled' => false,
            'services.telegram.bot_token' => 'test-bot-token',
        ]);
        $this->enableTelegramNotifications();
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_daily_leaderboard_applies_leave_rules_and_keeps_the_detailed_report(): void
    {
        $working = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Working');
        $away = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Away');
        $half = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Half');
        $pending = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Pending');
        $this->seedWorkSession($working, 7200);
        $this->seedWorkSession($half, 1800);
        $this->seedWorkSession($pending, 600);
        $this->leave($away, LeaveRequestStatus::Approved, LeaveDuration::FullDay, '2026-12-01', '2026-12-05');
        $this->leave($half, LeaveRequestStatus::Approved, LeaveDuration::HalfDay, '2026-12-03', '2026-12-03');
        $this->leave($pending, LeaveRequestStatus::Pending, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        $this->leave($working, LeaveRequestStatus::Rejected, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        $this->leave($working, LeaveRequestStatus::Cancelled, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        $narrow = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Narrow');
        $this->seedWorkSession($narrow, 9000);
        LeaveRequest::query()->create([
            'user_id' => $narrow->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-05',
            'policy_effective_start_date' => '2026-12-01',
            'policy_effective_end_date' => '2026-12-02',
            'reason' => 'Policy window',
            'duration' => LeaveDuration::FullDay,
            'status' => LeaveRequestStatus::Approved,
        ]);

        Http::fake();
        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
            '--dry-run' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1  Narrow       2:00     0', $output);
        $this->assertStringContainsString('2  Working      2:00     0', $output);
        $this->assertStringContainsString('3  Half         0:30     0', $output);
        $this->assertStringContainsString('4  Pending      0:10     0', $output);
        $this->assertStringContainsString('L Logouts', $output);
        $this->assertStringContainsString('Leave: Away', $output);
        $this->assertStringContainsString('Not logged in: —', $output);
        $this->assertStringNotContainsString('Away —', $output);
        $this->assertStringNotContainsString('Narrow is on leave', $output);
        $this->assertStringNotContainsString('Sunday Duty', $output);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());

        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('daily'),
        );
        config(['agent_performance_telegram.owner_compact_mode' => true]);
        $detail = app(AgentPerformanceSuperAdminFormatter::class)->render($report);
        $this->assertStringContainsString('Daily ·', $detail);
        $this->assertStringContainsString('<pre>', $detail);
        $this->assertStringContainsString('System:', $detail);
        $this->assertStringContainsString('L Logouts · C Manual closed · M Agent-miss', $detail);
        $this->assertStringNotContainsString('Auto-logouts (15m):', $detail);
    }

    public function test_call_champion_reuses_team_activity_metrics_inside_the_daily_window(): void
    {
        $leader = $this->extensionStaff('Leader', '08448423017');
        $talker = $this->extensionStaff('Talker', '08448423018');
        $quiet = $this->extensionStaff('Quiet', '08448423019');
        $this->seedWorkSession($leader, 100);
        $this->seedWorkSession($talker, 100);
        $this->seedWorkSession($quiet, 100);
        $this->seedCall('leader-a', '08448423017', '11:00:00', 30, 'agent');
        $this->seedCall('leader-b', '08448423017', '12:00:00', 30, 'customer');
        $this->seedCall('talker-a', '08448423018', '11:30:00', 400, 'customer');
        $this->seedCall('talker-b', '08448423018', '12:30:00', 400, 'customer');
        $this->seedCall('late', '08448423019', '19:00:00', 900, 'agent');

        $windowEnd = Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata');
        $between = app(TeamActivityCallMetricsService::class)->forUsersBetween(
            [$leader->id, $talker->id, $quiet->id],
            $windowEnd->copy()->startOfDay(),
            $windowEnd,
        );
        $today = app(TeamActivityCallMetricsService::class)->forUsers(
            [$quiet->id],
            Carbon::parse('2026-12-03 20:00:00', 'Asia/Kolkata'),
        );

        $this->assertSame(2, $between[$leader->id]->totalCount);
        $this->assertSame(1, $between[$leader->id]->agentDisconnectedCount);
        $this->assertSame(800, $between[$talker->id]->talkDurationSeconds);
        $this->assertArrayNotHasKey($quiet->id, $between);
        $this->assertSame(1, $today[$quiet->id]->totalCount);

        Http::fake();
        Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--date' => '2026-12-03',
            '--audience' => 'group',
            '--dry-run' => true,
        ]);
        $output = Artisan::output();

        $this->assertStringContainsString('★ Calls: Talker (2), Leader (2)', $output);
        $this->assertStringNotContainsString('Quiet (', $output);
        Http::assertNothingSent();
    }

    public function test_missing_call_metrics_do_not_break_the_leaderboard(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Still Here');
        $this->seedWorkSession($agent, 120);
        $this->mock(TeamActivityCallMetricsService::class, function ($mock): void {
            $mock->shouldReceive('forUsersBetween')->once()->andThrow(new RuntimeException('call store unavailable'));
        });

        Http::fake();
        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
            '--dry-run' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1  Still        0:02     0', Artisan::output());
        $this->assertStringNotContainsString('Call Champion', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_leave_broadcast_lists_approved_leave_and_stays_silent_without_it(): void
    {
        config(['team_telegram_broadcasts.leave_enabled' => true]);
        $full = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Full');
        $half = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Half');
        $waiting = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Waiting');
        $this->leave($full, LeaveRequestStatus::Approved, LeaveDuration::FullDay, '2026-12-02', '2026-12-04');
        $this->leave($half, LeaveRequestStatus::Approved, LeaveDuration::HalfDay, '2026-12-03', '2026-12-03');
        $this->leave($waiting, LeaveRequestStatus::Pending, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        $this->leave($waiting, LeaveRequestStatus::Rejected, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        $this->leave($waiting, LeaveRequestStatus::Cancelled, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]], 200),
        ]);
        $preview = Artisan::call('operations:send-daily-leave-telegram', [
            '--date' => '2026-12-03',
            '--dry-run' => true,
        ]);

        $previewOutput = Artisan::output();
        $this->assertSame(0, $preview);
        $this->assertStringContainsString("🌴 On Leave Today · 3 Dec 2026\n\nFull — Full Day\nHalf — Half Day", $previewOutput);
        $this->assertStringNotContainsString('Waiting', $previewOutput);
        $this->assertStringContainsString('Dry-run only.', $previewOutput);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());

        $this->assertSame(0, Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-03']));
        $this->assertSame(0, Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-03']));
        Http::assertSentCount(1);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_TEAM_DAILY_LEAVE)->count());

        $this->assertSame(0, Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-06']));
        Http::assertSentCount(1);
        $this->assertStringContainsString('No approved leave', Artisan::output());
    }

    public function test_leave_broadcast_fails_closed_when_disabled_or_the_group_is_missing(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Full');
        $this->leave($agent, LeaveRequestStatus::Approved, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        Http::fake();

        $this->assertSame(0, Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-03']));
        Http::assertNothingSent();

        config([
            'team_telegram_broadcasts.leave_enabled' => true,
            'agent_performance_telegram.group_chat_id' => null,
        ]);
        $this->assertSame(1, Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-03']));
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_birthday_broadcast_matches_active_staff_and_is_idempotent_per_person(): void
    {
        config(['team_telegram_broadcasts.birthday_enabled' => true]);
        $ada = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ada');
        $bea = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Bea');
        $inactive = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Old');
        $leap = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Leap');
        $ada->forceFill(['date_of_birth' => '1991-12-03'])->save();
        $bea->forceFill(['date_of_birth' => '1992-12-03'])->save();
        $inactive->forceFill(['date_of_birth' => '1993-12-03', 'is_active' => false])->save();
        $leap->forceFill(['date_of_birth' => '2000-02-29'])->save();
        $this->staff(RolePermissionSeeder::ROLE_AGENT, 'No Date');

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 11]], 200),
        ]);
        $preview = Artisan::call('operations:send-birthday-telegram', [
            '--date' => '2026-12-03',
            '--dry-run' => true,
        ]);
        $previewOutput = Artisan::output();
        $this->assertSame(0, $preview);
        $this->assertStringContainsString('🎂🎉 Happy Birthday, Ada! 🎉🎂', $previewOutput);
        $this->assertStringContainsString('🎂🎉 Happy Birthday, Bea! 🎉🎂', $previewOutput);
        $this->assertStringNotContainsString('Old', $previewOutput);
        $this->assertStringNotContainsString('Leap', $previewOutput);
        $this->assertStringNotContainsString('No Date', $previewOutput);
        Http::assertNothingSent();

        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', ['--date' => '2026-12-03']));
        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', ['--date' => '2026-12-03']));
        Http::assertSentCount(2);
        $receipts = AgentPerformanceTelegramReceipt::query()
            ->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_TEAM_BIRTHDAY)
            ->get();
        $this->assertCount(2, $receipts);
        $this->assertEqualsCanonicalizing(
            ['staff:'.$ada->id, 'staff:'.$bea->id],
            $receipts->pluck('audience')->all(),
        );
        $this->assertSame([self::CHAT, self::CHAT], $receipts->pluck('target_id')->all());

        AgentPerformanceTelegramReceipt::query()->where('audience', 'staff:'.$bea->id)->delete();
        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', ['--date' => '2026-12-03']));
        Http::assertSentCount(3);
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_TEAM_BIRTHDAY)->count());

        Http::fake();
        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', [
            '--date' => '2026-02-28',
            '--dry-run' => true,
        ]));
        $this->assertStringContainsString('Happy Birthday, Leap!', Artisan::output());
        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', [
            '--date' => '2024-02-29',
            '--dry-run' => true,
        ]));
        $this->assertStringContainsString('Happy Birthday, Leap!', Artisan::output());
        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', [
            '--date' => '2024-02-28',
            '--dry-run' => true,
        ]));
        $this->assertStringNotContainsString('Leap', Artisan::output());
        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', [
            '--date' => '2026-12-04',
            '--dry-run' => true,
        ]));
        $this->assertStringContainsString('No birthdays', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_birthday_broadcast_fails_closed_when_disabled_or_the_group_is_missing(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Ada');
        $agent->forceFill(['date_of_birth' => '1991-12-03'])->save();
        Http::fake();

        $this->assertSame(0, Artisan::call('operations:send-birthday-telegram', ['--date' => '2026-12-03']));
        Http::assertNothingSent();

        config([
            'team_telegram_broadcasts.birthday_enabled' => true,
            'agent_performance_telegram.group_chat_id' => ' ',
        ]);
        $this->assertSame(1, Artisan::call('operations:send-birthday-telegram', ['--date' => '2026-12-03']));
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_monday_0930_collision_uses_independent_guards_and_receipts(): void
    {
        $events = collect(app(Schedule::class)->events());
        $leave = $this->event($events, 'operations:send-daily-leave-telegram');
        $birthday = $this->event($events, 'operations:send-birthday-telegram');
        $weekly = $this->event($events, 'operations:send-agent-performance-telegram --period=weekly');

        $this->assertSame('50 9 * * 1-6', $leave->getExpression());
        $this->assertSame('0 0 * * *', $birthday->getExpression());
        $this->assertSame('30 9 * * 1', $weekly->getExpression());
        $this->assertSame('Asia/Kolkata', $leave->timezone);
        $this->assertSame('Asia/Kolkata', $birthday->timezone);
        $this->assertTrue($leave->withoutOverlapping);
        $this->assertTrue($birthday->withoutOverlapping);
        $noLogin = $this->event($events, 'operations:send-shift-no-login-telegram');
        $autoClose = $this->event($events, 'cases:auto-close-agent-miss');

        $this->assertSame('*/5 * * * *', $noLogin->getExpression());
        $this->assertSame('Asia/Kolkata', $noLogin->timezone);
        $this->assertTrue($noLogin->withoutOverlapping);
        $this->assertSame('0 * * * *', $autoClose->getExpression());
        $this->assertNotSame($leave->mutexName(), $weekly->mutexName());
        $this->assertNotSame($leave->mutexName(), $birthday->mutexName());
        $this->assertNotSame($noLogin->mutexName(), $leave->mutexName());
        $this->assertNotSame($noLogin->mutexName(), $birthday->mutexName());
        $this->assertNotSame($noLogin->mutexName(), $weekly->mutexName());
        $this->assertNotSame($noLogin->mutexName(), $autoClose->mutexName());

        Carbon::setTestNow(Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));
        config([
            'team_telegram_broadcasts.leave_enabled' => true,
            'agent_performance_telegram.enabled' => true,
        ]);
        $this->assertFalse($leave->isDue(app()));
        $this->assertTrue($leave->filtersPass(app()));
        $this->assertTrue($weekly->isDue(app()));
        $this->assertTrue($weekly->filtersPass(app()));
        $this->assertNotSame($leave->mutexName(), $weekly->mutexName());

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata'));
        $this->assertFalse($weekly->isDue(app()));
        $this->assertTrue($weekly->filtersPass(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-05 09:50:00', 'Asia/Kolkata'));
        $this->assertTrue($leave->isDue(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:50:00', 'Asia/Kolkata'));
        $this->assertFalse($leave->isDue(app()));
        Carbon::setTestNow(Carbon::parse('2026-12-07 09:50:00', 'Asia/Kolkata'));
        $this->assertTrue($leave->isDue(app()));
        $this->assertTrue($leave->filtersPass(app()));
        $this->assertFalse($weekly->isDue(app()));

        config(['team_telegram_broadcasts.leave_enabled' => false]);
        $this->assertFalse($leave->filtersPass(app()));
        $this->assertTrue($weekly->filtersPass(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-07 00:00:00', 'Asia/Kolkata'));
        config(['team_telegram_broadcasts.birthday_enabled' => true]);
        $this->assertTrue($birthday->isDue(app()));
        $this->assertTrue($birthday->filtersPass(app()));
        config(['team_telegram_broadcasts.birthday_enabled' => false]);
        $this->assertFalse($birthday->filtersPass(app()));

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Kolkata'));
        $this->assertTrue($noLogin->isDue(app()));
        $this->assertFalse($noLogin->filtersPass(app()));
        config(['team_telegram_broadcasts.no_login_enabled' => true]);
        $this->assertTrue($noLogin->filtersPass(app()));
        $this->assertTrue($weekly->filtersPass(app()));
        config(['team_telegram_broadcasts.no_login_enabled' => false]);
        $this->assertFalse($noLogin->filtersPass(app()));

        $this->assertFalse((bool) config('team_telegram_broadcasts.leave_enabled'));
        $this->assertFalse((bool) config('team_telegram_broadcasts.birthday_enabled'));
        $this->assertTrue((bool) config('agent_performance_telegram.enabled'));
    }

    public function test_new_receipts_do_not_reuse_the_agent_performance_kind(): void
    {
        AgentPerformanceTelegramReceipt::query()->create([
            'delivery_kind' => AgentPerformanceTelegramReceipt::KIND_AGENT_PERFORMANCE,
            'period' => 'daily',
            'window_key' => '2026-12-03',
            'audience' => 'group',
            'target_id' => self::CHAT,
            'delivered_at' => now(),
        ]);
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Full');
        $this->leave($agent, LeaveRequestStatus::Approved, LeaveDuration::FullDay, '2026-12-03', '2026-12-03');
        config(['team_telegram_broadcasts.leave_enabled' => true]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 4]], 200)]);

        $this->assertSame(0, Artisan::call('operations:send-daily-leave-telegram', ['--date' => '2026-12-03']));

        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_AGENT_PERFORMANCE)->count());
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_TEAM_DAILY_LEAVE)->count());
    }

    public function test_weekly_group_report_does_not_add_daily_leave_or_calls(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Weekly');
        $this->seedWorkSession($agent, 3600);
        $this->leave($agent, LeaveRequestStatus::Approved, LeaveDuration::FullDay, '2026-11-30', '2026-11-30');

        Http::fake();
        Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'weekly',
            '--date' => '2026-12-07',
            '--audience' => 'group',
            '--dry-run' => true,
        ]);
        $output = Artisan::output();

        $this->assertStringContainsString('Weekly', $output);
        $this->assertStringNotContainsString('Sunday Duty', $output);
        $this->assertStringNotContainsString('Leave:', $output);
        $this->assertStringNotContainsString('Not logged in:', $output);
        $this->assertStringNotContainsString('★ Calls:', $output);
        $this->assertInstanceOf(AgentPerformanceGroupFormatter::class, app(AgentPerformanceGroupFormatter::class));
        $this->assertInstanceOf(AgentPerformanceTelegramService::class, app(AgentPerformanceTelegramService::class));
    }

    public function test_monday_group_broadcast_previews_sunday_duty_then_the_daily_board(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        $sentry = $this->staff(RolePermissionSeeder::ROLE_ADMIN, 'Sentry');
        $off = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'OffDuty');
        $boundary = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Boundary');
        $weekday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Weekday');
        $this->sessionBetween($sentry, '2026-12-06 10:00:00', '2026-12-06 12:00:00', 7200);
        $this->sessionBetween($boundary, '2026-12-06 18:30:00', '2026-12-06 20:30:00', 7200);
        $this->sessionBetween($weekday, '2026-12-07 10:00:00', '2026-12-07 11:00:00', 3600);
        $this->leave($off, LeaveRequestStatus::Approved, LeaveDuration::FullDay, '2026-12-06', '2026-12-06');

        $monday = app(AgentPerformanceWindowResolver::class)->resolve('daily', null, now());
        $sunday = app(AgentPerformanceWindowResolver::class)->sundayDutyWindow($monday);
        $this->assertNotNull($sunday);
        $this->assertTrue($sunday->endsAt->equalTo($monday->startsAt));

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 19]], 200),
        ]);
        $exit = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
            '--dry-run' => true,
        ]);
        $output = Artisan::output();
        $sundayAt = strpos($output, 'Sunday Duty · 6 Dec 2026');
        $mondayAt = strpos($output, 'Daily · 7 Dec · 18:30 IST');
        $sundayText = substr($output, (int) $sundayAt, (int) $mondayAt - (int) $sundayAt);

        $this->assertSame(0, $exit);
        $this->assertNotFalse($sundayAt);
        $this->assertNotFalse($mondayAt);
        $this->assertLessThan($mondayAt, $sundayAt);
        $this->assertStringContainsString('Sentry', $sundayText);
        $this->assertStringNotContainsString('OffDuty', $sundayText);
        $this->assertStringNotContainsString('Leave:', $sundayText);
        $this->assertStringNotContainsString('Not logged in:', $sundayText);
        $this->assertStringContainsString('Boundary', $output);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());

        $live = Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
        ]);
        $this->assertSame(0, $live, Artisan::output());
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());

        Http::fake();
        $this->assertSame(0, Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
        ]));
        Http::assertNothingSent();
        $this->assertSame(2, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_monday_with_no_sunday_work_and_weekday_runs_skip_sunday_duty(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'));
        $weekday = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Weekday');
        $this->staff(RolePermissionSeeder::ROLE_AGENT, 'OffDuty');
        $this->sessionBetween($weekday, '2026-12-07 10:00:00', '2026-12-07 11:00:00', 3600);
        Http::fake();

        $this->assertSame(0, Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
            '--dry-run' => true,
        ]));
        $mondayOutput = Artisan::output();
        $this->assertStringNotContainsString('Sunday Duty', $mondayOutput);
        $this->assertStringContainsString('Daily · 7 Dec · 18:30 IST', $mondayOutput);

        Carbon::setTestNow(Carbon::parse('2026-12-08 18:30:00', 'Asia/Kolkata'));
        $this->sessionBetween($weekday, '2026-12-08 10:00:00', '2026-12-08 11:00:00', 3600);
        $this->assertSame(0, Artisan::call('operations:send-agent-performance-telegram', [
            '--period' => 'daily',
            '--audience' => 'group',
            '--dry-run' => true,
        ]));
        $tuesdayOutput = Artisan::output();
        $this->assertStringNotContainsString('Sunday Duty', $tuesdayOutput);
        $this->assertStringContainsString('Daily · 8 Dec · 18:30 IST', $tuesdayOutput);

        $events = collect(app(Schedule::class)->events());
        $this->assertSame('30 18 * * 1-6', $this->event($events, 'operations:send-agent-performance-telegram --period=daily')->getExpression());
        $this->assertSame('50 9 * * 1-6', $this->event($events, 'operations:send-daily-leave-telegram')->getExpression());
        $this->assertSame('*/5 * * * *', $this->event($events, 'operations:send-shift-no-login-telegram')->getExpression());
        $this->assertSame('Asia/Kolkata', $this->event($events, 'operations:send-daily-leave-telegram')->timezone);
        Http::assertNothingSent();
    }

    private function sessionBetween(User $user, string $login, string $logout, int $activeSeconds): void
    {
        $loginAt = Carbon::parse($login, 'Asia/Kolkata');

        WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => $loginAt->toDateString(),
            'login_at' => $loginAt,
            'logout_at' => Carbon::parse($logout, 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => $activeSeconds,
            'idle_duration_seconds' => 0,
        ]);
    }

    private function seedWorkSession(User $user, int $activeSeconds): void
    {
        WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => '2026-12-03',
            'login_at' => Carbon::parse('2026-12-03 10:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => $activeSeconds,
            'idle_duration_seconds' => 0,
        ]);
    }

    private function leave(
        User $user,
        LeaveRequestStatus $status,
        LeaveDuration $duration,
        string $start,
        string $end,
    ): void {
        LeaveRequest::query()->create([
            'user_id' => $user->id,
            'start_date' => $start,
            'end_date' => $end,
            'reason' => 'Leave',
            'duration' => $duration,
            'status' => $status,
        ]);
    }

    private function extensionStaff(string $name, string $extension): User
    {
        $user = $this->staff(RolePermissionSeeder::ROLE_AGENT, $name);
        $user->forceFill(['bonvoice_extension' => $extension])->save();

        return $user;
    }

    private function seedCall(string $id, string $extension, string $time, int $duration, string $hangupBy): void
    {
        BonvoiceCallEvent::query()->create([
            'call_id' => $id,
            'leg' => 'A',
            'customer_phone' => '9876500001',
            'destination_number' => $extension,
            'direction' => 'Inbound',
            'status' => 'ANSWERED',
            'call_type' => '2',
            'started_at' => Carbon::parse('2026-12-03 '.$time, 'Asia/Kolkata'),
            'payload' => [
                'callType' => '2',
                'HangupBy' => $hangupBy,
                'CallDuration' => (string) $duration,
            ],
        ]);
    }

    /**
     * @param  Collection<int, Event>  $events
     */
    private function event($events, string $needle): Event
    {
        $event = $events->first(
            fn (Event $event): bool => str_contains((string) $event->command, $needle),
        );
        $this->assertInstanceOf(Event::class, $event);

        return $event;
    }
}
