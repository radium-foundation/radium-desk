<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SyncWhatsAppCloudMediaJob;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncWhatsAppCloudMediaJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'token-test',
            'whatsapp_cloud.max_media_bytes' => 26214400,
            'whatsapp_cloud.video_retention_days' => 75,
            'r2.endpoint' => 'https://accountid.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'keyid',
            'r2.secret_access_key' => 'secretkey',
            'r2.region' => 'auto',
        ]);
    }

    public function test_job_syncs_media_to_r2_and_updates_row(): void
    {
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.VID1',
            'phone_number_id' => '100',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'video',
            'media_id' => 'meta-media-99',
            'media_status' => 'pending',
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/meta-media-99' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=meta-media-99',
                'mime_type' => 'video/mp4',
                'file_size' => 5,
            ], 200),
            'lookaside.fbsbx.com/*' => Http::response('12345', 200, ['Content-Type' => 'video/mp4']),
            'accountid.r2.cloudflarestorage.com/*' => Http::response('', 200),
        ]);

        (new SyncWhatsAppCloudMediaJob($message->id))->handle(app(\App\Services\Storage\CloudflareR2Client::class));

        $message->refresh();
        $this->assertSame('synced', $message->media_status);
        $this->assertSame(5, $message->media_size_bytes);
        $this->assertNotNull($message->media_r2_key);
        $this->assertStringStartsWith('whatsapp/', $message->media_r2_key);
        $this->assertNotNull($message->media_expires_at);
    }
}