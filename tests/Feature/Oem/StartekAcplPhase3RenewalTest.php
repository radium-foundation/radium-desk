<?php

namespace Tests\Feature\Oem;

use App\Models\User;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAcplWebFormsTransport;
use App\Services\Oem\Startek\StartekSubscriptionExtensionParser;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;
use Tests\Unit\Oem\Startek\AcplHtmlFixtures;

class StartekAcplPhase3RenewalTest extends TestCase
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

    public function test_btn_confirm_stays_blocked_and_live_renew_returns_503_while_dark(): void
    {
        $this->enableStartek(renewalEnabled: false);
        Http::fake();

        $transport = app(StartekAcplWebFormsTransport::class);
        try {
            $transport->postForm('/AcplPurchase/OemSubscriptionExtension.aspx', [
                '__VIEWSTATE' => 'x',
                '__VIEWSTATEGENERATOR' => 'g',
                '__EVENTVALIDATION' => 'e',
                'btnConfirm' => 'Confirm renewal',
            ]);
            $this->fail('Expected LogicException was not thrown.');
        } catch (LogicException $exception) {
            $this->assertSame(
                'Forbidden ACPL submit button "btnConfirm" was blocked by read-only guard.',
                $exception->getMessage(),
            );
        }

        Http::assertNothingSent();

        $user = $this->financeAuthorizedUser();
        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'preview_token' => 'preview-token-disabled',
            'order_reference' => 'RDS11760',
            'confirm' => true,
        ])->assertStatus(503)
            ->assertJsonPath('renewal_enabled', false)
            ->assertJsonPath('message', 'Startek ACPL RD service renewal is disabled.');

        Http::assertNothingSent();
    }

    public function test_renew_preview_is_read_only_while_dark_and_returns_a_preview_token(): void
    {
        $this->enableStartek(renewalEnabled: false);
        $user = $this->financeAuthorizedUser();
        $state = [];
        $this->fakeRenewalPortal($state);

        $response = $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
        ]);

        $response->assertOk()
            ->assertJsonPath('renewal_enabled', false)
            ->assertJsonPath('result.status', 'preview')
            ->assertJsonPath('result.dry_run', true)
            ->assertJsonPath('result.renewal_allowed', true)
            ->assertJsonPath('result.serial', 'M240402077')
            ->assertJsonPath('result.plan', '1Y')
            ->assertJsonPath('result.previous_validity_date', '2026-11-26')
            ->assertJsonPath('result.quote.self_count', 0)
            ->assertJsonPath('result.quote.other_count', 1);

        $this->assertEqualsWithDelta(200.60, $response->json('result.total_payable'), 0.001);
        $this->assertEqualsWithDelta(36830.80, $response->json('result.wallet_before'), 0.001);
        $this->assertEqualsWithDelta(36630.20, $response->json('result.wallet_after'), 0.001);
        $this->assertNotEmpty($response->json('result.preview_token'));
        $this->assertSame(0, $state['confirm_posts']);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'event' => 'startek_acpl.renewal.preview',
        ]);
    }

    public function test_blocked_serial_or_insufficient_wallet_does_not_issue_a_preview_token(): void
    {
        $this->enableStartek(renewalEnabled: false);
        $user = $this->financeAuthorizedUser();

        $blocked = [];
        $this->fakeRenewalPortal($blocked, [
            'device' => AcplHtmlFixtures::deviceSearchResultBlocked('M240402077'),
        ]);
        $blockedResponse = $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
        ]);
        $blockedResponse->assertOk()
            ->assertJsonPath('result.renewal_allowed', false)
            ->assertJsonPath('result.preview_token', null)
            ->assertJsonPath('result.status', 'ineligible')
            ->assertJsonPath('result.message', 'Device is blocked on ACPL and cannot be renewed.');
        $this->assertSame(0, $blocked['confirm_posts']);

        $poor = [];
        $this->fakeRenewalPortal($poor, [
            'credit' => '10.00',
        ]);
        app(StartekAcplWebFormsTransport::class)->resetSession();
        $poorResponse = $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
        ]);
        $poorResponse->assertOk()
            ->assertJsonPath('result.renewal_allowed', false)
            ->assertJsonPath('result.preview_token', null)
            ->assertJsonPath('result.status', 'ineligible')
            ->assertJsonPath('result.message', 'Insufficient ACPL wallet balance.');
        $this->assertSame(0, $poor['confirm_posts']);

        $ineligible = [];
        $this->fakeRenewalPortal($ineligible, [
            'self_count' => 0,
            'other_count' => 0,
            'summary_totals' => ['0.00'],
        ]);
        app(StartekAcplWebFormsTransport::class)->resetSession();
        $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
        ])->assertOk()
            ->assertJsonPath('result.renewal_allowed', false)
            ->assertJsonPath('result.preview_token', null)
            ->assertJsonPath('result.message', 'Serial not eligible for selected renewal plan on ACPL.');
        $this->assertSame(0, $ineligible['confirm_posts']);
    }

    public function test_live_renewal_confirms_exact_button_busts_wallet_cache_and_returns_new_validity(): void
    {
        $this->enableStartek(renewalEnabled: true);
        $user = $this->financeAuthorizedUser();
        $state = [];
        $this->fakeRenewalPortal($state, [
            'confirm_value' => 'Confirm renewal',
        ]);

        $preview = $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'm240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
        ])->assertOk();
        $token = (string) $preview->json('result.preview_token');
        $this->assertNotSame('', $token);
        $this->assertSame(0, $state['confirm_posts']);

        Cache::put(StartekAcplAdapterService::WALLET_CACHE_KEY, ['available_credit' => 99.0], now()->addHour());

        $response = $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
            'preview_token' => $token,
            'confirm' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('result.status', 'renewed')
            ->assertJsonPath('result.dry_run', false)
            ->assertJsonPath('result.oem_reference', 'ACPL-REN-99001')
            ->assertJsonPath('result.previous_validity_date', '2026-11-26')
            ->assertJsonPath('result.new_validity_date', '2027-11-26');

        $this->assertSame(1, $state['confirm_posts']);
        $this->assertSame(['Confirm renewal'], $state['confirm_values']);
        $this->assertNull(Cache::get(StartekAcplAdapterService::WALLET_CACHE_KEY));

        $log = \DB::table('audit_logs')->where('event', 'startek_acpl.renewal.succeeded')->first();
        $this->assertNotNull($log);
        $payload = json_decode((string) $log->new_values, true);
        $this->assertSame($user->id, $payload['actor_id']);
        $this->assertSame('M240402077', $payload['serial']);
        $this->assertSame('1Y', $payload['plan']);
        $this->assertSame('RDS11760', $payload['order_reference']);
        $this->assertSame('2026-11-26', $payload['previous_validity_date']);
        $this->assertSame('2027-11-26', $payload['new_validity_date']);
        $this->assertSame('ACPL-REN-99001', $payload['oem_reference']);
        $this->assertEqualsWithDelta(200.60, $payload['total_payable'], 0.001);
        $this->assertStringNotContainsString($token, (string) $log->new_values);
    }

    public function test_price_drift_single_use_token_and_in_progress_lock(): void
    {
        $this->enableStartek(renewalEnabled: true);
        $user = $this->financeAuthorizedUser();

        $drift = [];
        $this->fakeRenewalPortal($drift, [
            'summary_totals' => ['200.60', '200.60', '210.00'],
            'confirm_value' => 'Confirm renewal',
        ]);
        $driftPreview = $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
        ])->assertOk();
        $driftToken = (string) $driftPreview->json('result.preview_token');

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
            'preview_token' => $driftToken,
            'confirm' => true,
        ])->assertStatus(422)
            ->assertJsonPath('result.status', 'failed')
            ->assertJsonPath('result.renewal_allowed', false);
        $this->assertSame(0, $drift['confirm_posts']);
        $this->assertStringContainsString('Confirm was not submitted', (string) \DB::table('audit_logs')->where('event', 'startek_acpl.renewal.failed')->value('new_values'));

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
            'preview_token' => $driftToken,
            'confirm' => true,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Preview token is invalid or expired.');
        $this->assertSame(0, $drift['confirm_posts']);

        $live = [];
        $this->fakeRenewalPortal($live, [
            'confirm_value' => 'Confirm renewal',
        ]);
        app(StartekAcplWebFormsTransport::class)->resetSession();
        $token = (string) $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
        ])->json('result.preview_token');

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
            'preview_token' => $token,
            'confirm' => true,
        ])->assertOk()
            ->assertJsonPath('result.new_validity_date', '2027-11-26');
        $this->assertSame(1, $live['confirm_posts']);

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
            'preview_token' => $token,
            'confirm' => true,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Preview token is invalid or expired.');
        $this->assertSame(1, $live['confirm_posts']);

        $locked = [];
        $this->fakeRenewalPortal($locked);
        app(StartekAcplWebFormsTransport::class)->resetSession();
        $lockedToken = (string) $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
        ])->json('result.preview_token');
        $this->assertTrue(Cache::lock('startek.acpl.renew.M240402077', 90)->get());

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'preview_token' => $lockedToken,
            'confirm' => true,
        ])->assertStatus(409);
        $this->assertSame(0, $locked['confirm_posts']);
    }

    public function test_missing_confirm_button_fails_without_posting_confirm(): void
    {
        $this->enableStartek(renewalEnabled: true);
        $user = $this->financeAuthorizedUser();
        $state = [];
        $this->fakeRenewalPortal($state, [
            'include_confirm' => false,
        ]);

        $token = (string) $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
        ])->json('result.preview_token');

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'preview_token' => $token,
            'confirm' => true,
        ])->assertStatus(422)
            ->assertJsonPath('result.status', 'failed')
            ->assertJsonPath('result.message', 'ACPL summary did not include a confirm button. Renewal was not submitted.');

        $this->assertSame(0, $state['confirm_posts']);
    }

    public function test_agent_cannot_preview_or_renew(): void
    {
        $this->enableStartek(renewalEnabled: true);
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agent->givePermissionTo('orders.view');

        $this->actingAs($agent)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
        ])->assertForbidden();

        $this->actingAs($agent)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240402077',
            'plan' => '1Y',
            'preview_token' => 'token',
            'confirm' => true,
        ])->assertForbidden();
    }

    public function test_parser_reads_confirm_value_and_renewal_reference(): void
    {
        $parser = new StartekSubscriptionExtensionParser;
        $button = $parser->extractConfirmButton(
            AcplHtmlFixtures::subscriptionSummaryStep(confirmValue: 'Pay from wallet'),
        );
        $this->assertSame([
            'name' => 'btnConfirm',
            'value' => 'Pay from wallet',
        ], $button);
        $this->assertNull($parser->extractConfirmButton(AcplHtmlFixtures::subscriptionSummaryStep()));

        $parsed = $parser->parseRenewalResponse(
            AcplHtmlFixtures::renewalSuccessResult('M240402077'),
            'M240402077',
            '1Y',
        );
        $this->assertSame('renewed', $parsed['status']);
        $this->assertSame('ACPL-REN-99001', $parsed['oem_reference']);
        $this->assertSame('2027-11-26', $parsed['new_validity_date']);

        $leaky = $parser->parseRenewalResponse(
            '<p>Renewal failed. txtPassword=secret ASP.NET_SessionId=abc</p>',
            'M240402077',
            '1Y',
        );
        $this->assertSame('failed', $leaky['status']);
        $this->assertStringNotContainsString('secret', $leaky['message']);
        $this->assertStringNotContainsString('abc', $leaky['message']);

        $live = $parser->parseRenewalResponse(AcplHtmlFixtures::renewalShowMessageWithUnloadPolyfill(), 'M240303437', '1Y');
        $this->assertSame('renewed', $live['status']);
        $this->assertSame('1787703', $live['oem_reference']);
        $this->assertSame('SUBSCRIPTION DONE SUCCESSFULLY. REFRENCE NO : 1787703.', $live['message']);
        $this->assertStringNotContainsString('unload', $live['message']);
        $this->assertStringNotContainsString('console.error', $live['message']);
        $this->assertStringNotContainsString('<script', strtolower($live['message']));
    }

    public function test_showmessage_success_survives_unload_script_and_lookup_extends_validity(): void
    {
        $this->enableStartek(renewalEnabled: true);
        $user = $this->financeAuthorizedUser();
        $state = [];
        $this->fakeRenewalPortal($state, [
            'renewal_result' => AcplHtmlFixtures::renewalShowMessageWithUnloadPolyfill(),
        ]);

        $token = (string) $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240303437',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
        ])->assertOk()->json('result.preview_token');

        $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240303437',
            'plan' => '1Y',
            'order_reference' => 'RDS11760',
            'preview_token' => $token,
            'confirm' => true,
        ])->assertOk()
            ->assertJsonPath('result.status', 'renewed')
            ->assertJsonPath('result.oem_reference', '1787703')
            ->assertJsonPath('result.new_validity_date', '2027-11-26')
            ->assertJsonPath('result.message', 'SUBSCRIPTION DONE SUCCESSFULLY. REFRENCE NO : 1787703.');
    }

    public function test_lookup_validity_extension_overrides_noisy_non_success_html(): void
    {
        $this->enableStartek(renewalEnabled: true);
        $user = $this->financeAuthorizedUser();
        $state = [];
        $this->fakeRenewalPortal($state, [
            'device' => AcplHtmlFixtures::deviceSearchResultPreviouslyActivatedExpired('M240303437'),
            'renewed_device' => AcplHtmlFixtures::deviceSearchResultRenewed('M240303437'),
            'renewal_result' => AcplHtmlFixtures::renewalNoisyUnloadWithoutSuccess(),
        ]);

        $token = (string) $this->actingAs($user)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240303437',
            'plan' => '1Y',
        ])->assertOk()->json('result.preview_token');

        $response = $this->actingAs($user)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240303437',
            'plan' => '1Y',
            'preview_token' => $token,
            'confirm' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('result.status', 'renewed')
            ->assertJsonPath('result.previous_validity_date', '2026-11-26')
            ->assertJsonPath('result.new_validity_date', '2027-11-26');
        $this->assertStringNotContainsString('unload', (string) $response->json('result.message'));
        $this->assertStringNotContainsString('console.error', (string) $response->json('result.message'));
    }

    public function test_renewal_panel_renders_status_badge_and_two_step_controls(): void
    {
        Config::set('startek.renewal_enabled', false);
        $dark = view('finance.partials.startek-acpl-panel')->render();
        $this->assertStringContainsString('RD Service Renewal (Phase 3)', $dark);
        $this->assertStringContainsString('Disabled in .env', $dark);
        $this->assertStringContainsString('Check &amp; Preview Renewal', $dark);
        $this->assertStringContainsString('Confirm &amp; Extend RD Validity', $dark);
        $this->assertStringContainsString('1 year (1Y)', $dark);
        $this->assertStringContainsString('2 years (2Y)', $dark);
        $this->assertStringContainsString('1Y Warranty (1W)', $dark);
        $this->assertStringContainsString('oem/startek/renew-preview', $dark);
        $this->assertStringContainsString('oem/startek/renew', $dark);
        $this->assertDoesNotMatchRegularExpression('/text-bg-success">Enabled/', $dark);
        $this->assertMatchesRegularExpression('/id="startek-acpl-renewal-confirm"[^>]*disabled/', $dark);

        Config::set('startek.renewal_enabled', true);
        $live = view('finance.partials.startek-acpl-panel')->render();
        $this->assertMatchesRegularExpression('/text-bg-success">Enabled/', $live);
        $this->assertStringContainsString('data-renewal-enabled="1"', $live);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $options
     */
    private function fakeRenewalPortal(array &$state, array $options = []): void
    {
        $state = [
            'confirm_posts' => 0,
            'confirm_values' => [],
            'device_posts' => 0,
            'summary_posts' => 0,
        ];
        $credit = (string) ($options['credit'] ?? '36830.80');
        $device = (string) ($options['device'] ?? AcplHtmlFixtures::deviceSearchResultPreviouslyActivatedExpired());
        $renewedDevice = (string) ($options['renewed_device'] ?? AcplHtmlFixtures::deviceSearchResultRenewed());
        $confirmValue = (string) ($options['confirm_value'] ?? 'Confirm renewal');
        $includeConfirm = (bool) ($options['include_confirm'] ?? true);
        $summaryTotals = $options['summary_totals'] ?? ['200.60'];
        $selfCount = (int) ($options['self_count'] ?? 0);
        $otherCount = (int) ($options['other_count'] ?? 1);
        $renewalResult = (string) ($options['renewal_result'] ?? AcplHtmlFixtures::renewalSuccessResult());

        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake(function (Request $request) use (
            &$state,
            $credit,
            $device,
            $renewedDevice,
            $confirmValue,
            $includeConfirm,
            $summaryTotals,
            $selfCount,
            $otherCount,
            $renewalResult,
        ) {
            $url = $request->url();
            $payload = $request->method() === 'POST' ? $request->data() : [];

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
                $state['device_posts']++;

                return Http::response($state['confirm_posts'] > 0 ? $renewedDevice : $device, 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::subscriptionWalletPage(credit: $credit), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'POST') {
                if (array_key_exists('btnConfirm', $payload)) {
                    $state['confirm_posts']++;
                    $state['confirm_values'][] = $payload['btnConfirm'];

                    return Http::response($renewalResult, 200);
                }
                if (array_key_exists('btnFilter', $payload)) {
                    return Http::response(AcplHtmlFixtures::subscriptionFilterStep(), 200);
                }
                if (array_key_exists('btnNextSummary', $payload)) {
                    $state['summary_posts']++;
                    $index = min($state['summary_posts'] - 1, count($summaryTotals) - 1);
                    $total = (string) $summaryTotals[$index];

                    return Http::response(AcplHtmlFixtures::subscriptionSummaryStep(
                        total: $total,
                        confirmValue: $includeConfirm ? $confirmValue : null,
                        selfCount: $selfCount,
                        otherCount: $otherCount,
                    ), 200);
                }
            }

            return Http::response('not found', 404);
        });
    }

    private function financeAuthorizedUser(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        Config::set('finance.company_totals_user_ids', [$user->id]);

        return $user;
    }

    private function enableStartek(bool $renewalEnabled = false): void
    {
        Config::set([
            'startek.enabled' => true,
            'startek.activation_enabled' => false,
            'startek.renewal_enabled' => $renewalEnabled,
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
