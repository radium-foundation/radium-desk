<?php

namespace Tests\Feature\Operations;

use App\Enums\AttendanceDayStatus;
use App\Enums\TeamAvailabilityStatus;
use App\Enums\WorkSessionOrigin;
use App\Models\StaffMobileUsageDay;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\AgentPerformance\AgentPerformanceAggregator;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupContext;
use App\Services\Operations\AgentPerformance\AgentPerformanceGroupFormatter;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use App\Services\Operations\AttendanceRegisterService;
use App\Services\Operations\TeamBroadcast\QualifyingWorkSessionQuery;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginTelegramService;
use App\Services\Operations\WorkforceAuthorityService;
use App\Support\Device\DeviceClassResolver;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MobileDeskUsageExclusionTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const DESKTOP_SITE_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();

        config([
            'presence.active_threshold_minutes' => 5,
            'presence.away_timeout_minutes' => 15,
            'team_telegram_broadcasts.no_login_enabled' => true,
            'team_telegram_broadcasts.no_login_excluded_emails' => '',
            'agent_performance_telegram.group_chat_id' => '-1001234567890',
        ]);
    }

    public function test_mobile_user_agent_is_excluded_from_shift_presence_attendance_and_leaderboard(): void
    {
        $login = $this->get(route('login'));
        $login->assertOk();
        $login->assertSee('name="desk_device_hint"', false);
        $login->assertSee("matchMedia('(pointer: coarse)')", false);
        $login->assertDontSee('mobile device', false);
        $login->assertDontSee('alert-warning', false);

        $meera = $this->agent('Meera Mobile', 'meera-mobile@radiumbox.com');
        $dev = $this->agent('Dev Desktop', 'dev-desktop@radiumbox.com');
        $this->seedDesktopWork($dev);

        $this->exerciseMobile($meera, self::MOBILE_UA);
        $this->assertMobileExcluded($meera, $dev);
    }

    public function test_request_desktop_site_hint_is_still_mobile_and_records_separate_usage(): void
    {
        $meera = $this->agent('Meera Mobile', 'meera-spoof@radiumbox.com');
        $dev = $this->agent('Dev Desktop', 'dev-spoof@radiumbox.com');
        $this->seedDesktopWork($dev);

        $this->exerciseMobile($meera, self::DESKTOP_SITE_UA, [
            DeviceClassResolver::FIELD => 'mobile',
        ]);

        $this->assertSame('mobile', session(DeviceClassResolver::SESSION_KEY));
        $this->assertTrue(app(HumanInactivityService::class)->hasFreshHumanInteraction(request()));
        $this->assertFalse(app(WorkforceAuthorityService::class)->isPresent($meera->fresh()));

        $usage = StaffMobileUsageDay::query()->where('user_id', $meera->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(1, $usage->login_count);
        $this->assertSame(1, $usage->action_count);
        $this->assertSame(240, $usage->active_seconds);

        $this->assertMobileExcluded($meera, $dev);
    }

    public function test_desktop_user_agent_keeps_shift_presence_attendance_and_leaderboard(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'Asia/Kolkata'));
        $dev = $this->agent('Dev Desktop', 'dev-real@radiumbox.com');

        $this->withHeaders(['User-Agent' => self::DESKTOP_SITE_UA])
            ->post(route('login'), [
                'email' => $dev->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasNoErrors();

        $this->assertNotSame('mobile', session(DeviceClassResolver::SESSION_KEY));

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:02:00', 'Asia/Kolkata'));
        $this->postJson(route('session.human-activity'), ['source' => 'pointer'])->assertOk();

        $session = WorkSession::query()->where('user_id', $dev->id)->whereNull('logout_at')->first();
        $this->assertNotNull($session);
        $this->assertTrue($session->is_attributable);
        $this->assertGreaterThanOrEqual(60, (int) $session->active_duration_seconds);
        $this->assertSame(0, StaffMobileUsageDay::query()->where('user_id', $dev->id)->count());
        $this->assertTrue(app(WorkforceAuthorityService::class)->isPresent($dev->fresh()));
        $this->assertSame(TeamAvailabilityStatus::Available, $dev->fresh()->availability_status);

        $day = app(AttendanceRegisterService::class)->refreshDay(
            $dev->fresh(),
            Carbon::parse('2026-12-03', 'Asia/Kolkata'),
        );
        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::Active, $day->status);
        $this->assertNotNull($day->first_login_at);

        $shift = app(ShiftNoLoginTelegramService::class)->run('2026-12-03', '2026-12-03 10:30:00', true);
        $this->assertSame([], $shift['messages']);

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $message = $this->leaderboard();
        $ranking = strstr($message, 'Not logged in:', true);

        $this->assertIsString($ranking);
        $this->assertStringContainsString('Dev', $ranking);
        $this->assertStringNotContainsString('Not logged in: Dev', $message);
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function exerciseMobile(User $user, string $userAgent, array $extra = []): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'Asia/Kolkata'));

        $this->withHeaders(['User-Agent' => $userAgent])
            ->post(route('login'), array_merge([
                'email' => $user->email,
                'password' => 'password',
            ], $extra))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasNoErrors();

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:03:00', 'Asia/Kolkata'));
        $this->postJson(route('presence.heartbeat'), ['source' => 'heartbeat'])->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:04:00', 'Asia/Kolkata'));
        $this->postJson(route('session.human-activity'), ['source' => 'pointer'])->assertOk();
    }

    private function assertMobileExcluded(User $mobile, User $desktop): void
    {
        $this->assertSame(0, WorkSession::query()->where('user_id', $mobile->id)->count());
        $this->assertFalse(app(WorkforceAuthorityService::class)->isPresent($mobile->fresh()));
        $this->assertSame(TeamAvailabilityStatus::Offline, $mobile->fresh()->availability_status);

        $day = app(AttendanceRegisterService::class)->refreshDay(
            $mobile->fresh(),
            Carbon::parse('2026-12-03', 'Asia/Kolkata'),
        );
        $this->assertNotNull($day);
        $this->assertSame(AttendanceDayStatus::NotStarted, $day->status);
        $this->assertNull($day->first_login_at);
        $this->assertSame(0, (int) $day->active_duration_seconds);

        $shift = app(ShiftNoLoginTelegramService::class)->run('2026-12-03', '2026-12-03 10:30:00', true);
        $this->assertNotSame([], $shift['messages']);
        $this->assertStringContainsString('• Meera — Marked Auto Leave due to non-login', $shift['messages'][0]);
        $this->assertStringNotContainsString('Dev', $shift['messages'][0]);

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'Asia/Kolkata'));
        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve('daily'),
        );
        $mobileRow = collect($report->staff)->firstWhere('userId', $mobile->id);
        $desktopRow = collect($report->staff)->firstWhere('userId', $desktop->id);

        $this->assertNotNull($mobileRow);
        $this->assertNotNull($desktopRow);
        $this->assertSame(0, $mobileRow->activeSeconds);
        $this->assertSame(3600, $desktopRow->activeSeconds);

        $message = $this->leaderboard($report);
        $ranking = strstr($message, 'Not logged in:', true);

        $this->assertIsString($ranking);
        $this->assertStringContainsString('Dev', $ranking);
        $this->assertStringContainsString('1:00', $ranking);
        $this->assertStringNotContainsString('Meera', $ranking);
        $this->assertStringContainsString('Not logged in: Meera', $message);
    }

    private function seedDesktopWork(User $user): void
    {
        WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => '2026-12-03',
            'login_at' => Carbon::parse('2026-12-03 10:00:00', 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => 3600,
            'idle_duration_seconds' => 0,
            'last_activity_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
            'last_tick_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'),
        ]);
    }

    private function leaderboard(mixed $report = null): string
    {
        $window = app(AgentPerformanceWindowResolver::class)->resolve('daily');
        $report ??= app(AgentPerformanceAggregator::class)->aggregate($window);
        $userIds = array_map(
            static fn ($row): int => $row->userId,
            $report->staff,
        );
        $worked = app(QualifyingWorkSessionQuery::class)->userIdsForDate($userIds, '2026-12-03');

        return app(AgentPerformanceGroupFormatter::class)->render(
            $report,
            new AgentPerformanceGroupContext([], [], true, array_keys($worked)),
        );
    }

    private function agent(string $name, string $email): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Offline,
            'availability_updated_at' => now(),
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:00:00',
            'short_break_count' => 2,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);

        return $user->fresh(['workSchedule', 'roles']);
    }
}
