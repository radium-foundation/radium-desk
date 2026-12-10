<?php

namespace Tests\Unit\Storage;

use App\Services\Storage\CloudflareR2Client;
use Tests\TestCase;

class CloudflareR2ClientTest extends TestCase
{
    public function test_is_configured_requires_all_credentials(): void
    {
        config([
            'r2.endpoint' => '',
            'r2.bucket' => 'bucket',
            'r2.access_key_id' => 'key',
            'r2.secret_access_key' => 'secret',
        ]);

        $client = new CloudflareR2Client;
        $this->assertFalse($client->isConfigured());
    }

    public function test_presigned_get_url_has_sigv4_query_shape(): void
    {
        config([
            'r2.endpoint' => 'https://abc123.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'TESTACCESSKEY',
            'r2.secret_access_key' => 'TESTSECRETKEY',
            'r2.region' => 'auto',
        ]);

        $client = new CloudflareR2Client;
        $url = $client->presignedGetUrl('whatsapp/2026/12/wamid.TEST.jpg', 900);

        $this->assertStringStartsWith(
            'https://abc123.r2.cloudflarestorage.com/radium-desk-private/whatsapp/2026/12/wamid.TEST.jpg?',
            $url,
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('AWS4-HMAC-SHA256', $query['X-Amz-Algorithm'] ?? null);
        $this->assertStringContainsString('TESTACCESSKEY/', $query['X-Amz-Credential'] ?? '');
        $this->assertSame('900', $query['X-Amz-Expires'] ?? null);
        $this->assertSame('host', $query['X-Amz-SignedHeaders'] ?? null);
        $this->assertNotEmpty($query['X-Amz-Signature'] ?? null);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($query['X-Amz-Signature'] ?? ''));
    }
}