<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\Amazon\AmazonSpApiClient;
use App\Services\Finance\Amazon\AmazonSpApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AmazonSpApiClientTest extends TestCase
{
    private const ACCESS_TOKEN = 'amazon-access-token-must-not-leak';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'amazon_sp_api.enabled' => true,
            'amazon_sp_api.client_id' => 'desk-amazon-client',
            'amazon_sp_api.client_secret' => 'desk-amazon-secret',
            'amazon_sp_api.refresh_token' => 'desk-amazon-refresh',
            'amazon_sp_api.marketplace_id' => 'A21TJRUUN4KGV',
            'amazon_sp_api.endpoint' => 'https://sellingpartnerapi-eu.amazon.com',
            'amazon_sp_api.lwa_token_url' => 'https://api.amazon.com/auth/o2/token',
            'amazon_sp_api.timeout_seconds' => 5,
        ]);
    }

    public function test_lwa_token_is_fetched_and_reused_from_cache(): void
    {
        Http::fake([
            'https://api.amazon.com/auth/o2/token' => Http::response([
                'access_token' => self::ACCESS_TOKEN,
                'expires_in' => 3600,
                'token_type' => 'bearer',
            ]),
        ]);

        $client = app(AmazonSpApiClient::class);

        $this->assertSame(self::ACCESS_TOKEN, $client->getAccessToken());
        $this->assertSame(self::ACCESS_TOKEN, $client->getAccessToken());
        $this->assertSame(self::ACCESS_TOKEN, Cache::get(AmazonSpApiClient::TOKEN_CACHE_KEY));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.amazon.com/auth/o2/token'
                && $request['grant_type'] === 'refresh_token'
                && $request['client_id'] === 'desk-amazon-client';
        });
    }

    public function test_settlement_report_list_uses_eu_endpoint_and_access_token_header(): void
    {
        Http::fake([
            'https://api.amazon.com/auth/o2/token' => Http::response([
                'access_token' => self::ACCESS_TOKEN,
                'expires_in' => 3600,
            ]),
            'https://sellingpartnerapi-eu.amazon.com/reports/2021-06-30/reports*' => Http::response([
                'reports' => [
                    [
                        'reportId' => 'REP-1',
                        'processingStatus' => 'DONE',
                        'reportDocumentId' => 'DOC-1',
                    ],
                ],
            ]),
        ]);

        $reports = app(AmazonSpApiClient::class)->listSettlementReports(Carbon::parse('2026-09-01T00:00:00Z'));

        $this->assertCount(1, $reports);
        $this->assertSame('REP-1', $reports[0]['reportId']);

        Http::assertSent(function ($request) {
            if (! str_starts_with($request->url(), 'https://sellingpartnerapi-eu.amazon.com/reports/2021-06-30/reports')) {
                return false;
            }

            return $request->hasHeader('x-amz-access-token', self::ACCESS_TOKEN)
                && str_contains($request->url(), 'GET_V2_SETTLEMENT_REPORT_DATA_FLAT_FILE_V2');
        });
    }

    public function test_gzip_report_document_is_downloaded_and_decompressed(): void
    {
        $plain = "settlement-id\tcurrency\nABC\tINR\n";
        Http::fake([
            'https://example-amazon-docs.test/report.gz' => Http::response(gzencode($plain), 200),
        ]);

        $contents = app(AmazonSpApiClient::class)->downloadReportDocumentContent([
            'url' => 'https://example-amazon-docs.test/report.gz',
            'compressionAlgorithm' => 'GZIP',
        ]);

        $this->assertSame($plain, $contents);
    }

    public function test_http_429_is_retried_until_success(): void
    {
        Http::fake([
            'https://api.amazon.com/auth/o2/token' => Http::sequence()
                ->push(['message' => 'slow down'], 429)
                ->push([
                    'access_token' => self::ACCESS_TOKEN,
                    'expires_in' => 3600,
                ], 200),
        ]);

        $token = app(AmazonSpApiClient::class)->getAccessToken();

        $this->assertSame(self::ACCESS_TOKEN, $token);
        Http::assertSentCount(2);
    }

    public function test_disabled_or_unconfigured_client_fails_gracefully(): void
    {
        config(['amazon_sp_api.enabled' => false]);
        $client = app(AmazonSpApiClient::class);
        $this->assertFalse($client->isConfigured());

        try {
            $client->getAccessToken();
            $this->fail('Disabled client should not exchange tokens.');
        } catch (AmazonSpApiException $exception) {
            $this->assertStringContainsString('disabled', strtolower($exception->getMessage()));
            $this->assertStringNotContainsString('desk-amazon-secret', $exception->getMessage());
            $this->assertStringNotContainsString('desk-amazon-refresh', $exception->getMessage());
        }

        config([
            'amazon_sp_api.enabled' => true,
            'amazon_sp_api.client_secret' => '',
        ]);
        $client = app(AmazonSpApiClient::class);
        $this->assertFalse($client->isConfigured());

        $this->expectException(AmazonSpApiException::class);
        $this->expectExceptionMessage('not configured');
        $client->getAccessToken();
    }
}
