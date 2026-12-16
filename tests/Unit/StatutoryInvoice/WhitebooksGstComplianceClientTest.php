<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Services\StatutoryInvoice\Whitebooks\GstComplianceSessionStore;
use App\Services\StatutoryInvoice\Whitebooks\WhitebooksGstComplianceClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class WhitebooksGstComplianceClientTest extends TestCase
{
    /** @var list<string> */
    private array $logged = [];

    private const MUMBAI_GSTIN = '27AABCU9603R1ZM';

    private const DELHI_GSTIN = '07AABCU9603R1Z5';

    private const SECRET = 'gst-compliance-secret-must-stay-server-side';

    private const PASSWORD = 'portal-password-must-not-be-sent';

    private const TOKEN = 'session-token-abc';

    private const OTP = '123456';

    protected function setUp(): void
    {
        parent::setUp();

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
            'statutory_invoices.location_series.locations.delhi.gstin' => self::DELHI_GSTIN,
            'statutory_invoices.location_series.locations.delhi.gst_state_code' => '07',
            'statutory_invoices.einvoice.issuers.mumbai.gst_username' => 'mh.user',
            'statutory_invoices.einvoice.issuers.delhi.gst_username' => 'dl.user',
            'statutory_invoices.einvoice.issuers.mumbai.gst_password' => self::PASSWORD,
            'statutory_invoices.einvoice.issuers.delhi.gst_password' => self::PASSWORD,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_otp_request_and_verify_store_an_encrypted_session_without_logging_secrets(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'Asia/Kolkata'));
        $this->captureLogs();

        Http::fake([
            'https://api.whitebooks.in/authentication/otprequest*' => Http::response([
                'status_cd' => '1',
                'header' => ['txn' => 'txn-1'],
            ]),
            'https://api.whitebooks.in/authentication/authtoken*' => Http::response([
                'status_cd' => '1',
                'auth_token' => self::TOKEN,
                'expiry' => 30,
                'header' => ['txn' => 'txn-live'],
            ]),
        ]);

        $client = app(WhitebooksGstComplianceClient::class);

        $requested = $client->requestOtp('mumbai');
        $verified = $client->verifyOtp('mumbai', self::OTP);

        $this->assertTrue($requested->ok);
        $this->assertTrue($verified->ok);
        $this->assertTrue($verified->data['connected']);
        $this->assertArrayNotHasKey('token', $verified->data);
        $this->assertTrue($client->isConnected('mumbai'));
        $this->assertFalse($client->isConnected('delhi'));

        $cached = Cache::get(GstComplianceSessionStore::SESSION_PREFIX.self::MUMBAI_GSTIN);
        $this->assertIsString($cached);
        $this->assertStringNotContainsString(self::TOKEN, $cached);
        $this->assertStringNotContainsString(self::OTP, $cached);
        $this->assertStringNotContainsString(self::SECRET, $cached);
        $this->assertStringNotContainsString(self::PASSWORD, $cached);

        $decoded = json_decode(Crypt::decryptString($cached), true);
        $this->assertSame(self::TOKEN, $decoded['token']);
        $this->assertSame('txn-live', $decoded['txn']);
        $this->assertNull(Cache::get(GstComplianceSessionStore::PENDING_TXN_PREFIX.self::MUMBAI_GSTIN));

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/authentication/otprequest')) {
                return false;
            }

            return $request->data()['email'] === 'gst@example.com'
                && ! array_key_exists('otp', $request->data())
                && $request->hasHeader('gst_username', 'mh.user')
                && $request->hasHeader('state_cd', '27')
                && $request->hasHeader('ip_address', '203.0.113.10')
                && $request->hasHeader('client_secret', self::SECRET)
                && ! $request->hasHeader('password')
                && ! $request->hasHeader('auth-token');
        });

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/authentication/authtoken')) {
                return false;
            }

            return $request->data()['otp'] === self::OTP
                && $request->hasHeader('txn', 'txn-1')
                && ! array_key_exists('client_secret', $request->data())
                && ! str_contains($request->url(), self::PASSWORD);
        });

        $blob = implode("\n", $this->logged);
        $this->assertStringNotContainsString(self::OTP, $blob);
        $this->assertStringNotContainsString(self::TOKEN, $blob);
        $this->assertStringNotContainsString(self::SECRET, $blob);

        Carbon::setTestNow(Carbon::parse('2026-12-16 10:31:00', 'Asia/Kolkata'));
        $this->assertFalse($client->isConnected('mumbai'));
    }

    public function test_flag_off_invalid_otp_and_missing_configuration_do_not_call_whitebooks(): void
    {
        Http::fake();
        $client = app(WhitebooksGstComplianceClient::class);

        config(['statutory_invoices.gst_compliance_cockpit.enabled' => false]);
        $this->assertSame('unconfigured', $client->requestOtp('mumbai')->code);
        $this->assertFalse($client->isReady('mumbai'));

        config(['statutory_invoices.gst_compliance_cockpit.enabled' => true]);
        $this->assertSame('invalid_otp', $client->verifyOtp('mumbai', '12')->code);
        $this->assertSame('invalid_location', $client->requestOtp('pune')->code);
        $this->assertSame('invalid_period', $client->getGstr2b('mumbai', '132026')->code);
        $this->assertSame('invalid_period', $client->getLedgerBalances('mumbai', '2026-12')->code);

        config(['statutory_invoices.location_series.locations.mumbai.gstin' => '']);
        $this->assertSame('unconfigured', $client->listNotices('mumbai')->code);

        Http::assertNothingSent();
    }

    public function test_notices_balances_and_gstr2b_map_clean_summaries(): void
    {
        $this->connect('mumbai');

        Http::fake([
            'https://api.whitebooks.in/notices/noticelist*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'notices' => [[
                        'refId' => 'REF123',
                        'issuedOn' => '01/11/2026',
                        'dueDate' => '15/11/2026',
                        'amount' => '1,500.50',
                        'status' => 'Open',
                    ]],
                ],
            ]),
            'https://api.whitebooks.in/notices/noticedetails*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'refId' => 'REF123',
                    'type' => 'ASMT-10',
                    'section' => '61',
                    'descr' => 'Mismatch in outward supplies',
                    'amount' => '1500.50',
                    'igst' => '100',
                    'cgst' => '50',
                    'sgst' => '50',
                ],
            ]),
            'https://api.whitebooks.in/ledgers/bal*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'cash_bal' => [
                        'igst' => ['tot' => 100],
                        'cgst' => ['tot' => 40],
                        'sgst' => ['tot' => 40],
                        'cess' => ['tot' => 0],
                    ],
                    'itc_bal' => [
                        'igst_bal' => 10,
                        'cgst_bal' => 20,
                        'sgst_bal' => 20,
                        'cess_bal' => 0,
                    ],
                ],
            ]),
            'https://api.whitebooks.in/ledgers/taxpayable*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'liab' => [
                        'igst' => ['tot' => 5],
                        'cgst' => ['tot' => 3],
                        'sgst' => ['tot' => 3],
                    ],
                ],
            ]),
            'https://api.whitebooks.in/ledgers/itcblocktrandetls*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'itcblk' => [
                        ['action' => 'BLK', 'igst' => 2, 'cgst' => 1, 'sgst' => 1],
                        ['action' => 'UNBLK', 'igst' => 0.5, 'cgst' => 0, 'sgst' => 0],
                    ],
                ],
            ]),
            'https://api.whitebooks.in/gstr2b/all*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'docdata' => [
                        'b2b' => [[
                            'ctin' => '29AABCU9603R1ZM',
                            'inv' => [
                                ['txval' => 1000, 'igst' => 180, 'cgst' => 0, 'sgst' => 0],
                                ['txval' => 500, 'igst' => 90, 'cgst' => 0, 'sgst' => 0],
                            ],
                        ]],
                        'cdnr' => [[
                            'ctin' => '24AABCU9603R1Z8',
                            'nt' => [
                                ['txval' => 200, 'igst' => 0, 'cgst' => 18, 'sgst' => 18],
                            ],
                        ]],
                    ],
                ],
            ]),
        ]);

        $client = app(WhitebooksGstComplianceClient::class);
        $notices = $client->listNotices('mumbai', '16/12/2026');
        $detail = $client->getNoticeDetails('mumbai', 'REF123');
        $balances = $client->getLedgerBalances('mumbai', '122026');
        $gstr2b = $client->getGstr2b('mumbai', '122026');

        $this->assertSame('REF123', $notices->data['notices'][0]['ref_id']);
        $this->assertSame(1500.5, $notices->data['notices'][0]['demand']);
        $this->assertSame('ASMT-10', $detail->data['type']);
        $this->assertSame(100.0, $detail->data['igst']);
        $this->assertSame(180.0, $balances->data['cash']);
        $this->assertSame(50.0, $balances->data['itc']);
        $this->assertSame(11.0, $balances->data['liability']);
        $this->assertSame(3.5, $balances->data['blocked']);
        $this->assertSame('IGST', $balances->data['heads'][0]['head']);
        $this->assertSame(1.5, $balances->data['heads'][0]['blocked']);
        $this->assertSame(2, $gstr2b->data['supplier_count']);
        $this->assertSame(3, $gstr2b->data['invoice_count']);
        $this->assertSame(1300.0, $gstr2b->data['taxable_value']);
        $this->assertSame(270.0, $gstr2b->data['igst']);
        $this->assertSame(-18.0, $gstr2b->data['cgst']);
        $this->assertSame(-18.0, $gstr2b->data['sgst']);

        $encoded = json_encode([$notices->toArray(), $detail->toArray(), $balances->toArray(), $gstr2b->toArray()]);
        $this->assertStringNotContainsString(self::SECRET, $encoded);
        $this->assertStringNotContainsString(self::TOKEN, $encoded);
        $this->assertStringNotContainsString(self::PASSWORD, $encoded);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/notices/noticelist')) {
                return false;
            }

            return $request->data()['date'] === '16/12/2026'
                && $request->data()['gstin'] === self::MUMBAI_GSTIN
                && $request->hasHeader('auth-token', self::TOKEN)
                && $request->hasHeader('txn', 'txn-live')
                && $request->hasHeader('state_cd', '27');
        });

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/gstr2b/all')
                && $request->data()['rtnprd'] === '122026';
        });

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/ledgers/taxpayable')
                && $request->data()['rettype'] === 'GSTR3B'
                && $request->data()['retperiod'] === '122026';
        });
    }

    public function test_missing_supplementary_ledgers_stay_unknown_without_hiding_cash(): void
    {
        $this->connect('delhi');

        Http::fake([
            'https://api.whitebooks.in/ledgers/bal*' => Http::response([
                'status_cd' => '1',
                'data' => [
                    'cash_bal' => ['igst' => ['tot' => 25], 'cgst' => ['tot' => 0], 'sgst' => ['tot' => 0]],
                    'itc_bal' => ['igst_bal' => 4, 'cgst_bal' => 0, 'sgst_bal' => 0],
                ],
            ]),
            'https://api.whitebooks.in/ledgers/taxpayable*' => Http::response([], 404),
            'https://api.whitebooks.in/ledgers/itcblocktrandetls*' => Http::response([], 404),
        ]);

        $balances = app(WhitebooksGstComplianceClient::class)->getLedgerBalances('delhi', '122026');

        $this->assertTrue($balances->ok);
        $this->assertSame(25.0, $balances->data['cash']);
        $this->assertSame(4.0, $balances->data['itc']);
        $this->assertNull($balances->data['liability']);
        $this->assertNull($balances->data['blocked']);
        $this->assertCount(2, $balances->data['warnings']);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/ledgers/bal')
                && $request->hasHeader('gst_username', 'dl.user')
                && $request->hasHeader('state_cd', '07')
                && $request->data()['gstin'] === self::DELHI_GSTIN;
        });
    }

    public function test_expired_session_rate_limit_server_error_and_timeout_fail_closed(): void
    {
        $this->captureLogs();
        $this->connect('mumbai');
        $client = app(WhitebooksGstComplianceClient::class);

        Http::fake([
            'https://api.whitebooks.in/notices/noticelist*' => Http::response(['status_cd' => '0'], 401),
        ]);
        $expired = $client->listNotices('mumbai');
        $this->assertSame('session_expired', $expired->code);
        $this->assertFalse($client->isConnected('mumbai'));
        $this->assertNull(Cache::get(GstComplianceSessionStore::SESSION_PREFIX.self::MUMBAI_GSTIN));

        $this->connect('mumbai');
        Http::fake([
            'https://api.whitebooks.in/notices/noticelist*' => Http::response([
                'status_cd' => '0',
                'error' => ['error_cd' => 'AUTH4037', 'message' => 'Invalid Auth token'],
            ]),
        ]);
        $this->assertSame('session_expired', $client->listNotices('mumbai')->code);
        $this->assertFalse($client->isConnected('mumbai'));

        $this->connect('mumbai');
        Http::fake([
            'https://api.whitebooks.in/ledgers/bal*' => Http::response([], 429),
        ]);
        $this->assertSame('rate_limited', $client->getLedgerBalances('mumbai', '122026')->code);
        $this->assertTrue($client->isConnected('mumbai'));

        Http::fake([
            'https://api.whitebooks.in/gstr2b/all*' => Http::response([], 503),
        ]);
        $this->assertSame('unavailable', $client->getGstr2b('mumbai', '122026')->code);

        Http::fake(function (): void {
            throw new ConnectionException('https://api.whitebooks.in/authentication/authtoken?otp='.self::OTP.' token='.self::TOKEN);
        });
        $this->assertSame('timeout', $client->getGstr2b('mumbai', '122026')->code);

        $blob = implode("\n", $this->logged);
        $this->assertStringNotContainsString(self::OTP, $blob);
        $this->assertStringNotContainsString(self::TOKEN, $blob);
        $this->assertStringNotContainsString(self::SECRET, $blob);
        $this->assertStringContainsString('gst_compliance.timeout', $blob);
    }

    private function connect(string $location): void
    {
        $gstin = $location === 'delhi' ? self::DELHI_GSTIN : self::MUMBAI_GSTIN;
        app(GstComplianceSessionStore::class)->store($gstin, self::TOKEN, 'txn-live', 30);
    }

    private function captureLogs(): void
    {
        $this->logged = [];
        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }
}
