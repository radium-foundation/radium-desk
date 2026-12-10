<?php

namespace Tests\Unit\WhatsAppCloud;

use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Storage\CloudflareR2Client;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class WhatsAppCloudClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'r2.endpoint' => 'https://abc123.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'TESTACCESSKEY',
            'r2.secret_access_key' => 'TESTSECRETKEY',
            'r2.region' => 'auto',
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_send_text_posts_graph_payload_and_persists_outbound_row(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUTBOUND1']],
            ], 200),
        ]);

        $agent = User::factory()->create();
        $record = app(WhatsAppCloudClient::class)->sendText('9876543210', 'Smoke test', sentByUserId: $agent->id);

        $this->assertInstanceOf(WhatsAppCloudMessage::class, $record);
        $this->assertSame('wamid.OUTBOUND1', $record->wamid);
        $this->assertSame($agent->id, $record->sent_by_user_id);
        $this->assertFalse($record->is_auto_reply);

        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return $request->url() === 'https://graph.facebook.com/v25.0/555666777/messages'
                && ($json['type'] ?? null) === 'text'
                && ($json['to'] ?? null) === '919876543210';
        });
    }

    public function test_send_template_builds_body_document_header_and_url_button_components(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.TPL1']],
            ], 200),
        ]);

        app(WhatsAppCloudClient::class)->sendTemplate(
            '9876543210',
            'support_invoice',
            'en_US',
            bodyParameters: ['Ravi', 'RD-100'],
            documentHeader: ['link' => 'https://example.com/invoice.pdf', 'filename' => 'invoice.pdf'],
            urlButtonParameters: ['track-abc'],
        );

        Http::assertSent(function ($request): bool {
            $json = $request->data();
            $components = $json['template']['components'] ?? [];

            return ($json['type'] ?? null) === 'template'
                && ($json['template']['name'] ?? null) === 'support_invoice'
                && ($components[0]['type'] ?? null) === 'header'
                && ($components[0]['parameters'][0]['type'] ?? null) === 'document'
                && ($components[1]['type'] ?? null) === 'body'
                && ($components[1]['parameters'][0]['text'] ?? null) === 'Ravi'
                && ($components[2]['type'] ?? null) === 'button'
                && ($components[2]['sub_type'] ?? null) === 'url'
                && ($components[2]['index'] ?? null) === '0'
                && ($components[2]['parameters'][0]['text'] ?? null) === 'track-abc';
        });

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.TPL1',
            'message_type' => 'template',
            'direction' => 'outbound',
        ]);
    }

    public function test_list_approved_templates_requests_waba_message_templates_endpoint(): void
    {
        config(['whatsapp_cloud.waba_id' => 'waba-list-1']);

        Http::fake([
            'graph.facebook.com/v25.0/waba-list-1/message_templates*' => Http::response([
                'data' => [
                    [
                        'name' => 'hello_world',
                        'language' => 'en_US',
                        'category' => 'UTILITY',
                        'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Hello World']],
                    ],
                ],
            ], 200),
        ]);

        $rows = app(WhatsAppCloudClient::class)->listApprovedTemplates();

        $this->assertCount(1, $rows);
        $this->assertSame('hello_world', $rows[0]['name']);
        $this->assertSame('en_US', $rows[0]['language']);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/waba-list-1/message_templates')
                && str_contains($request->url(), 'status=APPROVED')
                && str_contains($request->url(), 'fields=name,language,category,status,components');
        });
    }

    public function test_send_media_uploads_to_meta_media_endpoint_messages_and_r2(): void
    {
        $this->mock(CloudflareR2Client::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('putObject')
                ->once()
                ->withArgs(function (string $key, string $bytes, string $mime): bool {
                    return str_starts_with($key, 'whatsapp-cloud/outbound/')
                        && $bytes === '%PDF-test-bytes%'
                        && $mime === 'application/pdf';
                });
        });

        Http::fake([
            'graph.facebook.com/v25.0/555666777/media' => Http::response(['id' => 'meta-media-99'], 200),
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.MEDIA1']],
            ], 200),
        ]);

        $agent = User::factory()->create();

        $record = app(WhatsAppCloudClient::class)->sendMedia(
            '9876543210',
            'document',
            '%PDF-test-bytes%',
            'application/pdf',
            'warranty.pdf',
            sentByUserId: $agent->id,
        );

        $this->assertSame('wamid.MEDIA1', $record->wamid);
        $this->assertSame('meta-media-99', $record->media_id);
        $this->assertSame('synced', $record->media_status);
        $this->assertSame($agent->id, $record->sent_by_user_id);
        $this->assertNotNull($record->media_r2_key);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/media'));
        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return str_contains($request->url(), '/messages')
                && ($json['type'] ?? null) === 'document'
                && ($json['document']['id'] ?? null) === 'meta-media-99';
        });
    }
}