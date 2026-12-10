<?php

namespace Tests\Unit\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
        ]);
    }

    public function test_send_text_posts_graph_payload_and_persists_outbound_row(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUTBOUND1']],
            ], 200),
        ]);

        $record = app(WhatsAppCloudClient::class)->sendText('9876543210', 'Smoke test');

        $this->assertInstanceOf(WhatsAppCloudMessage::class, $record);
        $this->assertSame('wamid.OUTBOUND1', $record->wamid);
        $this->assertSame('outbound', $record->direction);
        $this->assertSame('sent', $record->delivery_status);
        $this->assertSame('Smoke test', $record->body);

        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return $request->url() === 'https://graph.facebook.com/v25.0/555666777/messages'
                && ($json['messaging_product'] ?? null) === 'whatsapp'
                && ($json['type'] ?? null) === 'text'
                && ($json['to'] ?? null) === '919876543210'
                && ($json['text']['body'] ?? null) === 'Smoke test';
        });
    }
}