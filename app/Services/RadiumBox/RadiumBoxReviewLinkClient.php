<?php

namespace App\Services\RadiumBox;

use App\Services\Customer360\ProductReviewLinkAllowlist;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RadiumBoxReviewLinkClient
{
    public function __construct(
        private readonly ProductReviewLinkAllowlist $allowlist,
    ) {}

    public function isConfigured(): bool
    {
        $config = config('order_lookup.spokes.radiumbox_com', []);

        return (bool) ($config['enabled'] ?? false)
            && $this->token() !== ''
            && $this->baseUrl() !== null;
    }

    /**
     * @return array{
     *     status: 'ok'|'not_found'|'unavailable',
     *     message: ?string,
     *     order_code: ?string,
     *     products: list<array{
     *         product_id: string,
     *         product_name: string,
     *         signed_review_url: ?string,
     *         review_submitted: bool,
     *         rating: ?int
     *     }>
     * }
     */
    public function fetch(string $orderCode): array
    {
        if (! $this->isConfigured()) {
            return $this->unavailable('Review links are not configured.');
        }

        $baseUrl = $this->baseUrl();
        if ($baseUrl === null) {
            return $this->unavailable('Review links are not configured.');
        }

        $orderCode = trim($orderCode);

        try {
            $request = Http::baseUrl($baseUrl)
                ->acceptJson()
                ->withToken($this->token())
                ->withoutRedirecting()
                ->connectTimeout((int) config('order_lookup.spokes.radiumbox_com.connect_timeout_seconds', 3))
                ->timeout((int) config('order_lookup.spokes.radiumbox_com.timeout_seconds', 8));

            $host = trim((string) config('order_lookup.spokes.radiumbox_com.host', ''));
            if ($host !== '') {
                $request = $request->withHeaders(['Host' => $host]);
            }

            $response = $request->get('/api/integrations/v1/orders/'.rawurlencode($orderCode).'/review-links');

            if ($response->status() === 404) {
                return [
                    'status' => 'not_found',
                    'message' => 'Order not found',
                    'order_code' => null,
                    'products' => [],
                ];
            }

            if (! $response->successful()) {
                return $this->unavailable('Review links are temporarily unavailable.');
            }

            $payload = $response->json();
            if (! is_array($payload)) {
                return $this->unavailable('Review links are temporarily unavailable.');
            }

            $returnedCode = trim((string) ($payload['order_code'] ?? ''));
            if ($returnedCode !== '' && strcasecmp($returnedCode, $orderCode) !== 0) {
                return $this->unavailable('Review links are temporarily unavailable.');
            }

            return [
                'status' => 'ok',
                'message' => null,
                'order_code' => $returnedCode !== '' ? $returnedCode : $orderCode,
                'products' => $this->products(is_array($payload['products'] ?? null) ? $payload['products'] : []),
            ];
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('radiumbox.review_links.unavailable', [
                'order_code' => $orderCode,
                'error' => $exception::class,
            ]);

            return $this->unavailable('Review links are temporarily unavailable.');
        } catch (Throwable $exception) {
            Log::warning('radiumbox.review_links.failed', [
                'order_code' => $orderCode,
                'error' => $exception::class,
            ]);

            return $this->unavailable('Review links are temporarily unavailable.');
        }
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array{
     *     product_id: string,
     *     product_name: string,
     *     signed_review_url: ?string,
     *     review_submitted: bool,
     *     rating: ?int
     * }>
     */
    private function products(array $rows): array
    {
        $products = [];

        foreach (array_slice($rows, 0, 20) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $productId = trim((string) ($row['product_id'] ?? ''));
            if ($productId === '') {
                continue;
            }

            $url = trim((string) ($row['signed_review_url'] ?? ''));
            $allowedUrl = $this->allowlist->allows($url) ? $url : null;

            $products[] = [
                'product_id' => $productId,
                'product_name' => trim((string) ($row['product_name'] ?? '')) ?: 'Product',
                'signed_review_url' => $allowedUrl,
                'review_submitted' => ($row['review_submitted'] ?? false) === true,
                'rating' => $this->rating($row),
            ];
        }

        return $products;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function rating(array $row): ?int
    {
        if (($row['review_submitted'] ?? false) !== true) {
            return null;
        }

        $candidates = [
            $row['rating'] ?? null,
            $row['stars'] ?? null,
            $row['review_rating'] ?? null,
            is_array($row['review'] ?? null) ? ($row['review']['rating'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_numeric($candidate)) {
                continue;
            }

            $rating = (int) $candidate;
            if ($rating >= 1 && $rating <= 5) {
                return $rating;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     status: 'unavailable',
     *     message: string,
     *     order_code: null,
     *     products: array{}
     * }
     */
    private function unavailable(string $message): array
    {
        return [
            'status' => 'unavailable',
            'message' => $message,
            'order_code' => null,
            'products' => [],
        ];
    }

    private function token(): string
    {
        return trim((string) config('order_lookup.spokes.radiumbox_com.token', ''));
    }

    private function baseUrl(): ?string
    {
        $baseUrl = rtrim((string) config('order_lookup.spokes.radiumbox_com.base_url', ''), '/');
        if ($baseUrl === '') {
            return null;
        }

        $parsed = parse_url($baseUrl);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);

        if ($scheme === 'https' || ($scheme === 'http' && $isLoopback)) {
            return $baseUrl;
        }

        return null;
    }
}
