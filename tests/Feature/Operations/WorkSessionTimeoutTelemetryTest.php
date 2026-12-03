<?php

namespace Tests\Feature\Operations;

use App\Enums\TeamAvailabilityStatus;
use App\Enums\WorkSessionEndReason;
use App\Http\Middleware\EnforceHumanInactivityTimeout;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionTimeoutEvent;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\PresenceEngineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class WorkSessionTimeoutTelemetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'));
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_scheduler_timeout_records_away_reason_role_and_inactivity_without_conflating_durations(): void
    {
        $agent = $this->agent('Scheduler Agent');
        $session = WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => now()->subMinutes(40),
            'last_activity_at' => now()->subMinutes(16),
            'last_tick_at' => now(),
            'active_duration_seconds' => 100,
            'session_duration_seconds' => null,
        ]);

        $processed = app(PresenceEngineService::class)->processTimedOutSessions();

        $this->assertSame(1, $processed);
        $session->refresh();
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $session->ended_reason);
        $this->assertSame(2400, (int) $session->session_duration_seconds);
        $this->assertSame(100, (int) $session->active_duration_seconds);
        $this->assertNotSame($session->session_duration_seconds, $session->active_duration_seconds);

        $event = WorkSessionTimeoutEvent::query()->sole();
        $this->assertSame(WorkSessionEndReason::AwayTimeout, $event->reason);
        $this->assertSame($agent->id, $event->user_id);
        $this->assertSame($session->id, $event->work_session_id);
        $this->assertSame('agent', $event->role_snapshot);
        $this->assertSame(16 * 60, $event->inactivity_seconds);
    }

    public function test_staff_web_timeout_uses_the_human_clock_and_links_the_open_session(): void
    {
        $agent = $this->agent('Web Agent');
        $session = app(PresenceEngineService::class)->startSession($agent);
        $this->assertNotNull($session);

        $request = $this->requestFor($agent, now()->subMinutes(16));
        Auth::login($agent);

        $response = app(EnforceHumanInactivityTimeout::class)->handle(
            $request,
            fn () => response('still-open'),
        );

        $this->assertNotSame('still-open', $response->getContent());
        $session->refresh();
        $this->assertSame(WorkSessionEndReason::HumanInactivityStaff, $session->ended_reason);

        $event = WorkSessionTimeoutEvent::query()->sole();
        $this->assertSame(WorkSessionEndReason::HumanInactivityStaff, $event->reason);
        $this->assertSame($session->id, $event->work_session_id);
        $this->assertSame('agent', $event->role_snapshot);
        $this->assertSame(16 * 60, $event->inactivity_seconds);
        $this->assertNotSame($event->inactivity_seconds, $session->session_duration_seconds);
    }

    public function test_super_admin_web_timeout_without_a_work_session_keeps_a_null_session_id(): void
    {
        $admin = User::factory()->create(['name' => 'Super Admin']);
        $admin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);
        Auth::login($admin);

        app(HumanInactivityService::class)->terminateExpiredSession(
            $admin,
            $this->requestFor($admin, now()->subMinutes(60)),
        );

        $this->assertSame(0, WorkSession::query()->count());
        $event = WorkSessionTimeoutEvent::query()->sole();
        $this->assertSame(WorkSessionEndReason::HumanInactivitySuperAdmin, $event->reason);
        $this->assertNull($event->work_session_id);
        $this->assertSame('superadmin', $event->role_snapshot);
        $this->assertSame(60 * 60, $event->inactivity_seconds);
    }

    public function test_manual_logout_and_session_replacement_remain_distinct(): void
    {
        $agent = $this->agent('Logout Agent');
        $manual = app(PresenceEngineService::class)->startSession($agent);
        app(PresenceEngineService::class)->closeSession($agent, WorkSessionEndReason::ManualLogout);

        Carbon::setTestNow(now()->addHour());
        $replaced = app(PresenceEngineService::class)->startSession($agent);
        app(PresenceEngineService::class)->closeSession($agent, WorkSessionEndReason::SessionReplaced);

        $manual->refresh();
        $replaced->refresh();
        $this->assertSame(WorkSessionEndReason::ManualLogout, $manual->ended_reason);
        $this->assertSame(WorkSessionEndReason::SessionReplaced, $replaced->ended_reason);

        $reasons = WorkSessionTimeoutEvent::query()->orderBy('id')->pluck('reason')->all();
        $this->assertSame([
            WorkSessionEndReason::ManualLogout,
            WorkSessionEndReason::SessionReplaced,
        ], $reasons);
    }

    public function test_scheduler_and_web_timeout_race_writes_one_event(): void
    {
        $agent = $this->agent('Race Agent');
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => now()->toDateString(),
            'login_at' => now()->subMinutes(40),
            'last_activity_at' => now()->subMinutes(16),
            'last_tick_at' => now(),
            'active_duration_seconds' => 50,
        ]);

        app(PresenceEngineService::class)->processTimedOutSessions();
        Auth::login($agent);
        app(HumanInactivityService::class)->terminateExpiredSession(
            $agent,
            $this->requestFor($agent, now()->subMinutes(16)),
        );

        $this->assertSame(1, WorkSessionTimeoutEvent::query()->count());
        $this->assertSame(
            WorkSessionEndReason::AwayTimeout,
            WorkSessionTimeoutEvent::query()->sole()->reason,
        );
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
