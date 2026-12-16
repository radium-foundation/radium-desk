<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Services\StatutoryInvoice\Whitebooks\GstComplianceSessionStore;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GstComplianceCockpitTest extends TestCase
{
    use RefreshDatabase;

    private const MUMBAI_GSTIN = '27AABCU9603R1ZM';

    private const SECRET = 'cockpit-secret-must-not-render';

    private const TOKEN = 'feature-session-token';

    private const OTP = '654321';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        config([
            'statutory_invoices.gst_compliance_cockpit.enabled' => true,
            'statutory_invoices.einvoice.gsp_base_url' => 'https://api.whitebooks.in',
            'statutory_invoices.einvoice.gsp_client_id' => 'desk-client-id',
            'statutory_invoices.einvoice.gsp_client_secret' => self::SECRET,
            'statutory_invoices.einvoice.gsp_email' => 'gst@example.com',
            'statutory_invoices.einvoice.gsp_ip_address' => '203.0.113.10',
            'statutory_invoices.einvoice.timeout_seconds' => 5,
            'statutory_invoices.location_series.locations.mumbai.gstin' => self::MUMBAI_GSTIN,
            'statutory_invoices.location_series.locations.mumbai.gst_state_code' => '27',
            'statutory_invoices.location_series.locations.delhi.gstin' => '07AABCU9603R1Z5',
            'statutory_invoices.location_series.locations.delhi.gst_state_code' => '07',
            'statutory_invoices.einvoice.issuers.mumbai.gst_username' => 'mh.user',
            'statutory_invoices.einvoice.issuers.delhi.gst_username' => 'dl.user',
            'statutory_invoices.einvoice.issuers.mumbai.gst_password' => 'must-not-render',
        ]);
    }

    public function test_flag_off_hides_the_page_and_nav_and_sends_nothing(): void
    {
        config(['statutory_invoices.gst_compliance_cockpit.enabled' => false]);
        Http::fake();

        $this->actingAs($this->admin)
            ->get(route('finance.gst-compliance.index'))
            ->assertNotFound();

        $superadmin = User::factory()->create(['is_active' => true]);
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->get(route('finance.dashboard'))
            ->assertOk()
            ->assertDontSee('GST Compliance');

        Http::assertNothingSent();
    }

    public function test_guests_and_agents_cannot_open_the_cockpit(): void
    {
        $this->get(route('finance.gst-compliance.index'))
            ->assertRedirect(route('login'));

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->get(route('finance.gst-compliance.index'))
            ->assertForbidden();

        $this->actingAs($agent)
            ->postJson(route('finance.gst-compliance.otp'), ['location' => 'mumbai'])
            ->assertForbidden();
    }

    public function test_admin_page_renders_the_minimal_shell_without_calling_whitebooks(): void
    {
        Http::fake();

        $this->actingAs($this->admin)
            ->get(route('finance.gst-compliance.index'))
            ->assertOk()
            ->assertSee('GST Compliance')
            ->assertSee('Mumbai (27)')
            ->assertSee('Delhi (07)')
            ->assertSee('Disconnected')
            ->assertSee('Send OTP')
            ->assertSee('Verify')
            ->assertSee('Notices')
            ->assertSee('Balances')
            ->assertSee('GSTR-2B')
            ->assertSee('Load notices')
            ->assertSee('Load balances')
            ->assertSee('Fetch 2B')
            ->assertSee('Nothing is fetched until you ask.')
            ->assertDontSee(self::SECRET)
            ->assertDontSee('must-not-render');

        Http::assertNothingSent();
    }

    public function test_admin_can_verify_otp_and_the_token_stays_encrypted(): void
    {
        Http::fake([
            'https://api.whitebooks.in/authentication/otprequest*' => Http::response([
                'status_cd' => '1',
                'header' => ['txn' => 'txn-feature'],
            ]),
            'https://api.whitebooks.in/authentication/authtoken*' => Http::response([
                'status_cd' => '1',
                'auth_token' => self::TOKEN,
                'expiry' => 30,
            ]),
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('finance.gst-compliance.otp'), ['location' => 'mumbai'])
            ->assertOk()
            ->assertJsonPath('data.otp_sent', true)
            ->assertDontSee(self::TOKEN)
            ->assertDontSee(self::SECRET);

        $verified = $this->actingAs($this->admin)
            ->postJson(route('finance.gst-compliance.otp.verify'), [
                'location' => 'mumbai',
                'otp' => self::OTP,
            ]);

        $verified->assertOk()
            ->assertJsonPath('data.connected', true);
        $this->assertStringNotContainsString(self::TOKEN, $verified->getContent());
        $this->assertStringNotContainsString(self::OTP, $verified->getContent());
        $this->assertStringNotContainsString(self::SECRET, $verified->getContent());

        $cached = Cache::get(GstComplianceSessionStore::SESSION_PREFIX.self::MUMBAI_GSTIN);
        $this->assertIsString($cached);
        $this->assertStringNotContainsString(self::TOKEN, $cached);
        $this->assertStringNotContainsString(self::OTP, $cached);
        $this->assertSame(self::TOKEN, json_decode(Crypt::decryptString($cached), true)['token']);
    }

    public function test_controller_fail_safes_for_session_period_rate_limit_server_and_timeout(): void
    {
        app(GstComplianceSessionStore::class)->store(self::MUMBAI_GSTIN, self::TOKEN, 'txn-live', 30);

        $this->fakeHttp([
            'https://api.whitebooks.in/notices/noticelist*' => Http::response([], 401),
        ]);

        $this->actingAs($this->admin)
            ->getJson(route('finance.gst-compliance.notices', ['location' => 'mumbai']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'session_expired');

        $this->assertNull(Cache::get(GstComplianceSessionStore::SESSION_PREFIX.self::MUMBAI_GSTIN));

        $this->fakeHttp([
            'https://api.whitebooks.in/*' => Http::response('unexpected', 500),
        ]);
        $this->actingAs($this->admin)
            ->getJson(route('finance.gst-compliance.gstr2b', ['location' => 'mumbai', 'period' => '13']))
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_period');
        Http::assertNothingSent();

        app(GstComplianceSessionStore::class)->store(self::MUMBAI_GSTIN, self::TOKEN, 'txn-live', 30);

        $this->fakeHttp([
            'https://api.whitebooks.in/ledgers/bal*' => Http::response([], 429),
        ]);
        $this->actingAs($this->admin)
            ->getJson(route('finance.gst-compliance.balances', ['location' => 'mumbai', 'period' => '122026']))
            ->assertStatus(429)
            ->assertJsonPath('code', 'rate_limited');

        $this->fakeHttp([
            'https://api.whitebooks.in/gstr2b/all*' => Http::response([], 500),
        ]);
        $this->actingAs($this->admin)
            ->getJson(route('finance.gst-compliance.gstr2b', ['location' => 'mumbai', 'period' => '122026']))
            ->assertStatus(503)
            ->assertJsonPath('code', 'unavailable');

        $this->fakeHttp(function (): void {
            throw new ConnectionException('otp='.self::OTP);
        });
        $this->actingAs($this->admin)
            ->getJson(route('finance.gst-compliance.notices', ['location' => 'mumbai']))
            ->assertStatus(503)
            ->assertJsonPath('code', 'timeout')
            ->assertDontSee(self::OTP, false);
    }

    /**
     * @param  array<string, mixed>|callable  $callback
     */
    private function fakeHttp(array|callable $callback): void
    {
        Http::swap(new Factory);
        Http::fake($callback);
    }
}
