<?php

namespace Tests\Feature\Oem;

use App\Models\User;
use App\Services\Notifications\OperationalAlertHooks;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAcplWebFormsTransport;
use App\Services\Oem\Startek\StartekDeviceActivationParser;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;
use Tests\Unit\Oem\Startek\AcplHtmlFixtures;

class StartekAcplPhase2Test extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableRequestForgeryProtection();
        $this->seed(RolePermissionSeeder::class);
        Cache::flush();
        app(StartekAcplWebFormsTransport::class)->resetSession();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_live_activate_returns_503_when_activation_flag_disabled(): void
    {
        $this->enableStartek(activationEnabled: false);
        $user = $this->financeAuthorizedUser();

        $this->actingAs($user)->postJson(route('oem.startek.activate'), [
            'serial_number' => 'M240353772',
            'invoice_reference' => 'INV-1001',
            'confirm' => true,
        ])->assertStatus(503)
            ->assertJsonPath('activation_enabled', false);
    }

    public function test_agent_cannot_activate_or_preview(): void
    {
        $this->enableStartek(activationEnabled: true);
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agent->givePermissionTo('orders.view');

        $this->actingAs($agent)->postJson(route('oem.startek.activate-preview'), [
            'serial_number' => 'M240353772',
        ])->assertForbidden();

        $this->actingAs($agent)->postJson(route('oem.startek.activate'), [
            'serial_number' => 'M240353772',
            'invoice_reference' => 'INV-1',
            'confirm' => true,
        ])->assertForbidden();
    }

    public function test_activate_preview_dry_run_posts_no_activation_form_and_blocks_blocked_devices(): void
    {
        $this->enableStartek(activationEnabled: false);
        $user = $this->financeAuthorizedUser();
        $activationPosts = 0;

        Http::fake(function (Request $request) use (&$activationPosts) {
            $url = $request->url();
            if (str_contains($url, 'OemDeviceActivation.aspx') && $request->method() === 'POST') {
                $activationPosts++;
            }
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::deviceInfoPage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::deviceSearchResultBlocked(), 200);
            }

            return Http::response('not found', 404);
        });

        $response = $this->actingAs($user)->postJson(route('oem.startek.activate-preview'), [
            'serial_number' => 'M240353772',
        ]);

        $response->assertOk()
            ->assertJsonPath('result.status', 'blocked')
            ->assertJsonPath('result.activation_allowed', false);
        $this->assertSame(0, $activationPosts);
    }

    public function test_already_activated_expired_device_is_directed_to_phase3_renewal(): void
    {
        Carbon::setTestNow('2026-12-14 12:00:00');
        try {
            $this->enableStartek(activationEnabled: true);
            $user = $this->financeAuthorizedUser();
            $activationPosts = 0;

            Http::fake(function (Request $request) use (&$activationPosts) {
                $url = $request->url();
                if (str_contains($url, 'OemDeviceActivation.aspx') && $request->method() === 'POST') {
                    $activationPosts++;
                }
                if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                    return Http::response(AcplHtmlFixtures::loginPage(), 200);
                }
                if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                    return Http::response(AcplHtmlFixtures::homePage(), 200);
                }
                if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'GET') {
                    return Http::response(AcplHtmlFixtures::deviceInfoPage(), 200);
                }
                if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'POST') {
                    return Http::response(AcplHtmlFixtures::deviceSearchResultPreviouslyActivatedExpired('M240402077'), 200);
                }

                return Http::response('not found', 404);
            });

            $preview = $this->actingAs($user)->postJson(route('oem.startek.activate-preview'), [
                'serial_number' => 'M240402077',
            ]);

            $preview->assertOk()
                ->assertJsonPath('result.status', 'renewal_required')
                ->assertJsonPath('result.activation_allowed', false)
                ->assertJsonPath('result.device.validity_date', '2026-11-26')
                ->assertJsonPath('result.device.warranty_date', '2025-11-09')
                ->assertJsonPath('result.device.device_code', 'uuid-already-activated');
            $this->assertStringContainsString('RD Service Renewal (Phase 3)', (string) $preview->json('result.message'));

            $this->actingAs($user)->postJson(route('oem.startek.activate'), [
                'serial_number' => 'M240402077',
                'invoice_reference' => 'INV-EXPIRED',
                'confirm' => true,
            ])->assertStatus(422)
                ->assertJsonPath('result.status', 'renewal_required')
                ->assertJsonPath('result.activation_allowed', false);

            $this->assertSame(0, $activationPosts);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_live_activate_records_audit_log_busts_wallet_cache_and_returns_oem_reference(): void
    {
        $this->enableStartek(activationEnabled: true);
        $user = $this->financeAuthorizedUser();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::deviceInfoPage('DEVICE_LOOKUP_VS'), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::deviceSearchResultInactive(), 200);
            }
            if (str_contains($url, 'OemDeviceActivation.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::activationStepOnePage(), 200);
            }
            if (str_contains($url, 'OemDeviceActivation.aspx') && $request->method() === 'POST') {
                $payload = $request->data();
                if (array_key_exists('btnFilter', $payload)) {
                    return Http::response(AcplHtmlFixtures::activationReviewStep(), 200);
                }

                return Http::response(AcplHtmlFixtures::activationSuccessResult(), 200);
            }

            return Http::response('not found', 404);
        });

        Cache::put(StartekAcplAdapterService::WALLET_CACHE_KEY, ['available_credit' => 99.0], now()->addHour());

        $response = $this->actingAs($user)->postJson(route('oem.startek.activate'), [
            'serial_number' => 'M240353772',
            'invoice_reference' => 'INV-2002',
            'confirm' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('result.status', 'success')
            ->assertJsonPath('result.oem_reference', 'ACPL-OEM-REF-778812');

        $this->assertNull(Cache::get(StartekAcplAdapterService::WALLET_CACHE_KEY));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'event' => 'startek.acpl.device_activation',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
        ]);
    }

    public function test_duplicate_activation_submission_is_blocked_by_cache_lock(): void
    {
        $this->enableStartek(activationEnabled: true);
        $user = $this->financeAuthorizedUser();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::deviceInfoPage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::deviceSearchResultInactive(), 200);
            }

            return Http::response('not found', 404);
        });

        Cache::lock('startek.acpl.activate.M240353772', 60)->get();

        $this->actingAs($user)->postJson(route('oem.startek.activate'), [
            'serial_number' => 'M240353772',
            'invoice_reference' => 'INV-LOCK',
            'confirm' => true,
        ])->assertStatus(409);
    }

    public function test_upstream_activation_failure_triggers_operational_alert_without_leaking_credentials(): void
    {
        $this->enableStartek(activationEnabled: true);
        $user = $this->financeAuthorizedUser();

        $hooks = Mockery::mock(OperationalAlertHooks::class);
        $hooks->shouldReceive('acplApiFailure')
            ->once()
            ->with('activate', Mockery::type('string'));
        $this->app->instance(OperationalAlertHooks::class, $hooks);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx')) {
                if ($request->method() === 'GET') {
                    return Http::response(AcplHtmlFixtures::deviceInfoPage(), 200);
                }

                return Http::response(AcplHtmlFixtures::deviceSearchResultInactive(), 200);
            }
            if (str_contains($url, 'OemDeviceActivation.aspx') && $request->method() === 'GET') {
                throw new \RuntimeException('upstream secret txtPassword=leak');
            }

            return Http::response('not found', 404);
        });

        $this->actingAs($user)->postJson(route('oem.startek.activate'), [
            'serial_number' => 'M240353772',
            'invoice_reference' => 'INV-FAIL',
            'confirm' => true,
        ])->assertStatus(502);

        $log = \DB::table('audit_logs')->where('event', 'startek.acpl.device_activation')->latest('id')->first();
        $this->assertNotNull($log);
        $payload = json_encode($log->new_values);
        $this->assertStringNotContainsString('txtPassword=leak', (string) $payload);
    }

    public function test_activation_parser_fixture_maps_success_message(): void
    {
        $parsed = (new StartekDeviceActivationParser)->parseActivationResponse(
            AcplHtmlFixtures::activationSuccessResult(),
            'M240353772',
        );

        $this->assertSame('success', $parsed->status);
        $this->assertSame('ACPL-OEM-REF-778812', $parsed->oemReference);
    }

    private function financeAuthorizedUser(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        Config::set('finance.company_totals_user_ids', [$user->id]);

        return $user;
    }

    private function enableStartek(bool $activationEnabled = false): void
    {
        Config::set([
            'startek.enabled' => true,
            'startek.activation_enabled' => $activationEnabled,
            'startek.base_url' => 'https://www.acpl.in.net',
            'startek.username' => 'oem-user',
            'startek.password' => 'oem-pass',
            'startek.timeout_seconds' => 5,
            'startek.wallet_cache_minutes' => 15,
        ]);

        $this->app->forgetInstance(StartekAcplWebFormsTransport::class);
        $this->app->forgetInstance(StartekAcplAdapterService::class);
    }
}
