<?php

namespace Tests\Feature\Auth;

use App\Enums\PresenceStatus;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\PresenceEngineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BackgroundPresenceRouteTest extends TestCase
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

    public function test_background_polls_do_not_advance_presence_or_block_idle_accrual(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:10:00', 'Asia/Kolkata'));

        $agent = $this->agent();
        $session = $this->openSession($agent);
        $session->update([
            'last_activity_at' => Carbon::parse('2026-12-05 10:00:00', 'Asia/Kolkata'),
            'last_tick_at' => Carbon::parse('2026-12-05 10:06:00', 'Asia/Kolkata'),
        ]);
        $activeBefore = (int) $session->fresh()->active_duration_seconds;
        $idleBefore = (int) $session->fresh()->idle_duration_seconds;

        $this->actingAs($agent);
        session([HumanInactivityService::SESSION_KEY => now()->getTimestamp()]);

        $this->getJson(route('notifications.poll'))->assertOk();
        $this->getJson(route('dashboard.live'))->assertOk();
        $this->getJson(route('dashboard.live.counts'))->assertStatus(422);
        $this->getJson(route('dashboard.live.rows'))->assertOk();
        $this->postJson(route('presence.heartbeat'), ['source' => 'heartbeat'])->assertOk();
        $this->getJson(route('session.status'))->assertOk();

        $session->refresh();

        $this->assertSame('2026-12-05 10:00:00', $session->last_activity_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05 10:06:00', $session->last_tick_at?->format('Y-m-d H:i:s'));
        $this->assertSame($activeBefore, (int) $session->active_duration_seconds);
        $this->assertSame($idleBefore, (int) $session->idle_duration_seconds);
        $this->assertSame(PresenceStatus::Idle, app(PresenceEngineService::class)->presenceStatus($agent));

        Carbon::setTestNow(Carbon::parse('2026-12-05 10:11:00', 'Asia/Kolkata'));

        $this->get(route('dashboard'))->assertOk();

        $session->refresh();

        $this->assertSame('2026-12-05 10:11:00', $session->last_activity_at?->format('Y-m-d H:i:s'));
        $this->assertGreaterThan($idleBefore, (int) $session->idle_duration_seconds);
        $this->assertSame($activeBefore, (int) $session->active_duration_seconds);
        $this->assertSame(PresenceStatus::Active, app(PresenceEngineService::class)->presenceStatus($agent));
    }

    public function test_broadcasting_auth_does_not_reset_human_clock_or_presence(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:00', 'Asia/Kolkata'));

        $agent = $this->agent();
        $session = $this->openSession($agent);
        $staleAt = now()->subMinutes(6);
        $session->update([
            'last_activity_at' => $staleAt,
            'last_tick_at' => $staleAt,
        ]);

        $this->actingAs($agent);
        $humanAt = now()->subMinutes(10)->getTimestamp();
        session([HumanInactivityService::SESSION_KEY => $humanAt]);

        $response = $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-dashboard.'.$agent->id,
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame($humanAt, (int) session(HumanInactivityService::SESSION_KEY));

        $session->refresh();
        $this->assertTrue($staleAt->equalTo($session->last_activity_at));
        $this->assertSame(PresenceStatus::Idle, app(PresenceEngineService::class)->presenceStatus($agent));
    }

    public function test_navigation_human_activity_and_business_action_keep_presence_active(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Asia/Kolkata'));

        $agent = $this->agent();
        $session = $this->openSession($agent);
        $session->update([
            'last_activity_at' => now()->subMinutes(4),
            'last_tick_at' => now()->subMinutes(4),
        ]);

        $this->actingAs($agent);
        session([HumanInactivityService::SESSION_KEY => now()->subMinutes(4)->getTimestamp()]);

        $this->get(route('dashboard'))->assertOk();

        $session->refresh();
        $this->assertSame('2026-12-05 12:00:00', $session->last_activity_at?->format('Y-m-d H:i:s'));
        $this->assertSame(PresenceStatus::Active, app(PresenceEngineService::class)->presenceStatus($agent));

        Carbon::setTestNow(Carbon::parse('2026-12-05 12:06:00', 'Asia/Kolkata'));
        $session->update([
            'last_activity_at' => now()->subMinutes(6),
            'last_tick_at' => now()->subMinutes(6),
        ]);

        $this->postJson(route('session.human-activity'), ['source' => 'interaction'])->assertOk();

        $session->refresh();
        $this->assertSame('2026-12-05 12:06:00', $session->last_activity_at?->format('Y-m-d H:i:s'));
        $this->assertSame(now()->getTimestamp(), (int) session(HumanInactivityService::SESSION_KEY));
        $this->assertSame(PresenceStatus::Active, app(PresenceEngineService::class)->presenceStatus($agent));

        Carbon::setTestNow(Carbon::parse('2026-12-05 12:12:00', 'Asia/Kolkata'));
        $session->update([
            'last_activity_at' => now()->subMinutes(6),
            'last_tick_at' => now()->subMinutes(6),
        ]);

        $this->patch(route('profile.availability.update'), [
            'availability_status' => 'busy',
        ])->assertRedirect();

        $session->refresh();
        $this->assertSame('2026-12-05 12:12:00', $session->last_activity_at?->format('Y-m-d H:i:s'));
        $this->assertSame(PresenceStatus::Active, app(PresenceEngineService::class)->presenceStatus($agent));
    }

    private function agent(): User
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $agent;
    }

    private function openSession(User $agent): WorkSession
    {
        $session = app(PresenceEngineService::class)->startSession($agent);
        $this->assertNotNull($session);

        return $session;
    }
}
