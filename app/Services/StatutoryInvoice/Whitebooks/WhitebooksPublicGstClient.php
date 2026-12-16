<?php

namespace App\Services\StatutoryInvoice\Whitebooks;

use App\Services\StatutoryInvoice\BuyerGstin;
use App\Services\StatutoryInvoice\Whitebooks\Data\PublicGstLookupResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Zero-OTP WhiteBooks public GST lookups.
 * Uses statutory e-invoice GSP client id, secret, and email. No GSTN OTP session.
 */
final class WhitebooksPublicGstClient
{
    public const SEARCH_PATH = '/public/search';

    public const PAN_PATH = '/public/searchbypan';

    public const RETURNS_PATH = '/public/rettrack';

    public function __construct(
        private readonly WhitebooksPublicGstResponseMapper $mapper,
    ) {}

    public static function isPublicFinancialYear(string $fy): bool
    {
        if (preg_match('/^(20\d{2})-(\d{2})$/', $fy, $matches) !== 1) {
            return false;
        }

        return (int) $matches[2] === ((int) $matches[1] + 1) % 100;
    }

    public function searchTaxpayer(string $gstin): PublicGstLookupResult
    {
        $normalized = BuyerGstin::normalize($gstin);
        if ($normalized === null || ! BuyerGstin::isValid($normalized)) {
            return PublicGstLookupResult::failure('invalid_gstin', 'Enter a valid 15-character GSTIN.');
        }

        $ready = $this->ready();
        if ($ready !== null) {
            return $ready;
        }

        $response = $this->get(self::SEARCH_PATH, [
            'email' => $this->email(),
            'gstin' => $normalized,
        ]);

        if ($response['error'] !== null) {
            return $response['error'];
        }

        return $this->mapper->mapTaxpayer($normalized, $response['body']);
    }

    public function searchByPan(string $pan, ?string $fy = null): PublicGstLookupResult
    {
        $normalized = strtoupper(preg_replace('/\s+/', '', trim($pan)) ?? '');
        if (preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $normalized) !== 1) {
            return PublicGstLookupResult::failure('invalid_pan', 'Enter a valid 10-character PAN.');
        }

        $financialYear = null;
        if ($fy !== null && trim($fy) !== '') {
            $financialYear = strtoupper(trim($fy));
            if (! self::isPublicFinancialYear($financialYear)) {
                return PublicGstLookupResult::failure('invalid_fy', 'Financial year must look like 2026-27.');
            }
        }

        $ready = $this->ready();
        if ($ready !== null) {
            return $ready;
        }

        $query = [
            'email' => $this->email(),
            'pan' => $normalized,
        ];
        if ($financialYear !== null) {
            $query['fy'] = $financialYear;
        }

        $response = $this->get(self::PAN_PATH, $query);
        if ($response['error'] !== null) {
            return $response['error'];
        }

        return $this->mapper->mapPan($normalized, $financialYear, $response['body']);
    }

    public function trackReturns(string $gstin, string $fy): PublicGstLookupResult
    {
        $normalized = BuyerGstin::normalize($gstin);
        if ($normalized === null || ! BuyerGstin::isValid($normalized)) {
            return PublicGstLookupResult::failure('invalid_gstin', 'Enter a valid 15-character GSTIN.');
        }

        $financialYear = strtoupper(trim($fy));
        if (! self::isPublicFinancialYear($financialYear)) {
            return PublicGstLookupResult::failure('invalid_fy', 'Financial year must look like 2026-27.');
        }

        $ready = $this->ready();
        if ($ready !== null) {
            return $ready;
        }

        $response = $this->get(self::RETURNS_PATH, [
            'email' => $this->email(),
            'gstin' => $normalized,
            'fy' => $financialYear,
        ]);

        if ($response['error'] !== null) {
            return $response['error'];
        }

        return $this->mapper->mapReturns($normalized, $financialYear, $response['body']);
    }

    private function ready(): ?PublicGstLookupResult
    {
        if (! $this->enabled()) {
            return PublicGstLookupResult::failure('unconfigured', 'GST lookup is turned off.');
        }

        if ($this->baseUrl() === '' || $this->clientId() === '' || $this->clientSecret() === '' || $this->email() === '') {
            return PublicGstLookupResult::failure('unconfigured', 'GST lookup is not configured.');
        }

        return null;
    }

    /**
     * @param  array<string, string>  $query
     * @return array{error: ?PublicGstLookupResult, body: array<string, mixed>}
     */
    private function get(string $path, array $query): array
    {
        $correlationId = (string) Str::uuid();

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->acceptJson()
                ->timeout($this->timeoutSeconds())
                ->withHeaders([
                    'client_id' => $this->clientId(),
                    'client_secret' => $this->clientSecret(),
                ])
                ->get($path, $query);

            if ($response->status() === 429) {
                return $this->transportError(PublicGstLookupResult::failure(
                    'rate_limited',
                    'WhiteBooks rate limit reached. Try again in a few minutes.',
                ));
            }

            if ($response->status() === 404) {
                return $this->transportError(PublicGstLookupResult::failure('not_found', 'No GST record was returned.'));
            }

            if ($response->status() === 408 || $response->status() >= 500) {
                return $this->transportError(PublicGstLookupResult::failure(
                    'unavailable',
                    'WhiteBooks is unavailable right now. Try again later.',
                ));
            }

            if ($response->status() < 200 || $response->status() >= 300) {
                return $this->transportError(PublicGstLookupResult::failure(
                    'unavailable',
                    'WhiteBooks could not complete this lookup.',
                ));
            }

            $body = $response->json();
            if (! is_array($body)) {
                return $this->transportError($this->malformed());
            }

            return ['error' => null, 'body' => $body];
        } catch (ConnectionException $exception) {
            Log::notice('public_gst_lookup.timeout', [
                'path' => $path,
                'correlation_id' => $correlationId,
                'exception' => $exception::class,
            ]);

            return $this->transportError(PublicGstLookupResult::failure(
                'timeout',
                'WhiteBooks did not respond in time. Try again.',
            ));
        } catch (Throwable $exception) {
            Log::warning('public_gst_lookup.error', [
                'path' => $path,
                'correlation_id' => $correlationId,
                'exception' => $exception::class,
            ]);

            return $this->transportError(PublicGstLookupResult::failure(
                'unavailable',
                'WhiteBooks could not complete this lookup.',
            ));
        }
    }

    /**
     * @return array{error: PublicGstLookupResult, body: array<string, mixed>}
     */
    private function transportError(PublicGstLookupResult $error): array
    {
        return ['error' => $error, 'body' => []];
    }

    private function malformed(): PublicGstLookupResult
    {
        return PublicGstLookupResult::failure(
            'malformed',
            'WhiteBooks returned a response Desk could not read.',
        );
    }

    private function enabled(): bool
    {
        return (bool) config('statutory_invoices.public_gst_lookup.enabled', false);
    }

    private function baseUrl(): string
    {
        $base = config('statutory_invoices.einvoice.gsp_base_url');

        return is_string($base) ? rtrim(trim($base), '/') : '';
    }

    private function clientId(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_client_id');

        return is_string($value) ? trim($value) : '';
    }

    private function clientSecret(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_client_secret');

        return is_string($value) ? trim($value) : '';
    }

    private function email(): string
    {
        $value = config('statutory_invoices.einvoice.gsp_email');

        return is_string($value) ? trim($value) : '';
    }

    private function timeoutSeconds(): int
    {
        return max(1, (int) config('statutory_invoices.einvoice.timeout_seconds', 30));
    }
}
