<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\HumanInactivityService;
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
