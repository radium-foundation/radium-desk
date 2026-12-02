<?php

namespace Tests\Feature\Shipping;

use App\Services\Shipping\HttpShiprocketGateway;
use App\Services\Shipping\ShiprocketNonRetryableException;
use App\Services\Shipping\ShiprocketRetryableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpShiprocketManifestPrintTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shipping.base_url' => 'https://apiv2.shiprocket.in/v1/external',
            'shipping.api_email' => 'ship@example.test',
            'shipping.api_password' => 'secret',
            'shipping.timeout_seconds' => 2,
            'shipping.connect_timeout_seconds' => 1,
            'shipping.token_ttl_seconds' => 86400,
            'shipping.token_expiry_margin_seconds' => 120,
            'shipping.auth_connect_retries' => 0,
        ]);

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_print_manifest_batch_posts_order_ids_and_parses_manifest_url(): void
    {
        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/auth/login' => Http::response(['token' => 'tok-1'], 200),
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'manifest_url' => 'https://sr-cdn.shiprocket.in/consolidated.pdf',
            ], 200),
        ]);

        $result = (new HttpShiprocketGateway)->printManifestBatch([' 00123 ', '456']);

        $this->assertSame('https://sr-cdn.shiprocket.in/consolidated.pdf', $result['manifest_url']);

        Http::assertSent(function ($request): bool {
            return str_ends_with($request->url(), '/manifests/print')
                && $request->method() === 'POST'
                && $request['order_ids'] === [123, 456];
        });
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/manifests/generate')
            || str_contains($request->url(), '/courier/generate/pickup')
            || str_contains($request->url(), '/orders/create'));
    }

    public function test_print_manifest_batch_reads_nested_manifest_url(): void
    {
        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/auth/login' => Http::response(['token' => 'tok-1'], 200),
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'payload' => [
                    'manifest_url' => 'https://sr-cdn.shiprocket.in/nested.pdf',
                ],
            ], 200),
        ]);

        $result = (new HttpShiprocketGateway)->printManifestBatch([99]);

        $this->assertSame('https://sr-cdn.shiprocket.in/nested.pdf', $result['manifest_url']);
    }

    public function test_print_manifest_batch_rejects_empty_invalid_and_duplicate_ids_without_http(): void
    {
        Http::fake();

        $gateway = new HttpShiprocketGateway;

        try {
            $gateway->printManifestBatch([]);
            $this->fail('Empty order ids should fail closed.');
        } catch (ShiprocketNonRetryableException $exception) {
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }

        try {
            $gateway->printManifestBatch(['RDE318421', '12.5']);
            $this->fail('Non-numeric order ids should fail closed.');
        } catch (ShiprocketNonRetryableException $exception) {
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }

        try {
            $gateway->printManifestBatch(['0101', 101]);
            $this->fail('Duplicate order ids should fail closed.');
        } catch (ShiprocketNonRetryableException $exception) {
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_print_manifest_batch_fails_closed_without_manifest_url(): void
    {
        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/auth/login' => Http::response(['token' => 'tok-1'], 200),
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'message' => 'Manifest not generated',
            ], 200),
        ]);

        $this->expectException(ShiprocketNonRetryableException::class);
        $this->expectExceptionMessage('Shiprocket did not return a manifest URL.');

        (new HttpShiprocketGateway)->printManifestBatch([99]);
    }

    public function test_print_manifest_batch_fails_closed_on_malformed_response(): void
    {
        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/auth/login' => Http::response(['token' => 'tok-1'], 200),
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response('not-json', 200, [
                'Content-Type' => 'text/plain',
            ]),
        ]);

        $this->expectException(ShiprocketNonRetryableException::class);

        (new HttpShiprocketGateway)->printManifestBatch([99]);
    }

    public function test_print_manifest_batch_fails_closed_on_provider_error(): void
    {
        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/auth/login' => Http::response(['token' => 'tok-1'], 200),
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'message' => 'Unable to print manifest',
            ], 422),
        ]);

        try {
            (new HttpShiprocketGateway)->printManifestBatch([99]);
            $this->fail('Provider errors should fail closed.');
        } catch (ShiprocketNonRetryableException $exception) {
            $this->assertStringNotContainsString('secret', $exception->getMessage());
            $this->assertStringNotContainsString('tok-1', $exception->getMessage());
        }

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/manifests/generate'));
    }

    public function test_print_manifest_batch_fails_closed_on_retryable_provider_status(): void
    {
        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/auth/login' => Http::response(['token' => 'tok-1'], 200),
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'message' => 'busy',
            ], 503),
        ]);

        $this->expectException(ShiprocketRetryableException::class);

        (new HttpShiprocketGateway)->printManifestBatch([99]);
    }
}
