<?php

namespace Tests\Feature\Oem;

use App\Models\Order;
use App\Models\User;
use App\Services\DashboardOemHandoff\OemHandoffResultValidator;
use App\Services\DashboardOemHandoff\OemHandoffSubscriptionExpiryExtractor;
use App\Services\DashboardOemHandoff\StartekHandoffResultValidator;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAcplWebFormsTransport;
use App\Services\Oem\Startek\StartekDeviceInformationParser;
use App\Services\Oem\Startek\StartekLogRedactor;
use App\Services\Oem\Startek\StartekViewStateFormBuilder;
use App\Support\Oem\OemWarrantyCheckVendor;
use App\Support\Oem\OemWarrantyCheckVendorResolver;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\Unit\Oem\Startek\AcplHtmlFixtures;
use Tests\TestCase;

class StartekAcplPhase1Test extends TestCase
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

    public function test_login_viewstate_extraction_and_single_relogin_on_session_expiry(): void
    {
        $this->enableStartek();
        $deviceCalls = 0;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$deviceCalls) {
            $url = $request->url();
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'GET') {
                $deviceCalls++;
                if ($deviceCalls === 1) {
                    return Http::response(AcplHtmlFixtures::loginPage('RELOGIN_VS'), 200);
                }

                return Http::response(AcplHtmlFixtures::deviceInfoPage('DEVICE_VS_2'), 200);
            }
            if (str_contains($url, 'OemDeviceInformation.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::deviceSearchResult(), 200, ['Content-Type' => 'text/html']);
            }

            return Http::response('not found', 404);
        });

        $device = app(StartekAcplAdapterService::class)->lookupDevice('M240353772');
        $this->assertSame('2028-01-27', $device->validityDate);
        $this->assertGreaterThanOrEqual(2, $deviceCalls);
    }

    public function test_single_device_lookup_parses_typo_firmware_and_dd_mm_yyyy_dates(): void
    {
        $html = AcplHtmlFixtures::deviceSearchResult('M240353772');
        $parser = new StartekDeviceInformationParser;
        $device = $parser->parseSingleSearchHtml($html, 'M240353772');

        $this->assertSame('V2.07', $device->firmware);
        $this->assertSame('2028-01-27', $device->validityDate);
        $this->assertSame('2026-01-04', $device->warrantyDate);
        $this->assertFalse($device->isBlocked);
    }

    public function test_bulk_csv_export_parses_multiple_serial_rows(): void
    {
        $csv = <<<CSV
Serial Number,Device Code,Device Firmware,Validity,Warranty,Block Status,Last Registration
M2400000001,uuid-1,V1.00,01-02-2027,03-03-2026,NO ,2026-01-01 10:00:00
M2400000002,uuid-2,V1.01,04-05-2028,06-07-2027,YES ,2026-02-02 11:00:00

CSV;

        $rows = (new StartekDeviceInformationParser)->parseCsv($csv);
        $this->assertCount(2, $rows);
        $this->assertTrue($rows[1]->isBlocked);
        $this->assertSame('2027-02-01', $rows[0]->validityDate);
    }

    public function test_wallet_summary_parses_caches_and_force_refresh(): void
    {
        $this->enableStartek();
        $walletGets = 0;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$walletGets) {
            $url = $request->url();
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'GET') {
                $walletGets++;

                return Http::response(AcplHtmlFixtures::subscriptionWalletPage(), 200);
            }

            return Http::response('not found', 404);
        });

        $adapter = app(StartekAcplAdapterService::class);
        $first = $adapter->getWalletSummary();
        $second = $adapter->getWalletSummary();
        $adapter->getWalletSummary(forceRefresh: true);

        $this->assertSame(36830.80, $first->availableCredit);
        $this->assertTrue($second->fromCache);
        $this->assertSame(2, $walletGets);
    }

    public function test_renewal_quote_flow_omits_txt_srno_list_on_summary_post(): void
    {
        $this->enableStartek();
        $summaryPosts = [];

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$summaryPosts) {
            $url = $request->url();
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::subscriptionWalletPage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'POST') {
                $payload = $request->data();
                if (array_key_exists('btnFilter', $payload)) {
                    return Http::response(AcplHtmlFixtures::subscriptionFilterStep(), 200);
                }
                if (array_key_exists('btnNextSummary', $payload)) {
                    $summaryPosts[] = $payload;

                    return Http::response(AcplHtmlFixtures::subscriptionSummaryStep(), 200);
                }
            }

            return Http::response('missing', 404);
        });

        $quote = app(StartekAcplAdapterService::class)->previewRenewalQuote(['M240353772'], '1Y');
        $this->assertCount(1, $summaryPosts);
        $this->assertArrayNotHasKey('txtSrnoList', $summaryPosts[0]);
        $this->assertSame('1Y', $summaryPosts[0]['subscription'] ?? null);
        $this->assertSame(200.60, $quote->totalPayable);
    }

    public function test_read_only_guard_blocks_forbidden_buttons_without_http(): void
    {
        Http::fake();

        $transport = app(StartekAcplWebFormsTransport::class);
        try {
            $transport->postForm('/AcplPurchase/OemDeviceActivation.aspx', [
                '__VIEWSTATE' => 'x',
                '__VIEWSTATEGENERATOR' => 'g',
                '__EVENTVALIDATION' => 'e',
                'btnActivate' => 'Activate valid devices',
            ]);
            $this->fail('Expected LogicException was not thrown.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('btnActivate', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_log_redactor_strips_sensitive_values(): void
    {
        $redacted = StartekLogRedactor::redactString(
            'name="__VIEWSTATE" value="SECRET" ASP.NET_SessionId=abc txtUsername=demo lblUserID=PHILTECHNO Account number</dt><dd>000351000185</dd>'
        );

        $this->assertStringNotContainsString('SECRET', $redacted);
        $this->assertStringNotContainsString('abc', $redacted);
        $this->assertStringNotContainsString('PHILTECHNO', $redacted);
        $this->assertStringNotContainsString('000351000185', $redacted);
    }

    public function test_oem_resolver_and_handoff_extractors_support_startek_without_breaking_existing_vendors(): void
    {
        $resolver = new OemWarrantyCheckVendorResolver;
        $order = new Order(['device_model' => 'FM 220U']);
        $this->assertSame(OemWarrantyCheckVendor::Startek, $resolver->resolveForOrder($order));

        $validator = new OemHandoffResultValidator(
            app(\App\Services\DashboardOemHandoff\MantraHandoffResultValidator::class),
            app(\App\Services\DashboardOemHandoff\MorphoHandoffResultValidator::class),
            new StartekHandoffResultValidator,
        );

        $draft = $validator->validateDraft('startek', 'M240353772', [
            'outcome' => 'found',
            'fields' => [
                'serial_number' => 'M240353772',
                'validity_date' => '2028-01-27',
                'warranty_date' => '2026-01-04',
                'is_blocked' => false,
            ],
        ]);

        $this->assertSame('startek', $draft['oem']);
        $this->assertSame('2028-01-27', app(OemHandoffSubscriptionExpiryExtractor::class)->extract('startek', $draft));
    }

    public function test_privacy_gate_on_wallet_and_quote_preview_routes(): void
    {
        $this->enableStartek();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::subscriptionWalletPage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'POST') {
                $payload = $request->data();
                if (array_key_exists('btnFilter', $payload)) {
                    return Http::response(AcplHtmlFixtures::subscriptionFilterStep(), 200);
                }

                return Http::response(AcplHtmlFixtures::subscriptionSummaryStep(), 200);
            }

            return Http::response('ok', 200);
        });

        $allowed = User::factory()->create(['is_active' => true]);
        Config::set('finance.company_totals_user_ids', [$allowed->id]);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agent->givePermissionTo('orders.view');

        $this->actingAs($allowed)->getJson(route('oem.startek.wallet'))->assertOk()->assertJsonPath('enabled', true);
        $this->actingAs($allowed)->postJson(route('oem.startek.quote-preview'), [
            'serials' => ['M240353772'],
            'plan' => '1Y',
        ])->assertOk();

        $this->actingAs($admin)->get(route('oem.startek.wallet'))->assertForbidden();
        $this->actingAs($agent)->get(route('oem.startek.wallet'))->assertForbidden();
        $this->actingAs($agent)->postJson(route('oem.startek.quote-preview'), ['serials' => ['M240353772']])->assertForbidden();
    }

    public function test_lookup_route_returns_disabled_payload_when_integration_off(): void
    {
        Config::set('startek.enabled', false);
        $staff = User::factory()->create(['is_active' => true]);
        $staff->givePermissionTo('orders.view');

        $this->actingAs($staff)
            ->postJson(route('oem.startek.lookup'), ['serial_number' => 'M240353772'])
            ->assertStatus(503)
            ->assertJsonPath('enabled', false);
    }

    private function enableStartek(): void
    {
        Config::set([
            'startek.enabled' => true,
            'startek.base_url' => 'https://www.acpl.in.net',
            'startek.username' => 'oem-user',
            'startek.password' => 'oem-pass',
            'startek.timeout_seconds' => 5,
            'startek.wallet_cache_minutes' => 15,
        ]);

        $this->app->forgetInstance(StartekAcplWebFormsTransport::class);
        $this->app->forgetInstance(StartekAcplAdapterService::class);
    }

    public function test_view_state_builder_extracts_core_hidden_fields(): void
    {
        $fields = (new StartekViewStateFormBuilder)->extractHiddenFields(AcplHtmlFixtures::deviceInfoPage());

        $this->assertSame('DEVICE_VS', $fields['__VIEWSTATE']);
        $this->assertSame('EV_DEVICE_VS', $fields['__EVENTVALIDATION']);
    }
}