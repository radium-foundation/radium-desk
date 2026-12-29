<?php

namespace App\Services\HardwareFulfilment;

use App\Contracts\HardwareFulfilment\BoxFulfilmentCallbackGateway;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentCallbackRequest;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentCallbackResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Posts the already-signed callback to radiumbox.com `POST /api/desk/fulfilment-status`.
 * The raw body is sent byte for byte because the HMAC covers it.
 */
final class HttpBoxFulfilmentCallbackGateway implements BoxFulfilmentCallbackGateway
{
    public const ENDPOINT_PATH = '/api/desk/fulfilment-status';

    public static function isConfigured(): bool
    {
        return (bool) config('hardware_fulfilment.callback.enabled', false)
            && trim((string) config('hardware_fulfilment.callback.url', '')) !== ''
            && trim((string) config('hardware_fulfilment.callback.secret', '')) !== '';
    }

    public function provider(): string
    {
        return 'http';
    }

    public function send(HardwareFulfilmentCallbackRequest $request): HardwareFulfilmentCallbackResult
    {
        $endpoint = $this->endpoint($request->url);
        if ($endpoint === null) {
            return new HardwareFulfilmentCallbackResult(
                status: 'rejected',
                accepted: false,
                retryable: false,
                error: 'Callback URL must be an absolute http(s) URL.',
            );
        }

        $timeout = max(1, (int) config('hardware_fulfilment.callback.timeout_seconds', 10));

        try {
            $response = Http::acceptJson()
                ->withHeaders($request->headers)
                ->withoutRedirecting()
                ->connectTimeout(min(5, $timeout))
                ->timeout($timeout)
                ->withBody($request->rawBody, 'application/json')
                ->post($endpoint);
        } catch (ConnectionException $exception) {
            return new HardwareFulfilmentCallbackResult(
                status: 'timeout',
                accepted: false,
                retryable: true,
                error: Str::limit('Connection failed: '.$exception->getMessage(), 300),
            );
        }

        $status = $response->status();

        if ($response->successful()) {
            // Only the storefront acknowledgement counts; any other 2xx page is not delivery.
            if ($response->json('status') === 'ok') {
                return new HardwareFulfilmentCallbackResult(
                    status: 'accepted',
                    accepted: true,
                    retryable: false,
                    httpStatus: $status,
                );
            }

            return new HardwareFulfilmentCallbackResult(
                status: 'retryable',
                accepted: false,
                retryable: true,
                httpStatus: $status,
                error: 'HTTP '.$status.' without a storefront acknowledgement.',
            );
        }

        $retryable = $status >= 500 || in_array($status, [408, 425, 429], true);

        return new HardwareFulfilmentCallbackResult(
            status: $retryable ? 'retryable' : 'rejected',
            accepted: false,
            retryable: $retryable,
            httpStatus: $status,
            error: $this->describe($response),
        );
    }

    private function endpoint(string $url): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === '') {
            return null;
        }

        if (trim((string) ($parts['path'] ?? ''), '/') === '' && ! isset($parts['query'])) {
            return rtrim($url, '/').self::ENDPOINT_PATH;
        }

        return $url;
    }

    private function describe(Response $response): string
    {
        $detail = [];
        foreach (['status', 'error'] as $key) {
            $value = $response->json($key);
            if (is_string($value) && trim($value) !== '') {
                $detail[] = trim($value);
            }
        }

        $message = 'HTTP '.$response->status();

        return $detail === [] ? $message : Str::limit($message.' '.implode(': ', $detail), 300);
    }
}
