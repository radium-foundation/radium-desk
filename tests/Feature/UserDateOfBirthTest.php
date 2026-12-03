<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserDateOfBirthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->withoutVite();
    }

    public function test_admin_can_save_and_clear_an_optional_date_of_birth(): void
    {
        $admin = $this->admin();
        $target = $this->agent('dob-agent@test.com');

        $this->actingAs($admin)->put(route('users.update', $target), $this->payload($target, [
            'date_of_birth' => '1992-04-15',
        ]))
            ->assertRedirect(route('users.edit', $target))
            ->assertSessionHas('status', 'user-updated');

        $this->assertSame('1992-04-15', $target->fresh()->date_of_birth?->toDateString());
        $this->assertArrayNotHasKey('date_of_birth', $target->fresh()->toArray());

        $this->actingAs($admin)->get(route('users.edit', $target))
            ->assertOk()
            ->assertSee('Date of Birth')
            ->assertSee('value="1992-04-15"', false);

        $this->actingAs($admin)->put(route('users.update', $target), $this->payload($target, [
            'date_of_birth' => '',
        ]))->assertSessionHas('status', 'user-updated');

        $this->assertNull($target->fresh()->date_of_birth);
    }

    public function test_invalid_date_is_rejected_and_an_agent_cannot_edit_it(): void
    {
        $admin = $this->admin();
        $agent = $this->agent('blocked-agent@test.com');
        $target = $this->agent('other-agent@test.com');
        $target->forceFill(['date_of_birth' => '1990-01-02'])->save();

        $this->actingAs($admin)->put(route('users.update', $target), $this->payload($target, [
            'date_of_birth' => '2026-02-31',
        ]))->assertSessionHasErrors('date_of_birth');

        $this->assertSame('1990-01-02', $target->fresh()->date_of_birth?->toDateString());

        $this->actingAs($agent)->put(route('users.update', $target), $this->payload($target, [
            'date_of_birth' => '1991-01-01',
        ]))->assertForbidden();

        $this->assertSame('1990-01-02', $target->fresh()->date_of_birth?->toDateString());
    }

    public function test_profile_and_customer_profile_update_do_not_expose_or_save_date_of_birth(): void
    {
        $agent = $this->agent('profile-agent@test.com');
        $agent->forceFill(['date_of_birth' => '1988-08-08'])->save();

        $this->actingAs($agent)->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('name="date_of_birth"', false);

        $this->actingAs($agent)->patch(route('profile.update'), [
            'name' => $agent->name,
            'email' => $agent->email,
            'date_of_birth' => '1970-01-01',
        ])->assertRedirect(route('profile.edit'));

        $this->assertSame('1988-08-08', $agent->fresh()->date_of_birth?->toDateString());
    }

    private function admin(): User
    {
        $user = User::factory()->create([
            'email' => 'desk-admin@test.com',
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user;
    }

    private function agent(string $email): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'roles' => [RolePermissionSeeder::ROLE_AGENT],
            'is_active' => '1',
        ], $overrides);
    }
}
