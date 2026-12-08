<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ChangelogService;
use App\Services\Release\ReleaseManifestStore;
use App\Services\VersionService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class PlatformIdentityTest extends TestCase
{
    use RefreshDatabase;

    private string $manifestPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        $this->manifestPath = storage_path('framework/testing/platform-release-'.uniqid('', true).'.json');
        config([
            'app.release_manifest' => $this->manifestPath,
            'app.version' => null,
            'app.release_date' => null,
            'app.name' => 'Radium Desk',
        ]);

        (new ReleaseManifestStore)->write([
            'version' => '4.0.0',
            'tag' => 'v4.0.0',
            'build' => 'abc1234',
            'deployed_at' => '2026-07-26T00:00:00+00:00',
            'release_date' => '2026-07-26',
        ]);

        Process::fake([
            '*' => Process::result(output: "abc1234\n"),
        ]);

        $this->app->forgetInstance(VersionService::class);
    }

    protected function tearDown(): void
    {
        if (is_file($this->manifestPath)) {
            unlink($this->manifestPath);
        }

        parent::tearDown();
    }

    public function test_authenticated_layout_renders_version_footer(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(app(VersionService::class)->applicationLabel(), false);
        $response->assertSee('Build abc1234', false);
        $response->assertSee('data-bs-target="#whatsNewModal"', false);
        $response->assertSee('data-short-version="'.app(VersionService::class)->shortVersionLabel().'"', false);
    }

    public function test_layout_includes_favicon_link(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('<link rel="icon"', false);
        $response->assertSee('brand/favicon.ico', false);
    }

    public function test_authenticated_sidebar_uses_brand_icon(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('brand/icon.svg', false)
            ->assertSee('brand-mark-icon', false)
            ->assertSee('brand-mark-logo', false);
    }

    public function test_sidebar_brand_links_to_dashboard_and_version_footer_is_a_single_line(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $versionService = app(VersionService::class);
        $applicationLabel = $versionService->applicationLabel();
        $shortVersionLabel = $versionService->shortVersionLabel();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertMatchesRegularExpression(
            '/<a[^>]*href="'.preg_quote(route('dashboard'), '/').'"[^>]*class="app-sidebar-brand-link"[^>]*aria-label="Go to Dashboard"[^>]*title="Go to Dashboard"[^>]*>[\s\S]*brand-mark-logo[\s\S]*brand-mark-icon[\s\S]*<\/a>/',
            $html,
        );

        $footerStart = strpos($html, '<div class="app-version-footer');
        $footerEnd = strpos($html, '</div>', $footerStart);
        $this->assertNotFalse($footerStart);
        $this->assertNotFalse($footerEnd);
        $footer = substr($html, $footerStart, $footerEnd - $footerStart + strlen('</div>'));

        $this->assertSame(1, substr_count($footer, $applicationLabel));
        $this->assertStringNotContainsString('app-version-footer__version-tag', $footer);
        $this->assertStringNotContainsString('app-version-footer__build', $footer);
        $this->assertStringNotContainsString('Build ', $footer);
        $this->assertSame(2, substr_count($footer, 'app-version-footer__status-dot'));
        $this->assertStringContainsString(
            '<span class="app-version-footer__short" aria-hidden="true">'.$shortVersionLabel.'</span>',
            $footer,
        );

        $this->assertSame(1, preg_match(
            '/<span class="app-version-footer__expanded-block">([\s\S]*?)<\/span>\s*<\/span>\s*<\/span>/',
            $footer,
            $expanded,
        ));
        $expandedFooter = $expanded[1];
        $this->assertStringContainsString($applicationLabel, $expandedFooter);
        $this->assertSame(1, substr_count($expandedFooter, $shortVersionLabel));
        $this->assertStringContainsString('app-version-footer__status-dot', $expandedFooter);
        $this->assertStringNotContainsString('Build ', $expandedFooter);
        $this->assertStringNotContainsString('app-version-footer__version-tag', $expandedFooter);

        $this->assertMatchesRegularExpression(
            '/id="whatsNewModal"[\s\S]*'.preg_quote($applicationLabel, '/').'[\s\S]*Build abc1234[\s\S]*View full changelog/',
            $html,
        );
    }

    public function test_layout_includes_robots_meta_tag(): void
    {
        $loginResponse = $this->get(route('login'));
        $loginResponse->assertOk();
        $loginResponse->assertSee('<meta name="robots" content="noindex,nofollow">', false);

        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $dashboardResponse = $this->actingAs($user)->get(route('dashboard'));
        $dashboardResponse->assertOk();
        $dashboardResponse->assertSee('<meta name="robots" content="noindex,nofollow">', false);
    }

    public function test_login_page_uses_radium_desk_branding(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk();
        $response->assertSee('brand/logo.png', false);
        $response->assertDontSee('brand/icon.svg', false);
        $response->assertSee('guest-brand-logo', false);
        $response->assertSee('Internal Operations Portal', false);
        $response->assertDontSee('<h1 class="h4 fw-bold text-primary mb-1">', false);
        $response->assertDontSee('app-sidebar-brand-link', false);
        $response->assertDontSee('Go to Dashboard', false);
    }

    public function test_login_page_does_not_expose_release_metadata(): void
    {
        $versionService = app(VersionService::class);
        $changelogService = app(ChangelogService::class);
        $changelogEntries = $changelogService->currentReleaseEntries();

        $response = $this->get(route('login'));

        $response->assertOk();
        $response->assertDontSee('id="whatsNewModal"', false);
        $response->assertDontSee("What's New", false);
        $response->assertDontSee('data-bs-target="#whatsNewModal"', false);
        $response->assertDontSee('app-version-footer', false);
        $response->assertDontSee($versionService->applicationLabel(), false);
        $response->assertDontSee('Build abc1234', false);
        $response->assertDontSee(route('changelog.index'), false);

        if ($changelogEntries !== []) {
            $response->assertDontSee($changelogEntries[0]['title'], false);
        }
    }

    public function test_changelog_page_redirects_guests_to_login(): void
    {
        $response = $this->get(route('changelog.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_changelog_page_is_accessible_and_renders_entries(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $response = $this->actingAs($user)->get(route('changelog.index'));

        $response->assertOk();
        $response->assertSee(app(VersionService::class)->applicationLabel(), false);
        $response->assertSee('Build abc1234', false);
        $response->assertSee('P09 Workforce Platform Update', false);
        $response->assertSee('Version:', false);
        $response->assertSee('4.0.0', false);
        $response->assertSee('Release date:', false);
        $response->assertSee('2026-07-26', false);
        $response->assertSee('Environment:', false);
        $response->assertSee('Git commit:', false);
        $response->assertSee('Workforce availability intelligence', false);
        $response->assertSee('IVR foundation improvements', false);
    }

    public function test_changelog_service_reads_source_file(): void
    {
        $service = app(ChangelogService::class);
        $entries = $service->currentReleaseEntries();

        $this->assertNotEmpty($entries);
        $this->assertSame('P09 Workforce Platform Update', $entries[0]['title']);
        $this->assertSame(app(VersionService::class)->version(), $entries[0]['version']);
        $this->assertContains('Better assignment accuracy', $entries[0]['items']);
        $this->assertTrue($entries[0]['is_current']);
    }

    public function test_changelog_page_shows_empty_state_when_release_notes_missing(): void
    {
        (new ReleaseManifestStore)->write([
            'version' => '99.99.98',
            'tag' => 'v99.99.98',
            'build' => '6b1b3f7',
            'deployed_at' => '2026-07-28T00:00:00+00:00',
            'release_date' => '2026-07-26',
        ]);

        $this->app->forgetInstance(VersionService::class);

        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $response = $this->actingAs($user)->get(route('changelog.index'));

        $response->assertOk();
        $response->assertSee('Release notes for v99.99.98 are not available.', false);
        $response->assertDontSee('Workforce availability intelligence', false);
    }

    public function test_robots_txt_disallows_all_crawling(): void
    {
        $contents = (string) file_get_contents(public_path('robots.txt'));

        $this->assertStringContainsString('Disallow: /', $contents);
    }
}
