<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Services\StatutoryInvoice\Whitebooks\WhitebooksPublicGstClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhitebooksPublicGstClientTest extends TestCase
{
    private const GSTIN = '29AABCU9603R1ZM';

    private const PAN = 'AABCU9603R';

    private const SECRET = 'client-secret-must-stay-server-side';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'statutory_invoices.public_gst_lookup.enabled' => true,
            'statutory_invoices.einvoice.gsp_base_url' => 'https://api.whitebooks.in',
            'statutory_invoices.einvoice.gsp_client_id' => 'desk-client-id',
            'statutory_invoices.einvoice.gsp_client_secret' => self::SECRET,
            'statutory_invoices.einvoice.gsp_email' => 'gst@example.com',
            'statutory_invoices.einvoice.timeout_seconds' => 5,
        ]);
    }

    public function test_search_maps_taxpayer_profile_and_principal_address(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/search*' => Http::response([
                'status_cd' => '1',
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
                            'flno' => '3',
                            'st' => 'MG Road',
                            'loc' => 'Ashok Nagar',
                            'dst' => 'Bengaluru',
                            'stcd' => 'Karnataka',
                            'pncd' => '560001',
                        ],
                    ],
                ],
            ]),
        ]);

        $result = app(WhitebooksPublicGstClient::class)->searchTaxpayer(self::GSTIN);

        $this->assertTrue($result->ok);
        $this->assertSame('Active', $result->data['status']);
        $this->assertSame('Regular', $result->data['taxpayer_type']);
        $this->assertFalse($result->data['composition_warning']);
        $this->assertSame('01/07/2017', $result->data['registration_date']);
        $this->assertNull($result->data['cancellation_date']);
        $this->assertSame('ACME PRIVATE LIMITED', $result->data['legal_name']);
        $this->assertSame('12', $result->data['address']['building_number']);
        $this->assertSame('Tower', $result->data['address']['building_name']);
        $this->assertSame('MG Road', $result->data['address']['street']);
        $this->assertSame('560001', $result->data['address']['pincode']);
        $this->assertStringContainsString('Karnataka', $result->data['address']['formatted']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($result->toArray()));

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/public/search')
                && ! str_contains($request->url(), 'searchbypan')
                && $request->hasHeader('client_id', 'desk-client-id')
                && $request->hasHeader('client_secret', self::SECRET)
                && $request->data()['gstin'] === self::GSTIN
                && $request->data()['email'] === 'gst@example.com'
                && ! array_key_exists('client_secret', $request->data());
        });
    }

    public function test_search_flags_composition_and_keeps_cancellation_date(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/search*' => Http::response([
                'data' => [
                    'gstin' => self::GSTIN,
                    'lgnm' => 'ACME',
                    'sts' => 'Cancelled',
                    'dty' => 'Composition',
                    'rgdt' => '01/07/2017',
                    'cxdt' => '15/01/2024',
                ],
            ]),
        ]);

        $result = app(WhitebooksPublicGstClient::class)->searchTaxpayer(self::GSTIN);

        $this->assertTrue($result->data['composition_warning']);
        $this->assertSame('Composition', $result->data['taxpayer_type']);
        $this->assertSame('15/01/2024', $result->data['cancellation_date']);
        $this->assertSame('Cancelled', $result->data['status']);
    }

    public function test_search_by_pan_returns_multi_state_gstins_and_rejects_bad_pan(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/searchbypan*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'gstinResList' => [
                        ['gstin' => self::GSTIN, 'authStatus' => 'Active', 'stateCd' => '29'],
                        ['gstin' => '07AABCU9603R1Z5', 'authStatus' => 'Active', 'stateCd' => '07'],
                        ['gstin' => 'NOT-A-GSTIN', 'authStatus' => 'Active', 'stateCd' => '99'],
                    ],
                ],
            ]),
        ]);

        $client = app(WhitebooksPublicGstClient::class);
        $result = $client->searchByPan('aabcu9603r', '2025-26');

        $this->assertTrue($result->ok);
        $this->assertSame(self::PAN, $result->data['pan']);
        $this->assertSame('2025-26', $result->data['financial_year']);
        $this->assertCount(2, $result->data['gstins']);
        $this->assertSame('Karnataka', $result->data['gstins'][0]['state_name']);
        $this->assertSame('Delhi', $result->data['gstins'][1]['state_name']);
        $this->assertSame('Active', $result->data['gstins'][0]['status']);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/public/searchbypan')
                && $request->data()['pan'] === self::PAN
                && $request->data()['fy'] === '2025-26'
                && $request->data()['email'] === 'gst@example.com';
        });

        Http::fake();
        $invalid = $client->searchByPan('ABC');
        $this->assertFalse($invalid->ok);
        $this->assertSame('invalid_pan', $invalid->code);
        $this->assertSame('Enter a valid 10-character PAN.', $invalid->message);
        Http::assertNothingSent();
    }

    public function test_search_by_pan_omits_financial_year_when_not_supplied(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/searchbypan*' => Http::response([
                'data' => ['gstinResList' => []],
            ]),
        ]);

        $result = app(WhitebooksPublicGstClient::class)->searchByPan(self::PAN);

        $this->assertTrue($result->ok);
        $this->assertNull($result->data['financial_year']);
        $this->assertSame([], $result->data['gstins']);
        Http::assertSent(fn ($request): bool => ! array_key_exists('fy', $request->data()));
    }

    public function test_return_track_classifies_recent_gstr1_and_gstr3b(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/rettrack*' => Http::response([
                'data' => [
                    'EFiledlist' => [
                        ['rtntype' => 'GSTR1', 'ret_prd' => '042025', 'status' => 'Filed', 'dof' => '11-05-2025', 'arn' => 'OLD1'],
                        ['rtntype' => 'GSTR3B', 'ret_prd' => '042025', 'status' => 'Not Filed', 'dof' => '', 'arn' => 'OLD3'],
                        ['rtntype' => 'GSTR-1', 'ret_prd' => '032026', 'status' => 'Filed', 'dof' => '11-04-2026', 'arn' => 'NEW1'],
                        ['rtntype' => 'R3B', 'ret_prd' => '032026', 'status' => 'Filed', 'dof' => '20-04-2026', 'arn' => 'NEW3'],
                        ['rtntype' => 'GSTR9', 'ret_prd' => '032026', 'status' => 'Filed'],
                    ],
                ],
            ]),
        ]);

        $result = app(WhitebooksPublicGstClient::class)->trackReturns(self::GSTIN, '2025-26');

        $this->assertTrue($result->ok);
        $this->assertSame('up_to_date', $result->data['itc_risk']);
        $this->assertSame('032026', $result->data['gstr1']['period']);
        $this->assertSame('Filed', $result->data['gstr1']['status']);
        $this->assertTrue($result->data['gstr1']['filed']);
        $this->assertSame('GSTR-3B', $result->data['gstr3b']['return_type']);
        $this->assertSame('NEW3', $result->data['gstr3b']['arn']);
        $this->assertCount(4, $result->data['filings']);
        Http::assertSent(fn ($request): bool => $request->data()['fy'] === '2025-26' && $request->data()['gstin'] === self::GSTIN);
    }

    public function test_return_track_pending_when_latest_gstr3b_is_not_filed(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/rettrack*' => Http::response([
                'data' => [
                    'EFiledlist' => [
                        ['rtntype' => 'GSTR1', 'ret_prd' => '032026', 'status' => 'Filed'],
                        ['rtntype' => 'GSTR3B', 'ret_prd' => '032026', 'status' => 'Not Filed'],
                    ],
                ],
            ]),
        ]);

        $result = app(WhitebooksPublicGstClient::class)->trackReturns(self::GSTIN, '2025-26');

        $this->assertSame('pending_returns', $result->data['itc_risk']);
        $this->assertFalse($result->data['gstr3b']['filed']);
    }

    public function test_return_track_unknown_when_gstr1_and_gstr3b_are_absent(): void
    {
        Http::fake([
            'https://api.whitebooks.in/public/rettrack*' => Http::response([
                'data' => [
                    'EFiledlist' => [
                        ['rtntype' => 'GSTR9', 'ret_prd' => '032026', 'status' => 'Filed'],
                    ],
                ],
            ]),
        ]);

        $result = app(WhitebooksPublicGstClient::class)->trackReturns(self::GSTIN, '2025-26');

        $this->assertSame('unknown', $result->data['itc_risk']);
        $this->assertNull($result->data['gstr1']);
        $this->assertNull($result->data['gstr3b']);
    }

    public function test_rate_limit_does_not_echo_the_provider_body(): void
    {
        Http::fake([
            'https://api.whitebooks.in/*' => Http::response(['message' => self::SECRET], 429),
        ]);

        $limited = app(WhitebooksPublicGstClient::class)->searchTaxpayer(self::GSTIN);

        $this->assertSame('rate_limited', $limited->code);
        $this->assertSame('WhiteBooks rate limit reached. Try again in a few minutes.', $limited->message);
        $this->assertStringNotContainsString(self::SECRET, json_encode($limited->toArray()));
    }

    public function test_server_error_is_unavailable_without_the_upstream_body(): void
    {
        Http::fake([
            'https://api.whitebooks.in/*' => Http::response('upstream exploded '.self::SECRET, 503),
        ]);

        $unavailable = app(WhitebooksPublicGstClient::class)->trackReturns(self::GSTIN, '2025-26');

        $this->assertSame('unavailable', $unavailable->code);
        $this->assertSame('WhiteBooks is unavailable right now. Try again later.', $unavailable->message);
        $this->assertStringNotContainsString(self::SECRET, json_encode($unavailable->toArray()));
        $this->assertStringNotContainsString('exploded', json_encode($unavailable->toArray()));
    }

    public function test_timeout_fails_closed_without_the_exception_text(): void
    {
        Http::fake(function (): void {
            throw new ConnectionException('timed out while talking to '.self::SECRET);
        });

        $timeout = app(WhitebooksPublicGstClient::class)->searchByPan(self::PAN);

        $this->assertSame('timeout', $timeout->code);
        $this->assertSame('WhiteBooks did not respond in time. Try again.', $timeout->message);
        $this->assertStringNotContainsString(self::SECRET, json_encode($timeout->toArray()));
    }

    public function test_disabled_flag_and_missing_secret_do_not_call_whitebooks(): void
    {
        $client = app(WhitebooksPublicGstClient::class);

        config(['statutory_invoices.public_gst_lookup.enabled' => false]);
        Http::fake();
        $off = $client->searchTaxpayer(self::GSTIN);
        $this->assertSame('unconfigured', $off->code);
        $this->assertSame('GST lookup is turned off.', $off->message);
        Http::assertNothingSent();

        config([
            'statutory_invoices.public_gst_lookup.enabled' => true,
            'statutory_invoices.einvoice.gsp_client_secret' => '   ',
        ]);
        $missing = $client->searchTaxpayer(self::GSTIN);
        $this->assertSame('unconfigured', $missing->code);
        $this->assertSame('GST lookup is not configured.', $missing->message);
        Http::assertNothingSent();
    }

    public function test_invalid_financial_year_does_not_call_whitebooks(): void
    {
        Http::fake();

        $result = app(WhitebooksPublicGstClient::class)->trackReturns(self::GSTIN, '2025-2026');

        $this->assertSame('invalid_fy', $result->code);
        Http::assertNothingSent();
    }
}
