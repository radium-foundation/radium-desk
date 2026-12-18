<?php

namespace App\Services\Finance\Amazon;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AmazonSpApiClient
{
    public const TOKEN_CACHE_KEY = 'amazon_sp_api:lwa_access_token';

    private const MAX_ATTEMPTS = 3;

    public function isConfigured(): bool
    {
        return (bool) config('amazon_sp_api.enabled')
            && $this->filled((string) config('amazon_sp_api.client_id'))
            && $this->filled((string) config('amazon_sp_api.client_secret'))
            && $this->filled((string) config('amazon_sp_api.refresh_token'));
    }

    public function getAccessToken(bool $forceRefresh = false): string
    {
        $this->assertConfigured();

        if (! $forceRefresh) {
            $cached = Cache::get(self::TOKEN_CACHE_KEY);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $response = $this->sendWithRetry(
            fn () => Http::asForm()
                ->timeout($this->timeout())
                ->acceptJson()
                ->post((string) config('amazon_sp_api.lwa_token_url'), [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => (string) config('amazon_sp_api.refresh_token'),
                    'client_id' => (string) config('amazon_sp_api.client_id'),
                    'client_secret' => (string) config('amazon_sp_api.client_secret'),
                ]),
            'LWA token exchange',
        );

        $payload = $response->json();
        $token = is_array($payload) ? (string) ($payload['access_token'] ?? '') : '';
        if ($token === '') {
            throw new AmazonSpApiException('Amazon LWA token exchange did not return an access token.');
        }

        $expiresIn = is_array($payload) ? (int) ($payload['expires_in'] ?? 3600) : 3600;
        $ttlSeconds = max(60, min(55 * 60, $expiresIn - 300));
        Cache::put(self::TOKEN_CACHE_KEY, $token, $ttlSeconds);

        return $token;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSettlementReports(CarbonInterface $createdSince, int $pageSize = 25): array
    {
        $this->assertConfigured();

        $reports = [];
        $query = [
            'reportTypes' => 'GET_V2_SETTLEMENT_REPORT_DATA_FLAT_FILE_V2',
            'processingStatuses' => 'DONE',
            'marketplaceIds' => (string) config('amazon_sp_api.marketplace_id'),
            'createdSince' => $createdSince->clone()->utc()->toIso8601String(),
            'pageSize' => max(1, min(100, $pageSize)),
        ];

        do {
            $response = $this->spApiGet('/reports/2021-06-30/reports', $query);
            $payload = $response->json();
            $page = is_array($payload) ? ($payload['reports'] ?? []) : [];
            if (is_array($page)) {
                foreach ($page as $report) {
                    if (is_array($report)) {
                        $reports[] = $report;
                    }
                }
            }

            $nextToken = is_array($payload) ? ($payload['nextToken'] ?? null) : null;
            $query = is_string($nextToken) && $nextToken !== ''
                ? ['nextToken' => $nextToken]
                : [];
        } while ($query !== []);

        return $reports;
    }

    /**
     * @return array<string, mixed>
     */
    public function getReportDocument(string $reportDocumentId): array
    {
        $this->assertConfigured();

        $response = $this->spApiGet('/reports/2021-06-30/documents/'.rawurlencode($reportDocumentId));
        $payload = $response->json();

        if (! is_array($payload) || ! isset($payload['url']) || ! is_string($payload['url']) || $payload['url'] === '') {
            throw new AmazonSpApiException('Amazon report document metadata is missing a download URL.');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $documentMeta
     */
    public function downloadReportDocumentContent(array $documentMeta): string
    {
        $url = (string) ($documentMeta['url'] ?? '');
        if ($url === '') {
            throw new AmazonSpApiException('Amazon report document is missing a download URL.');
        }

        $response = $this->sendWithRetry(
            fn () => Http::timeout($this->timeout())->get($url),
            'report document download',
        );

        $body = $response->body();
        $algorithm = strtoupper((string) ($documentMeta['compressionAlgorithm'] ?? ''));
        if ($algorithm === 'GZIP') {
            $decoded = @gzdecode($body);
            if ($decoded === false) {
                throw new AmazonSpApiException('Amazon report document GZIP payload could not be decompressed.');
            }

            return $decoded;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function spApiGet(string $path, array $query = []): Response
    {
        $url = rtrim((string) config('amazon_sp_api.endpoint'), '/').$path;

        return $this->sendWithRetry(
            fn () => Http::timeout($this->timeout())
                ->acceptJson()
                ->withHeaders([
                    'x-amz-access-token' => $this->getAccessToken(),
                ])
                ->get($url, $query),
            'SP-API GET '.$path,
        );
    }

    /**
     * @param  callable(): Response  $sender
     */
    private function sendWithRetry(callable $sender, string $operation): Response
    {
        $attempt = 0;
        $lastStatus = null;

        while ($attempt < self::MAX_ATTEMPTS) {
            $attempt++;

            try {
                $response = $sender();
            } catch (Throwable $exception) {
                Log::warning('Amazon SP-API request failed.', [
                    'operation' => $operation,
                    'attempt' => $attempt,
                    'error' => $exception->getMessage(),
                ]);

                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw new AmazonSpApiException('Amazon SP-API '.$operation.' failed.', 0, $exception);
                }

                $this->backoff($attempt);

                continue;
            }

            $lastStatus = $response->status();
            if (in_array($lastStatus, [429, 503], true) && $attempt < self::MAX_ATTEMPTS) {
                Log::warning('Amazon SP-API retryable response.', [
                    'operation' => $operation,
                    'attempt' => $attempt,
                    'status' => $lastStatus,
                ]);
                $this->backoff($attempt);

                continue;
            }

            if ($response->failed()) {
                Log::warning('Amazon SP-API request returned an error.', [
                    'operation' => $operation,
                    'status' => $lastStatus,
                ]);

                throw new AmazonSpApiException('Amazon SP-API '.$operation.' failed with HTTP '.$lastStatus.'.');
            }

            return $response;
        }

        throw new AmazonSpApiException('Amazon SP-API '.$operation.' failed with HTTP '.($lastStatus ?? 'unknown').'.');
    }

    private function backoff(int $attempt): void
    {
        if (app()->environment('testing')) {
            return;
        }

        usleep(250_000 * $attempt);
    }

    private function assertConfigured(): void
    {
        if (! (bool) config('amazon_sp_api.enabled')) {
            throw new AmazonSpApiException('Amazon SP-API integration is disabled.');
        }

        if (! $this->isConfigured()) {
            throw new AmazonSpApiException('Amazon SP-API credentials are not configured.');
        }
    }

    private function timeout(): int
    {
        return max(5, (int) config('amazon_sp_api.timeout_seconds', 30));
    }

    private function filled(string $value): bool
    {
        return trim($value) !== '';
    }
}
