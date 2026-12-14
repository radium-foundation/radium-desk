<?php

namespace Tests\Feature\Dashboard;

use App\Enums\DashboardOemHandoffSessionStatus;
use App\Enums\IncidentSource;
use App\Models\DashboardOemHandoffSession;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\DashboardOemHandoff\RdExpiryServiceReferenceFormatter;
use App\Services\IncidentReferenceService;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAcplWebFormsTransport;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;
use Tests\Unit\Oem\Startek\AcplHtmlFixtures;

class DashboardStartekOemRenewalHandoffTest extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableRequestForgeryProtection();
        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
        config([
            'dashboard_oem_handoff.enabled' => true,
            'dashboard_oem_handoff.startek_result_capture_enabled' => true,
            'dashboard_oem_handoff.session_ttl_seconds' => 600,
        ]);
    }

    public function test_unexpired_startek_draft_keeps_the_aw_expiry_without_an_acpl_reference(): void
    {
        Config::set([
            'startek.enabled' => true,
            'startek.renewal_enabled' => false,
        ]);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $incident = $this->startekIncident($admin, 'M240327686');

        $start = $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.oem-handoff.sessions.store', $incident),
        )->assertOk();
        $this->assertTrue($start->json('startek_capture_enabled'));

        $draft = $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.oem-handoff.sessions.draft', [$incident, $start->json('session_public_id')]),
            [
                'handoff_token' => $start->json('handoff_token'),
                'outcome' => 'found',
                'fields' => [
                    'serial_number' => 'M240327686',
                    'validity_date' => '2028-01-27',
                    'warranty_date' => '2028-01-27',
                    'is_blocked' => false,
                ],
            ],
        )->assertOk();

        $draft->assertJsonPath('session.status', DashboardOemHandoffSessionStatus::DraftReady->value);
        $draft->assertJsonPath('session.draft.rd_expiry_date', '2028-01-27');
        $draft->assertJsonPath('session.draft.oem_reference', null);
        $this->assertSame(
            'AW-27-01-28-',
            app(RdExpiryServiceReferenceFormatter::class)->datePrefixFromIsoDate('2028-01-27'),
        );

        $session = DashboardOemHandoffSession::query()->where('public_id', $start->json('session_public_id'))->firstOrFail();
        $this->assertNull($session->suggested_service_reference);

        $this->actingAs($admin)->getJson(
            route('dashboard.service-cases.oem-handoff.recover', $incident),
        )->assertOk()
            ->assertJsonPath('session.draft.rd_expiry_date', '2028-01-27')
            ->assertJsonPath('session.draft.oem_reference', null);
    }

    public function test_expired_startek_renewal_stores_the_live_acpl_reference_on_the_handoff_draft(): void
    {
        $this->enableStartek();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        Config::set('finance.company_totals_user_ids', [$admin->id]);
        $incident = $this->startekIncident($admin, 'M240303437');
        $state = [];
        $this->fakeRenewalPortal($state);

        $start = $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.oem-handoff.sessions.store', $incident),
        )->assertOk();

        $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.oem-handoff.sessions.draft', [$incident, $start->json('session_public_id')]),
            [
                'handoff_token' => $start->json('handoff_token'),
                'outcome' => 'found',
                'fields' => [
                    'serial_number' => 'M240303437',
                    'validity_date' => '2026-11-26',
                    'warranty_date' => '2025-11-09',
                    'is_blocked' => false,
                ],
            ],
        )->assertOk()
            ->assertJsonPath('session.draft.rd_expiry_date', '2026-11-26')
            ->assertJsonPath('session.draft.oem_reference', null);

        $preview = $this->actingAs($admin)->postJson(route('oem.startek.renew-preview'), [
            'serial_number' => 'M240303437',
            'plan' => '1Y',
            'order_reference' => 'RD-STARTEK-EXPIRED',
        ])->assertOk();
        $this->assertTrue($preview->json('result.renewal_allowed'));
        $this->assertSame(0, $state['confirm_posts']);

        $renewed = $this->actingAs($admin)->postJson(route('oem.startek.renew'), [
            'serial_number' => 'M240303437',
            'plan' => '1Y',
            'order_reference' => 'RD-STARTEK-EXPIRED',
            'preview_token' => $preview->json('result.preview_token'),
            'confirm' => true,
        ])->assertOk();

        $renewed->assertJsonPath('result.status', 'renewed');
        $renewed->assertJsonPath('result.oem_reference', '1787703');
        $this->assertSame(1, $state['confirm_posts']);

        $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.oem-handoff.sessions.startek-renewal', [$incident, $start->json('session_public_id')]),
            [
                'handoff_token' => $start->json('handoff_token'),
                'oem_reference' => $renewed->json('result.oem_reference'),
                'new_validity_date' => $renewed->json('result.new_validity_date'),
            ],
        )->assertOk()
            ->assertJsonPath('session.draft.oem_reference', '1787703')
            ->assertJsonPath('session.draft.new_validity_date', '2027-11-26')
            ->assertJsonPath('session.draft.rd_expiry_date', '2027-11-26')
            ->assertJsonPath('session.draft.service_reference_source', 'acpl_oem_reference')
            ->assertJsonPath('session.status', DashboardOemHandoffSessionStatus::DraftReady->value);

        $this->actingAs($admin)->getJson(
            route('dashboard.service-cases.oem-handoff.recover', $incident),
        )->assertOk()
            ->assertJsonPath('session.draft.oem_reference', '1787703')
            ->assertJsonPath('session.draft.new_validity_date', '2027-11-26');

        $this->actingAs($admin)->postJson(
            route('dashboard.service-cases.oem-handoff.sessions.draft', [$incident, $start->json('session_public_id')]),
            [
                'handoff_token' => $start->json('handoff_token'),
                'outcome' => 'found',
                'fields' => [
                    'serial_number' => 'M240303437',
                    'validity_date' => '2026-11-26',
                    'is_blocked' => false,
                ],
            ],
        )->assertStatus(422);
    }

    private function startekIncident(User $user, string $serial): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'RD-STARTEK-'.$serial,
            'serial_number' => $serial,
            'product_name' => 'FM 220',
            'device_model' => 'FM 220',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Startek handoff',
            'description' => 'Startek handoff.',
            'status' => 'open',
            'created_by' => $user->id,
            'assigned_to_user_id' => $user->id,
        ]);
    }

    private function enableStartek(): void
    {
        Config::set([
            'startek.enabled' => true,
            'startek.activation_enabled' => false,
            'startek.renewal_enabled' => true,
            'startek.base_url' => 'https://www.acpl.in.net',
            'startek.username' => 'oem-user',
            'startek.password' => 'oem-pass',
            'startek.timeout_seconds' => 5,
            'startek.wallet_cache_minutes' => 15,
        ]);
        Cache::flush();
        $this->app->forgetInstance(StartekAcplWebFormsTransport::class);
        $this->app->forgetInstance(StartekAcplAdapterService::class);
        app(StartekAcplWebFormsTransport::class)->resetSession();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function fakeRenewalPortal(array &$state): void
    {
        $state = [
            'confirm_posts' => 0,
        ];
        $device = AcplHtmlFixtures::deviceSearchResultPreviouslyActivatedExpired('M240303437');
        $renewedDevice = AcplHtmlFixtures::deviceSearchResultRenewed('M240303437');
        $renewalResult = AcplHtmlFixtures::renewalShowMessageWithUnloadPolyfill();

        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake(function (Request $request) use (&$state, $device, $renewedDevice, $renewalResult) {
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
                return Http::response($state['confirm_posts'] > 0 ? $renewedDevice : $device, 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::subscriptionWalletPage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'POST') {
                if (array_key_exists('btnConfirm', $payload)) {
                    $state['confirm_posts']++;

                    return Http::response($renewalResult, 200);
                }
                if (array_key_exists('btnFilter', $payload)) {
                    return Http::response(AcplHtmlFixtures::subscriptionFilterStep(), 200);
                }
                if (array_key_exists('btnNextSummary', $payload)) {
                    return Http::response(AcplHtmlFixtures::subscriptionSummaryStep(
                        total: '200.60',
                        confirmValue: 'Confirm renewal',
                    ), 200);
                }
            }

            return Http::response('not found', 404);
        });
    }
}
