<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\OperationsRoleService;
use App\Services\Operations\PresenceEngineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HumanInactivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedHumanActivityMinutesAgo(int $minutes): void
    {
        session([
            HumanInactivityService::SESSION_KEY => now()->subMinutes($minutes)->getTimestamp(),
        ]);
    }

    private function assertHumanActivityKeyMissing(): void
    {
        $this->assertTrue(session()->missing(HumanInactivityService::SESSION_KEY));
    }

    public function test_staff_legacy_session_initializes_on_background_poll_then_expires_at_fifteen_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->assertHumanActivityKeyMissing();

        $this->getJson(route('dashboard.live'))->assertOk();

        $initializedAt = (int) session(HumanInactivityService::SESSION_KEY);
        $this->assertSame(now()->getTimestamp(), $initializedAt);

        Carbon::setTestNow(now()->addMinutes(5));

        $this->getJson(route('notifications.poll'))->assertOk();
        $this->assertSame($initializedAt, (int) session(HumanInactivityService::SESSION_KEY));

        Carbon::setTestNow(Carbon::parse('2026-08-01 10:15:00', 'Asia/Kolkata'));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_staff_legacy_session_html_redirects_to_login_after_fifteen_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->assertHumanActivityKeyMissing();

        $this->getJson(route('dashboard.live'))->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-08-01 10:15:00', 'Asia/Kolkata'));

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_super_admin_legacy_session_initializes_and_expires_at_sixty_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superAdmin);
        $this->assertHumanActivityKeyMissing();
        $this->assertFalse(app(OperationsRoleService::class)->isAttendanceTracked($superAdmin));

        $this->getJson(route('session.status'))->assertOk();

        $initializedAt = (int) session(HumanInactivityService::SESSION_KEY);
        $this->assertSame(now()->getTimestamp(), $initializedAt);

        Carbon::setTestNow(now()->addMinutes(15));

        $this->getJson(route('dashboard.live'))->assertOk();
        $this->assertSame($initializedAt, (int) session(HumanInactivityService::SESSION_KEY));

        Carbon::setTestNow(now()->addMinutes(45));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_existing_human_timestamp_is_not_advanced_by_background_poll_or_probe(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(10);

        $original = (int) session(HumanInactivityService::SESSION_KEY);

        $this->getJson(route('dashboard.live'))->assertOk();
        $this->getJson(route('session.status'))->assertOk();
        $this->postJson(route('presence.heartbeat'), ['source' => 'heartbeat'])->assertOk();

        $this->assertSame($original, (int) session(HumanInactivityService::SESSION_KEY));

        Carbon::setTestNow(now()->addMinutes(6));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_staff_genuine_human_activity_at_minute_fourteen_extends_strict_deadline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(0);

        Carbon::setTestNow(now()->addMinutes(14));

        $this->postJson(route('session.human-activity'), ['source' => 'interaction'])->assertOk();

        $refreshedAt = (int) session(HumanInactivityService::SESSION_KEY);
        $this->assertSame(now()->getTimestamp(), $refreshedAt);

        Carbon::setTestNow(Carbon::parse('2026-08-01 10:15:00', 'Asia/Kolkata'));

        $this->getJson(route('dashboard.live'))->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-08-01 10:28:59', 'Asia/Kolkata'));

        $this->getJson(route('dashboard.live'))->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-08-01 10:29:00', 'Asia/Kolkata'));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_staff_background_poll_at_minute_fourteen_does_not_extend_strict_deadline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(0);

        Carbon::setTestNow(now()->addMinutes(14));

        $this->getJson(route('dashboard.live'))->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-08-01 10:15:00', 'Asia/Kolkata'));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_expired_session_rejects_human_activity_post_without_resurrection(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(0);

        Carbon::setTestNow(now()->addMinutes(16));

        $this->postJson(route('session.human-activity'), ['source' => 'interaction'])->assertUnauthorized();
    }

    public function test_human_activity_rejects_client_supplied_timestamps(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(5);

        $before = (int) session(HumanInactivityService::SESSION_KEY);

        $this->postJson(route('session.human-activity'), [
            'source' => 'interaction',
            'timestamp' => now()->subHours(2)->getTimestamp(),
        ])->assertUnprocessable();

        $this->assertSame($before, (int) session(HumanInactivityService::SESSION_KEY));
    }

    public function test_presence_freshness_uses_active_threshold_configuration(): void
    {
        config(['presence.active_threshold_minutes' => 3]);

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $service = app(HumanInactivityService::class);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(2);
        $this->getJson(route('session.status'))->assertOk();
        $this->assertTrue($service->hasFreshHumanInteraction($this->app['request']));

        $this->seedHumanActivityMinutesAgo(4);
        $this->getJson(route('session.status'))->assertOk();
        $this->assertFalse($service->hasFreshHumanInteraction($this->app['request']));
    }

    public function test_staff_expires_after_background_polling_without_advancing_human_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(0);

        $original = session(HumanInactivityService::SESSION_KEY);

        Carbon::setTestNow(now()->addMinutes(10));

        $this->getJson(route('dashboard.live'));
        $this->getJson(route('notifications.poll'));
        $this->postJson(route('presence.heartbeat'), ['source' => 'heartbeat']);

        $this->assertSame($original, session(HumanInactivityService::SESSION_KEY));

        Carbon::setTestNow(now()->addMinutes(7));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_staff_html_request_redirects_guest_on_human_expiry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(0);

        Carbon::setTestNow(now()->addMinutes(16));

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_genuine_human_activity_signal_resets_staff_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(0);

        Carbon::setTestNow(now()->addMinutes(14));

        $this->postJson(route('session.human-activity'), ['source' => 'interaction'])->assertOk();

        $fresh = session(HumanInactivityService::SESSION_KEY);
        $this->assertGreaterThan(now()->subMinute()->getTimestamp(), (int) $fresh);

        Carbon::setTestNow(now()->addMinutes(10));

        $this->getJson(route('dashboard.live'))->assertOk();
    }

    public function test_super_admin_survives_background_polling_until_sixty_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superAdmin);
        $this->seedHumanActivityMinutesAgo(0);

        Carbon::setTestNow(now()->addMinutes(45));

        $this->getJson(route('dashboard.live'))->assertOk();
        $this->getJson(route('session.status'))->assertOk();

        Carbon::setTestNow(now()->addMinutes(16));

        $this->getJson(route('dashboard.live'))->assertUnauthorized();
    }

    public function test_timer_only_heartbeat_does_not_record_presence_without_fresh_human_signal(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 10:00:00', 'Asia/Kolkata'));

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $presence = app(PresenceEngineService::class);
        $workSession = $presence->startSession($agent);
        $workSession?->update(['last_activity_at' => now()->subMinutes(10)]);
        $originalActivity = $workSession?->fresh()->last_activity_at?->copy();

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(10);

        $this->postJson(route('presence.heartbeat'), ['source' => 'heartbeat'])->assertOk();

        $workSession?->refresh();
        $this->assertTrue($originalActivity?->equalTo($workSession?->last_activity_at));
    }

    public function test_session_status_does_not_advance_human_timestamp(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent);
        $this->seedHumanActivityMinutesAgo(2);

        $before = session(HumanInactivityService::SESSION_KEY);

        $this->getJson(route('session.status'))->assertOk();

        $this->assertSame($before, session(HumanInactivityService::SESSION_KEY));
    }

    public function test_login_initializes_human_activity_timestamp(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect();

        $this->assertIsInt(session(HumanInactivityService::SESSION_KEY));
    }
}
