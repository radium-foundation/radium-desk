<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginIntendedUrlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_login_get_stores_valid_intended_in_session(): void
    {
        $this->get(route('login', ['intended' => '/dashboard?queue=ready']));

        $this->assertSame('/dashboard?queue=ready', session('url.intended'));
    }

    public function test_login_get_does_not_store_open_redirect(): void
    {
        $this->get(route('login', ['intended' => '//evil.com']));

        $this->assertNull(session('url.intended'));
    }

    public function test_login_get_does_not_override_existing_session_intended(): void
    {
        $this->withSession(['url.intended' => '/dashboard'])
            ->get(route('login', ['intended' => '/admin/platform']));

        $this->assertSame('/dashboard', session('url.intended'));
    }

    public function test_successful_login_redirects_to_valid_intended_path(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->get(route('login', ['intended' => '/dashboard?filter=test']));
        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard?filter=test');

        $this->assertAuthenticatedAs($agent);
    }

    public function test_successful_login_falls_back_to_role_home_without_intended(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_intended_url_does_not_bypass_authorization_after_login(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $platformPath = parse_url(route('admin.platform.index'), PHP_URL_PATH);

        $this->assertIsString($platformPath);

        $this->get(route('login', ['intended' => $platformPath]));
        $this->post(route('login'), [
            'email' => $agent->email,
            'password' => 'password',
        ]);

        $this->actingAs($agent)
            ->get($platformPath)
            ->assertForbidden();
    }

    public function test_session_expired_notice_shown_with_expired_query_flag(): void
    {
        $this->get(route('login', ['expired' => 1]))
            ->assertOk()
            ->assertSee('Your session expired. Please sign in again.', false)
            ->assertDontSee('is-invalid', false)
            ->assertDontSee('alert-danger', false)
            ->assertDontSee('invalid-feedback', false);
    }
}
