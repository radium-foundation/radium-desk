<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RestrictMobileToLeaveRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));
        config([
            'workforce_calendar.retroactive_leave_days' => 2,
            'workforce.auto_leave_explanation.enabled' => true,
            'workforce.auto_leave_explanation.starts_at' => '2026-06-01',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_non_admin_on_mobile_is_silently_redirected_from_core_desk_routes(): void
    {
        $agent = $this->staffUser(RolePermissionSeeder::ROLE_AGENT);

        foreach (['/dashboard', '/orders', '/search'] as $path) {
            $response = $this->actingAs($agent)
                ->withHeaders(['User-Agent' => self::MOBILE_UA])
                ->get($path);

            $response->assertRedirect(route('leave-requests.index'));
            $response->assertSessionMissing('status');
            $response->assertSessionMissing('warning');
            $response->assertSessionMissing('errors');
        }
    }

    public function test_non_admin_on_mobile_can_use_leave_requests_and_logout(): void
    {
        $agent = $this->staffUser(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->withHeaders(['User-Agent' => self::MOBILE_UA])
            ->get(route('leave-requests.index'))
            ->assertOk();

        $this->actingAs($agent)
            ->withHeaders(['User-Agent' => self::MOBILE_UA])
            ->post(route('leave-requests.store'), [
                'start_date' => '2026-07-10',
                'end_date' => '2026-07-12',
                'reason' => 'Personal leave from mobile',
            ])
            ->assertRedirect();

        $this->actingAs($agent)
            ->withHeaders(['User-Agent' => self::MOBILE_UA])
            ->post(route('logout'))
            ->assertRedirect();

        $this->assertGuest();
    }

    public function test_non_admin_on_mobile_gets_forbidden_json_for_blocked_ajax_requests(): void
    {
        $agent = $this->staffUser(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $this->actingAs($agent)
            ->withHeaders([
                'User-Agent' => self::MOBILE_UA,
                'Accept' => 'application/json',
            ])
            ->post(route('todos.store'), [
                'title' => 'Blocked on mobile',
            ])
            ->assertForbidden()
            ->assertJson(['message' => 'Forbidden.']);
    }

    public function test_non_admin_on_mobile_can_open_absence_explanation_without_redirect_loop(): void
    {
        $agent = $this->staffUser(RolePermissionSeeder::ROLE_AGENT);
        $this->pendingAutoLeaveIncident($agent, '2026-07-05');

        $this->actingAs($agent)
            ->withHeaders(['User-Agent' => self::MOBILE_UA])
            ->get(route('workforce.absence-explanation'))
            ->assertOk()
            ->assertSee('Absence explanation');
    }

    public function test_non_admin_on_desktop_keeps_full_desk_access(): void
    {
        $agent = $this->staffUser(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->withHeaders(['User-Agent' => self::DESKTOP_UA])
            ->get(route('dashboard'))
            ->assertOk();
    }

    public function test_admin_roles_on_mobile_keep_full_desk_access(): void
    {
        $superadmin = User::factory()->create(['is_active' => true]);
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        foreach ([$superadmin, $admin] as $user) {
            $this->actingAs($user)
                ->withHeaders(['User-Agent' => self::MOBILE_UA])
                ->get(route('dashboard'))
                ->assertOk();
        }
    }

    private function staffUser(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function pendingAutoLeaveIncident(User $user, string $workDate): void
    {
        WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'shift_start' => '10:00',
            'grace_minutes' => 20,
            'prior_incidents' => 0,
            'marked_at' => now(),
        ]);
    }
}