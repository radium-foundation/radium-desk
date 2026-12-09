<?php

namespace Tests\Feature;

use App\Enums\PresenceStatus;
use App\Enums\TeamAvailabilityStatus;
use App\Enums\WorkSessionEndReason;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\PresenceEngineService;
use App\Services\Operations\TeamMemberActivityService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PresenceEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'presence.active_threshold_minutes' => 5,
            'presence.away_timeout_minutes' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_login_starts_work_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 08:58:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Avinash Jha');

        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $session = WorkSession::query()->where('user_id', $agent->id)->first();

        $this->assertNotNull($session);
        $this->assertTrue($session->isOpen());
        $this->assertSame('2026-07-06', $session->work_date->toDateString());
        $this->assertSame('08:58', $session->login_at?->format('H:i'));
        $this->assertTrue($session->on_time_login);
    }

    public function test_login_creates_session_and_sets_available_from_offline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Offline Login Agent', TeamAvailabilityStatus::Offline);

        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $agent->refresh();

        $this->assertNotNull(WorkSession::query()->where('user_id', $agent->id)->first());
        $this->assertSame(TeamAvailabilityStatus::Available, $agent->availability_status);
    }

    public function test_login_preserves_busy_availability(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Busy Login Agent', TeamAvailabilityStatus::Busy);

        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $agent->refresh();

        $this->assertSame(TeamAvailabilityStatus::Busy, $agent->availability_status);
    }

    public function test_admin_login_creates_workforce_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00', 'Asia/Kolkata'));

        $admin = User::factory()->create([
            'name' => 'Ops Admin',
            'password' => bcrypt('password'),
            'availability_status' => TeamAvailabilityStatus::Offline,
            'availability_updated_at' => now(),
        ]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->post(route('login'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertNotNull(WorkSession::query()->where('user_id', $admin->id)->first());
    }

    public function test_superadmin_login_does_not_create_workforce_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00', 'Asia/Kolkata'));

        $owner = User::factory()->create([
            'name' => 'Owner',
            'password' => bcrypt('password'),
            'availability_status' => TeamAvailabilityStatus::Offline,
            'availability_updated_at' => now(),
        ]);
        $owner->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->post(route('login'), [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.platform.index', absolute: false));

        $this->assertNull(WorkSession::query()->where('user_id', $owner->id)->first());
    }

    public function test_logout_closes_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Logout Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $presenceEngine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-06 18:10:00', 'Asia/Kolkata'));

        $closed = $presenceEngine->closeSession($agent, WorkSessionEndReason::ManualLogout);

        $this->assertNotNull($closed?->logout_at);
        $this->assertSame(WorkSessionEndReason::ManualLogout, $closed?->ended_reason);
        $this->assertSame('18:10', $closed?->logout_at?->format('H:i'));

        $agent->refresh();
        $this->assertSame(TeamAvailabilityStatus::Offline, $agent->availability_status);
    }

    public function test_logout_route_closes_session_and_sets_offline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Route Logout Agent', TeamAvailabilityStatus::Offline);

        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $agent->refresh();
        $this->assertSame(TeamAvailabilityStatus::Available, $agent->availability_status);

        $this->actingAs($agent)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $agent->refresh();

        $this->assertNull(app(PresenceEngineService::class)->openSessionFor($agent));
        $this->assertSame(TeamAvailabilityStatus::Offline, $agent->availability_status);
    }

    public function test_activity_under_five_minutes_is_active(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Active Agent');
        $session = app(PresenceEngineService::class)->startSession($agent);
        $session?->update(['last_activity_at' => now()->subMinutes(4)]);

        $agent->refresh();

        $this->assertSame(
            PresenceStatus::Active,
            app(PresenceEngineService::class)->presenceStatus($agent),
        );
    }

    public function test_inactivity_between_five_and_fifteen_minutes_is_idle(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Idle Agent');
        $session = app(PresenceEngineService::class)->startSession($agent);
        $session?->update(['last_activity_at' => now()->subMinutes(8)]);

        $agent->refresh();

        $this->assertSame(
            PresenceStatus::Idle,
            app(PresenceEngineService::class)->presenceStatus($agent),
        );
    }

    public function test_fifteen_minutes_inactivity_triggers_away_logout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Away Agent');
        $session = app(PresenceEngineService::class)->startSession($agent);
        $session?->update(['last_activity_at' => now()->subMinutes(16)]);

        $agent->refresh();

        $presenceEngine = app(PresenceEngineService::class);

        $this->assertSame(PresenceStatus::Away, $presenceEngine->presenceStatus($agent));
        $this->assertTrue($presenceEngine->shouldForceLogout($agent));

        $processed = $presenceEngine->processTimedOutSessions();
        $this->assertSame(1, $processed);

        $session->refresh();
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $session->ended_reason);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $agent->id)->count());

        $agent->refresh();
        $this->assertSame(TeamAvailabilityStatus::Offline, $agent->availability_status);
    }

    public function test_timeout_cleanup_closes_stale_duplicate_open_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Duplicate Session Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $fresh = $presenceEngine->startSession($agent);
        $this->assertNotNull($fresh);

        // Simulate a race that left an older open session behind.
        $stale = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => now()->subHours(2),
            'last_activity_at' => now()->subMinutes(45),
            'last_tick_at' => now()->subMinutes(45),
        ]);

        $fresh->update([
            'last_activity_at' => now()->subMinutes(2),
            'last_tick_at' => now()->subMinutes(2),
        ]);

        $processed = $presenceEngine->processTimedOutSessions();
        $this->assertSame(1, $processed);

        $stale->refresh();
        $fresh->refresh();

        $this->assertFalse($stale->isOpen());
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $stale->ended_reason);
        $this->assertTrue($fresh->isOpen());
    }

    public function test_timeout_cleanup_closes_null_last_activity_open_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Null Activity Agent');
        $session = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => now()->subHours(2),
            'last_activity_at' => null,
            'last_tick_at' => now()->subHour(),
        ]);

        $processed = app(PresenceEngineService::class)->processTimedOutSessions();
        $this->assertSame(1, $processed);

        $session->refresh();
        $this->assertFalse($session->isOpen());
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $session->ended_reason);
    }

    public function test_timeout_cleanup_closes_untracked_role_open_session(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $owner = User::factory()->create(['name' => 'Untracked Stale Owner']);
        $owner->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $session = WorkSession::query()->create([
            'user_id' => $owner->id,
            'work_date' => now()->toDateString(),
            'login_at' => now()->subHours(2),
            'last_activity_at' => now()->subMinutes(45),
            'last_tick_at' => now()->subMinutes(45),
        ]);

        $processed = app(PresenceEngineService::class)->processTimedOutSessions();
        $this->assertSame(1, $processed);

        $session->refresh();
        $this->assertFalse($session->isOpen());
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $session->ended_reason);
    }

    public function test_lunch_time_is_excluded_from_idle(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 13:35:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Lunch Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $session = $presenceEngine->startSession($agent);

        $session?->update([
            'last_activity_at' => Carbon::parse('2026-07-06 13:30:00', 'Asia/Kolkata'),
            'last_tick_at' => Carbon::parse('2026-07-06 13:30:00', 'Asia/Kolkata'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-06 13:40:00', 'Asia/Kolkata'));

        $presenceEngine->tickSession($session->fresh(), now(), hasActivity: false);
        $session->refresh();

        $this->assertGreaterThan(0, $session->lunch_duration_seconds);
        $this->assertSame(0, $session->idle_duration_seconds);
    }

    public function test_break_allowance_is_respected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Break Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $session = $presenceEngine->startSession($agent);

        $this->assertSame(1200, $session?->break_allowance_seconds);

        $session?->update([
            'last_activity_at' => Carbon::parse('2026-07-06 09:54:00', 'Asia/Kolkata'),
            'last_tick_at' => Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-06 10:10:00', 'Asia/Kolkata'));
        $presenceEngine->tickSession($session->fresh(), now(), hasActivity: false);
        $session->refresh();

        $this->assertSame(600, $session->break_duration_seconds);
        $this->assertSame(0, $session->extra_idle_duration_seconds);

        $session->update(['last_tick_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:30:00', 'Asia/Kolkata'));
        $presenceEngine->tickSession($session->fresh(), now(), hasActivity: false);
        $session->refresh();

        $this->assertSame(1200, $session->break_duration_seconds);
        $this->assertSame(600, $session->extra_idle_duration_seconds);
    }

    public function test_overtime_is_calculated_on_logout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:02:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Overtime Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $presenceEngine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-06 18:10:00', 'Asia/Kolkata'));
        $session = $presenceEngine->closeSession($agent, WorkSessionEndReason::ManualLogout);

        $this->assertSame(600, $session?->overtime_seconds);
        $this->assertSame('10m', $presenceEngine->formatDuration((int) $session?->overtime_seconds));
    }

    public function test_overnight_away_timeout_before_shift_end_has_zero_overtime(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-29 23:45:10', 'Asia/Kolkata'));

        $agent = $this->createAgentWithOvernightSchedule('Shipra OT Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $presenceEngine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-29 23:59:59', 'Asia/Kolkata'));
        $session = $presenceEngine->closeSession($agent, WorkSessionEndReason::AwayTimeout);

        $this->assertNotNull($session);
        $this->assertSame(889, (int) $session->session_duration_seconds);
        $this->assertSame(0, (int) $session->overtime_seconds);
        $this->assertNotSame(86_399, (int) $session->overtime_seconds);
    }

    public function test_after_hours_away_timeout_ot_capped_to_session_wall_past_shift_end(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 20:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('After Hours Away Agent');
        $presenceEngine = app(PresenceEngineService::class);
        $presenceEngine->startSession($agent);

        Carbon::setTestNow(Carbon::parse('2026-07-06 20:15:00', 'Asia/Kolkata'));
        $session = $presenceEngine->closeSession($agent, WorkSessionEndReason::AwayTimeout);

        $this->assertNotNull($session);
        // Session is entirely after 18:00 — OT equals wall duration (15m), not 18:00→20:15.
        $this->assertSame(15 * 60, (int) $session->overtime_seconds);
        $this->assertSame((int) $session->session_duration_seconds, (int) $session->overtime_seconds);
    }

    public function test_work_activity_updates_presence(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Work Activity Agent');
        app(PresenceEngineService::class)->startSession($agent);

        $session = WorkSession::query()->where('user_id', $agent->id)->first();
        $staleAt = now()->subMinutes(10);
        $session?->update([
            'last_activity_at' => $staleAt,
            'last_tick_at' => $staleAt,
        ]);

        app(TeamMemberActivityService::class)->recordCustomerCommunication($agent);

        $agent->refresh();
        $session->refresh();

        // Business productivity may attach to an open session, but must not extend presence.
        $this->assertSame(PresenceStatus::Idle, app(PresenceEngineService::class)->presenceStatus($agent));
        $this->assertSame(1, $session->communication_events_count);
        $this->assertSame(
            $staleAt->format('Y-m-d H:i:s'),
            $session->last_activity_at?->format('Y-m-d H:i:s'),
        );
    }

    public function test_heartbeat_does_not_record_presence_activity(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Heartbeat Agent');
        $session = app(PresenceEngineService::class)->startSession($agent);
        $originalActivity = $session?->last_activity_at?->copy();

        Carbon::setTestNow(now()->addMinutes(2));
        session([HumanInactivityService::SESSION_KEY => now()->getTimestamp()]);

        $this->actingAs($agent)
            ->postJson(route('presence.heartbeat'))
            ->assertOk()
            ->assertJsonPath('presence.status', PresenceStatus::Active->value);

        $session?->refresh();
        $this->assertTrue($originalActivity?->equalTo($session?->last_activity_at));
    }

    public function test_today_session_for_prefers_open_session_over_closed_duplicate_with_same_login_at(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-28 23:11:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Duplicate Login Agent');
        $loginAt = now()->subHours(2);

        $closedTwin = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $loginAt,
            'logout_at' => $loginAt->copy()->addMinutes(16),
            'last_activity_at' => $loginAt,
            'ended_reason' => WorkSessionEndReason::AwayTimeout,
            'session_duration_seconds' => 960,
        ]);

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $loginAt,
            'logout_at' => $loginAt->copy()->addMinutes(16),
            'last_activity_at' => $loginAt,
            'ended_reason' => WorkSessionEndReason::AwayTimeout,
            'session_duration_seconds' => 960,
        ]);

        $openSession = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $loginAt,
            'last_activity_at' => now()->subMinutes(2),
            'last_tick_at' => now()->subMinutes(2),
            'session_duration_seconds' => 0,
            'active_duration_seconds' => 3600,
        ]);

        $presenceEngine = app(PresenceEngineService::class);

        $selected = $presenceEngine->todaySessionFor($agent);
        $snapshot = $presenceEngine->snapshotFor($agent);

        $this->assertNotNull($selected);
        $this->assertSame($openSession->id, $selected->id);
        $this->assertNotSame($closedTwin->id, $selected->id);
        $this->assertTrue($selected->isOpen());
        $this->assertTrue($snapshot['session_open']);
    }

    public function test_today_session_for_selects_latest_open_session_when_multiple_exist(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-28 23:11:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Multiple Open Agent');
        $olderLogin = now()->subHours(3);
        $newerLogin = now()->subHour();

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $olderLogin,
            'last_activity_at' => now()->subMinutes(30),
            'last_tick_at' => now()->subMinutes(30),
        ]);

        $latestOpen = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $newerLogin,
            'last_activity_at' => now()->subMinutes(2),
            'last_tick_at' => now()->subMinutes(2),
        ]);

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $newerLogin,
            'logout_at' => $newerLogin->copy()->addMinutes(16),
            'last_activity_at' => $newerLogin,
            'ended_reason' => WorkSessionEndReason::AwayTimeout,
            'session_duration_seconds' => 960,
        ]);

        $selected = app(PresenceEngineService::class)->todaySessionFor($agent);

        $this->assertNotNull($selected);
        $this->assertSame($latestOpen->id, $selected->id);
        $this->assertTrue($selected->isOpen());
    }

    public function test_today_session_for_returns_latest_closed_when_no_open_session_exists(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-28 23:49:00', 'Asia/Kolkata'));

        $agent = $this->createAgentWithSchedule('Closed Only Agent');
        $loginAt = now()->subHours(2);

        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $loginAt,
            'logout_at' => $loginAt->copy()->addMinutes(16),
            'last_activity_at' => $loginAt,
            'ended_reason' => WorkSessionEndReason::AwayTimeout,
            'session_duration_seconds' => 960,
        ]);

        $latestClosed = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => $loginAt,
            'logout_at' => now(),
            'last_activity_at' => now()->subMinutes(20),
            'ended_reason' => WorkSessionEndReason::AwayTimeout,
            'session_duration_seconds' => 7200,
        ]);

        $presenceEngine = app(PresenceEngineService::class);
        $selected = $presenceEngine->todaySessionFor($agent);
        $snapshot = $presenceEngine->snapshotFor($agent);

        $this->assertNotNull($selected);
        $this->assertSame($latestClosed->id, $selected->id);
        $this->assertFalse($selected->isOpen());
        $this->assertFalse($snapshot['session_open']);
    }

    private function createAgentWithSchedule(
        string $name,
        TeamAvailabilityStatus $status = TeamAvailabilityStatus::Available,
    ): User {
        $user = User::factory()->create([
            'name' => $name,
            'password' => bcrypt('password'),
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $user->update([
            'availability_status' => $status,
            'availability_updated_at' => now(),
        ]);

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

        return $user->fresh(['workSchedule']);
    }

    private function createAgentWithOvernightSchedule(string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'password' => bcrypt('password'),
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $user->update([
            'availability_status' => TeamAvailabilityStatus::Available,
            'availability_updated_at' => now(),
        ]);

        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'work_start_time' => '10:00:00',
            'work_end_time' => '00:00:00',
            'lunch_start_time' => null,
            'lunch_end_time' => null,
            'short_break_count' => 0,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);

        return $user->fresh(['workSchedule']);
    }
}
