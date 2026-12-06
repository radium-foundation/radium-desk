<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect(route('login', absolute: false));
    }

    public function test_inactive_users_can_not_authenticate(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
    }

    public function test_inactive_users_are_logged_out_when_accessing_the_application(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $this->assertGuest();
        $response->assertRedirect(route('login'));
    }

    public function test_failed_login_shows_one_plain_text_alert_without_field_errors(): void
    {
        $user = User::factory()->create();

        $this->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertRedirect('/login');

        $response = $this->get('/login');
        $html = $response->getContent();

        $response->assertOk();
        $this->assertIsString($html);
        $this->assertSame(1, substr_count($html, 'These credentials do not match our records.'));
        $response->assertSee('alert alert-danger py-2 px-3 small mb-3', false);
        $response->assertDontSee('invalid-feedback', false);
        $response->assertDontSee('is-invalid', false);
        $response->assertDontSee('<ul', false);
    }

    public function test_login_lists_multiple_distinct_errors_once(): void
    {
        $this->from('/login')->post('/login', [
            'email' => '',
            'password' => '',
        ])->assertRedirect('/login');

        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('The email field is required.', false);
        $response->assertSee('The password field is required.', false);
        $response->assertSee('<ul class="mb-0 ps-3">', false);
        $response->assertSee('alert alert-danger py-2 px-3 small mb-3', false);
        $response->assertDontSee('invalid-feedback', false);
        $response->assertDontSee('is-invalid', false);
    }

    public function test_duplicate_login_error_messages_collapse_to_plain_text(): void
    {
        $response = $this->withSession([
            'errors' => [
                'default' => [
                    'format' => ':message',
                    'messages' => [
                        'email' => ['These credentials do not match our records.'],
                        'password' => ['These credentials do not match our records.'],
                    ],
                ],
            ],
        ])->get('/login');
        $html = $response->getContent();

        $response->assertOk();
        $this->assertIsString($html);
        $this->assertSame(1, substr_count($html, 'These credentials do not match our records.'));
        $response->assertDontSee('<ul', false);
        $response->assertDontSee('invalid-feedback', false);
        $response->assertDontSee('is-invalid', false);
    }
}
