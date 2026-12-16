<?php

namespace Tests\Feature\Purchasing;

use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VendorPublicGstLookupTest extends TestCase
{
    use RefreshDatabase;

    private const GSTIN = '29AABCU9603R1ZM';

    private const PAN = 'AABCU9603R';

    private const SECRET = 'vendor-ui-secret-must-not-render';

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->ensureVendorsTable();

        $this->viewer = User::factory()->create(['is_active' => true]);
        $this->viewer->givePermissionTo(RolePermissionSeeder::PERMISSION_PURCHASE_VIEW);

        config([
            'statutory_invoices.public_gst_lookup.enabled' => true,
            'statutory_invoices.einvoice.gsp_base_url' => 'https://api.whitebooks.in',
            'statutory_invoices.einvoice.gsp_client_id' => 'desk-client-id',
            'statutory_invoices.einvoice.gsp_client_secret' => self::SECRET,
            'statutory_invoices.einvoice.gsp_email' => 'gst@example.com',
            'statutory_invoices.einvoice.timeout_seconds' => 5,
        ]);
    }

    public function test_vendor_page_offers_on_demand_actions_and_hides_credentials(): void
    {
        Http::fake();
        $vendor = $this->vendor();

        $response = $this->actingAs($this->viewer)
            ->get(route('purchasing.vendors.show', $vendor));

        $response->assertOk();
        $response->assertSee('Check GST &amp; Filing Status', false);
        $response->assertSee('Lookup GSTINs by PAN', false);
        $response->assertSee('Nothing is sent to WhiteBooks until you click.', false);
        $response->assertSee('id="vendor-gst-check"', false);
        $response->assertSee("getElementById('vendor-gst-check')?.addEventListener('click'", false);
        $response->assertDontSee(self::SECRET, false);
        Http::assertNothingSent();
    }

    public function test_guest_and_user_without_purchase_view_cannot_lookup(): void
    {
        $vendor = $this->vendor();

        $this->postJson(route('purchasing.vendors.gst-filing-status', $vendor), ['fy' => '2025-26'])
            ->assertRedirect(route('login'));

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->postJson(route('purchasing.vendors.gstin-by-pan'), ['pan' => self::PAN])
            ->assertForbidden();
    }

    public function test_filing_status_returns_registration_and_recent_returns(): void
    {
        $this->fakeWhitebooks();
        $vendor = $this->vendor();

        $response = $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gst-filing-status', $vendor), ['fy' => '2025-26']);

        $response->assertOk();
        $response->assertJsonPath('data.taxpayer.legal_name', 'ACME PRIVATE LIMITED');
        $response->assertJsonPath('data.taxpayer.status', 'Active');
        $response->assertJsonPath('data.taxpayer.taxpayer_type', 'Regular');
        $response->assertJsonPath('data.taxpayer.registration_date', '01/07/2017');
        $response->assertJsonPath('data.taxpayer.address.pincode', '560001');
        $response->assertJsonPath('data.returns.itc_risk', 'up_to_date');
        $response->assertJsonPath('data.returns.gstr1.return_type', 'GSTR-1');
        $response->assertJsonPath('data.returns.gstr3b.status', 'Filed');
        $response->assertJsonPath('data.returns_error', null);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_pan_lookup_lists_state_gstins_and_rejects_a_short_pan(): void
    {
        $this->fakeWhitebooks();

        $response = $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gstin-by-pan'), ['pan' => self::PAN]);

        $response->assertOk();
        $response->assertJsonPath('data.gstins.0.gstin', self::GSTIN);
        $response->assertJsonPath('data.gstins.0.state_name', 'Karnataka');
        $response->assertJsonPath('data.gstins.1.state_name', 'Delhi');
        $response->assertJsonCount(2, 'data.gstins');

        $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gstin-by-pan'), ['pan' => 'BAD'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_pan');
    }

    public function test_vendor_without_a_gstin_is_rejected_before_lookup(): void
    {
        $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gst-filing-status', $this->vendor(['gstin' => null])), ['fy' => '2025-26'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This vendor has no GSTIN to check.');
    }

    public function test_invalid_financial_year_does_not_call_whitebooks(): void
    {
        Http::fake();

        $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gst-filing-status', $this->vendor()), ['fy' => 'FY26'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_fy');

        Http::assertNothingSent();
    }

    public function test_filing_status_rate_limit_hides_the_provider_body(): void
    {
        Http::fake([
            'https://api.whitebooks.in/*' => Http::response(['error' => self::SECRET], 429),
        ]);

        $limited = $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gst-filing-status', $this->vendor()), ['fy' => '2025-26']);

        $limited->assertStatus(429);
        $limited->assertJsonPath('code', 'rate_limited');
        $this->assertStringNotContainsString(self::SECRET, $limited->getContent());
        Http::assertSentCount(1);
    }

    public function test_disabled_flag_returns_a_clear_message_and_does_not_call_whitebooks(): void
    {
        config(['statutory_invoices.public_gst_lookup.enabled' => false]);
        Http::fake();

        $this->actingAs($this->viewer)
            ->postJson(route('purchasing.vendors.gst-filing-status', $this->vendor()), ['fy' => '2025-26'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'unconfigured')
            ->assertJsonPath('message', 'GST lookup is turned off.');

        Http::assertNothingSent();
    }

    private function vendor(array $overrides = []): Vendor
    {
        return Vendor::query()->create(array_merge([
            'vendor_code' => 'V-GST',
            'business_name' => 'Acme Supplies',
            'gstin' => self::GSTIN,
            'pan' => self::PAN,
            'is_active' => true,
        ], $overrides));
    }

    private function ensureVendorsTable(): void
    {
        if (Schema::hasTable('vendors')) {
            return;
        }

        Schema::create('vendors', function (Blueprint $table): void {
            $table->id();
            $table->string('vendor_code')->nullable();
            $table->string('business_name');
            $table->string('legal_name')->nullable();
            $table->string('gstin', 15)->nullable();
            $table->string('pan', 10)->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->text('billing_address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->string('pin')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->string('legacy_source_database')->nullable();
            $table->string('legacy_source_table')->nullable();
            $table->string('legacy_supplier_id')->nullable();
            $table->string('legacy_import_batch')->nullable();
            $table->timestamp('legacy_imported_at')->nullable();
            $table->timestamps();
        });
    }

    private function fakeWhitebooks(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, '/public/searchbypan')) {
                return Http::response([
                    'data' => [
                        'gstinResList' => [
                            ['gstin' => self::GSTIN, 'authStatus' => 'Active', 'stateCd' => '29'],
                            ['gstin' => '07AABCU9603R1Z5', 'authStatus' => 'Active', 'stateCd' => '07'],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, '/public/rettrack')) {
                return Http::response([
                    'data' => [
                        'EFiledlist' => [
                            ['rtntype' => 'GSTR1', 'ret_prd' => '032026', 'status' => 'Filed', 'dof' => '11-04-2026', 'arn' => 'ARN1'],
                            ['rtntype' => 'GSTR3B', 'ret_prd' => '032026', 'status' => 'Filed', 'dof' => '20-04-2026', 'arn' => 'ARN3'],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, '/public/search')) {
                return Http::response([
                    'data' => [
                        'gstin' => self::GSTIN,
                        'lgnm' => 'ACME PRIVATE LIMITED',
                        'tradeNam' => 'ACME',
                        'sts' => 'Active',
                        'dty' => 'Regular',
                        'rgdt' => '01/07/2017',
                        'cxdt' => '',
                        'pradr' => [
                            'addr' => [
                                'bno' => '12',
                                'bnm' => 'Tower',
                                'st' => 'MG Road',
                                'loc' => 'Ashok Nagar',
                                'dst' => 'Bengaluru',
                                'stcd' => 'Karnataka',
                                'pncd' => '560001',
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });
    }
}
