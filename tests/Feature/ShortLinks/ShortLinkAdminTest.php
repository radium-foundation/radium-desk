<?php

namespace Tests\Feature\ShortLinks;

use App\Models\ShortLink;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShortLinkAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_create_list_edit_toggle_and_search_short_links(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($admin)
            ->get(route('short-links.index'))
            ->assertOk()
            ->assertSee('Short Links', false);

        $this->actingAs($admin)
            ->post(route('short-links.store'), [
                'slug' => 'mumbai',
                'target_url' => 'https://radiumbox.com/mumbai',
                'title' => 'Mumbai store',
                'is_active' => '1',
            ])
            ->assertRedirect(route('short-links.index'));

        $link = ShortLink::query()->where('slug', 'mumbai')->first();
        $this->assertNotNull($link);

        $this->actingAs($admin)
            ->get(route('short-links.index', ['q' => 'mumbai']))
            ->assertOk()
            ->assertSee('https://ra8.in/mumbai', false)
            ->assertSee('Mumbai store', false);

        $this->actingAs($admin)
            ->put(route('short-links.update', $link), [
                'slug' => 'mumbai',
                'target_url' => 'https://radiumbox.com/stores/mumbai',
                'title' => 'Mumbai updated',
                'is_active' => '1',
            ])
            ->assertRedirect(route('short-links.index'));

        $this->assertSame('https://radiumbox.com/stores/mumbai', $link->fresh()->target_url);

        $this->actingAs($admin)
            ->patch(route('short-links.toggle', $link))
            ->assertRedirect(route('short-links.index'));

        $this->assertFalse($link->fresh()->is_active);
    }

    public function test_agent_cannot_manage_short_links(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->get(route('short-links.index'))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('short-links.index'))->assertRedirect('/login');
    }
}
