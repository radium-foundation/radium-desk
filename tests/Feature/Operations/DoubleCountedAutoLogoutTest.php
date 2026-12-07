<?php

namespace Tests\Feature\Operations;

use App\Enums\TeamAvailabilityStatus;
use App\Enums\WorkSessionEndReason;
use App\Enums\WorkSessionOrigin;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionTimeoutEvent;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\AgentPerformance\AgentPerformanceAggregator;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use App\Services\Operations\PresenceEngineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DoubleCountedAutoLogoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Asia/Kolkata'));
        $this->seed(RolePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_return_after_away_timeout_does_not_insert_a_second_event_and_counts_one_logout(): void
    {
        $agent = $this->agent('Returning Agent');
        $session = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => now()->subMinutes(40),
            'last_activity_at' => now()->subMinutes(16),
            'last_tick_at' => now(),
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => 100,
        ]);

        $this->assertSame(1, app(PresenceEngineService::class)->processTimedOutSessions());

        Carbon::setTestNow(now()->addMinutes(10));
        Auth::guard('web')->login($agent);
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $agent->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);
        $request = $this->requestFor($agent, now()->subMinutes(26));
        $this->assertTrue($request->session()->has(HumanInactivityService::SESSION_KEY));

        app(HumanInactivityService::class)->terminateExpiredSession($agent, $request);

        $session->refresh();
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $session->ended_reason);
        $this->assertSame(1, WorkSessionTimeoutEvent::query()->count());
        $event = WorkSessionTimeoutEvent::query()->sole();
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $event->reason);
        $this->assertSame($session->id, $event->work_session_id);
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertFalse($request->session()->has(HumanInactivityService::SESSION_KEY));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $agent->id)->count());
        $this->assertSame(1, $this->autoLogoutsFor($agent));
    }

    public function test_historical_orphan_after_away_timeout_counts_once_without_deleting_rows(): void
    {
        $agent = $this->agent('Historical Agent');
        $session = $this->closedSession($agent, WorkSessionEndReason::AwayTimeout, '10:00:00', '11:00:00');
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $agent->id,
            'occurred_at' => Carbon::parse('2026-12-07 11:00:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::AwayTimeout,
            'role_snapshot' => 'agent',
            'work_session_id' => $session->id,
        ]);
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $agent->id,
            'occurred_at' => Carbon::parse('2026-12-07 11:10:00', 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivityStaff,
            'role_snapshot' => 'agent',
            'work_session_id' => null,
        ]);

        $this->assertSame(2, WorkSessionTimeoutEvent::query()->count());
        $this->assertSame(1, WorkSession::query()->count());
        $this->assertSame(1, $this->autoLogoutsFor($agent));
    }

    public function test_two_separate_away_timeouts_count_twice_even_when_each_has_an_echo(): void
    {
        $agent = $this->agent('Two Sessions');
        $first = $this->closedSession($agent, WorkSessionEndReason::AwayTimeout, '10:00:00', '11:00:00');
        $second = $this->closedSession($agent, WorkSessionEndReason::AwayTimeout, '13:00:00', '14:00:00');
        $this->orphan($agent, '11:10:00');
        $this->orphan($agent, '14:10:00');

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, WorkSessionTimeoutEvent::query()->count());
        $this->assertSame(2, $this->autoLogoutsFor($agent));
    }

    public function test_human_inactivity_that_closes_an_open_session_counts_once(): void
    {
        $agent = $this->agent('Open Session');
        $session = app(PresenceEngineService::class)->startSession($agent);
        $this->assertNotNull($session);
        Auth::guard('web')->login($agent);

        app(HumanInactivityService::class)->terminateExpiredSession(
            $agent,
            $this->requestFor($agent, now()->subMinutes(16)),
        );

        $session->refresh();
        $this->assertSame(WorkSessionEndReason::HumanInactivityStaff, $session->ended_reason);
        $event = WorkSessionTimeoutEvent::query()->sole();
        $this->assertSame(WorkSessionEndReason::HumanInactivityStaff, $event->reason);
        $this->assertSame($session->id, $event->work_session_id);
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertSame(1, $this->autoLogoutsFor($agent));
    }

    public function test_orphan_after_a_later_login_is_not_treated_as_an_echo(): void
    {
        $agent = $this->agent('Logged In Again');
        $this->closedSession($agent, WorkSessionEndReason::AwayTimeout, '10:00:00', '11:00:00');
        $this->closedSession($agent, WorkSessionEndReason::ManualLogout, '12:00:00', '13:00:00');
        $this->orphan($agent, '14:00:00');

        $this->assertSame(2, $this->autoLogoutsFor($agent));
    }

    public function test_standalone_human_inactivity_without_a_preceding_timeout_still_counts(): void
    {
        $agent = $this->agent('Standalone');
        $this->orphan($agent, '14:00:00');

        $this->assertSame(1, $this->autoLogoutsFor($agent));
    }

    public function test_human_inactivity_after_manual_logout_still_records_a_standalone_event(): void
    {
        $agent = $this->agent('Manual Then Idle');
        $session = app(PresenceEngineService::class)->startSession($agent);
        app(PresenceEngineService::class)->closeSession($agent, WorkSessionEndReason::ManualLogout);
        Carbon::setTestNow(now()->addMinutes(20));
        Auth::guard('web')->login($agent);

        app(HumanInactivityService::class)->terminateExpiredSession(
            $agent,
            $this->requestFor($agent, now()->subMinutes(20)),
        );

        $session->refresh();
        $this->assertSame(WorkSessionEndReason::ManualLogout, $session->ended_reason);
        $this->assertNull(WorkSession::query()->whereNull('logout_at')->first());
        $orphan = WorkSessionTimeoutEvent::query()->whereNull('work_session_id')->sole();
        $this->assertSame(WorkSessionEndReason::HumanInactivityStaff, $orphan->reason);
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertSame(1, $this->autoLogoutsFor($agent));
    }

    private function autoLogoutsFor(User $user): int
    {
        $report = app(AgentPerformanceAggregator::class)->aggregate(
            app(AgentPerformanceWindowResolver::class)->resolve(
                'daily',
                null,
                Carbon::parse('2026-12-07 18:30:00', 'Asia/Kolkata'),
            ),
        );

        foreach ($report->staff as $row) {
            if ($row->userId === $user->id) {
                return (int) $row->autoLogouts;
            }
        }

        $this->fail('Staff row missing for '.$user->name);
    }

    private function closedSession(
        User $user,
        WorkSessionEndReason $reason,
        string $login,
        string $logout,
    ): WorkSession {
        return WorkSession::query()->create([
            'user_id' => $user->id,
            'work_date' => '2026-12-07',
            'login_at' => Carbon::parse('2026-12-07 '.$login, 'Asia/Kolkata'),
            'logout_at' => Carbon::parse('2026-12-07 '.$logout, 'Asia/Kolkata'),
            'ended_reason' => $reason,
            'origin' => WorkSessionOrigin::Login,
            'is_attributable' => true,
            'active_duration_seconds' => 60,
        ]);
    }

    private function orphan(User $user, string $at): void
    {
        WorkSessionTimeoutEvent::query()->create([
            'user_id' => $user->id,
            'occurred_at' => Carbon::parse('2026-12-07 '.$at, 'Asia/Kolkata'),
            'reason' => WorkSessionEndReason::HumanInactivityStaff,
            'role_snapshot' => 'agent',
            'work_session_id' => null,
        ]);
    }

    private function agent(string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'availability_status' => TeamAvailabilityStatus::Available,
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

        return $user->fresh();
    }

    private function requestFor(User $user, Carbon $lastHumanInteraction): Request
    {
        $session = app('session.store');
        $session->start();
        $session->put(HumanInactivityService::SESSION_KEY, $lastHumanInteraction->getTimestamp());

        $request = Request::create('/dashboard', 'POST');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
