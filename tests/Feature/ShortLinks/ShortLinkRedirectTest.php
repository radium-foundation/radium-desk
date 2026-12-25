<?php

namespace Tests\Feature\ShortLinks;

use App\Models\ShortLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShortLinkRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_short_domain_root_redirects_to_storefront(): void
    {
        $this->get('http://ra8.in/')
            ->assertRedirect('https://radiumbox.com')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_active_slug_redirects_and_increments_clicks(): void
    {
        $link = ShortLink::query()->create([
            'slug' => 'mumbai',
            'target_url' => 'https://radiumbox.com/mumbai',
            'target_url_hash' => hash('sha256', 'https://radiumbox.com/mumbai'),
            'is_static' => true,
            'is_active' => true,
            'click_count' => 4,
        ]);

        $this->get('http://ra8.in/mumbai')
            ->assertRedirect('https://radiumbox.com/mumbai')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(5, $link->fresh()->click_count);
        $this->assertNotNull($link->fresh()->last_clicked_at);
    }

    public function test_case_insensitive_slug_fallback_works(): void
    {
        ShortLink::query()->create([
            'slug' => 'Delhi',
            'target_url' => 'https://radiumbox.com/delhi',
            'target_url_hash' => hash('sha256', 'https://radiumbox.com/delhi'),
            'is_active' => true,
        ]);

        $this->get('http://ra8.in/delhi')
            ->assertRedirect('https://radiumbox.com/delhi');
    }

    public function test_inactive_expired_and_unknown_slugs_return_404(): void
    {
        ShortLink::query()->create([
            'slug' => 'inactive',
            'target_url' => 'https://radiumbox.com/inactive',
            'target_url_hash' => hash('sha256', 'https://radiumbox.com/inactive'),
            'is_active' => false,
        ]);
        ShortLink::query()->create([
            'slug' => 'expired',
            'target_url' => 'https://radiumbox.com/expired',
            'target_url_hash' => hash('sha256', 'https://radiumbox.com/expired'),
            'is_active' => true,
            'expires_at' => now()->subMinute(),
        ]);

        $this->get('http://ra8.in/inactive')->assertNotFound();
        $this->get('http://ra8.in/expired')->assertNotFound();
        $this->get('http://ra8.in/missing')->assertNotFound();
    }

    public function test_desk_login_and_admin_are_not_exposed_on_the_short_domain(): void
    {
        $this->get('http://ra8.in/login')->assertNotFound();
        $this->get('http://ra8.in/dashboard')->assertNotFound();
        $this->get('http://ra8.in/admin/system-settings')->assertNotFound();
        $this->get('http://ra8.in/short-links')->assertNotFound();
    }

    public function test_regular_desk_host_routes_remain_intact(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/login')->assertOk();
        $this->get('/dashboard')->assertRedirect('/login');
    }
}
