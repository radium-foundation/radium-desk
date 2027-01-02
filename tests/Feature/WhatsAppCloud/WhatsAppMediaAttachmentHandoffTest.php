<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\Order;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use App\Services\WhatsAppCloud\WhatsAppMediaAutoReadService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppMediaAttachmentHandoffTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        Cache::flush();

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.offline_auto_reply_enabled' => false,
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_phase' => 'phase_2',
            'whatsapp_cloud.qa_auto_reply_max_per_thread_24h' => 5,
            'whatsapp_cloud.media_auto_read.enabled' => true,
        ]);
    }

    public function test_error_screenshot_handoff_uses_tailored_english_reply(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]], 200),
        ]);
        Order::factory()->create(['customer_phone' => '9876543210']);

        $message = $this->mediaInbound([
            'summary' => 'Windows error screen',
            'attachment_type' => 'error_screenshot',
            'order_codes' => [],
            'serial_numbers' => [],
            'resolved_order_code' => null,
        ]);

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));

        $body = (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('error screenshot', strtolower($body));
        $this->assertStringNotContainsString('Thanks for sharing the details', $body);
    }

    public function test_payment_proof_handoff_uses_hindi_when_customer_wrote_hindi(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT2']]], 200),
        ]);
        Order::factory()->create(['customer_phone' => '9876543210']);

        $message = $this->mediaInbound([
            'summary' => 'UPI receipt',
            'attachment_type' => 'payment_proof',
            'order_codes' => [],
            'serial_numbers' => [],
            'resolved_order_code' => null,
        ], body: 'मेरा पेमेंट प्रूफ');

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));

        $body = (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('पेमेंट स्क्रीनशॉट', $body);
    }

    public function test_device_serial_handoff_quotes_single_serial(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT3']]], 200),
        ]);
        Order::factory()->create(['customer_phone' => '9876543210']);

        $message = $this->mediaInbound([
            'summary' => 'Device back label',
            'attachment_type' => 'device_serial',
            'order_codes' => [],
            'serial_numbers' => ['10500999'],
            'resolved_order_code' => null,
        ]);

        app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message);

        $body = (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('10500999', $body);
        $this->assertStringContainsString('help you need', strtolower($body));
    }

    public function test_handoff_suppressed_when_order_lookup_already_replied(): void
    {
        Http::fake();
        Order::factory()->create(['customer_phone' => '9876543210']);

        $message = $this->mediaInbound([
            'summary' => 'Invoice',
            'attachment_type' => 'invoice_or_order',
            'order_codes' => ['RDS22198'],
            'serial_numbers' => [],
            'resolved_order_code' => null,
            'order_lookup_replied' => true,
        ]);

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));
        Http::assertNothingSent();
    }

    public function test_inbox_serializes_media_auto_read_and_omits_when_absent(): void
    {
        $with = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.SER',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'synced',
            'raw_payload' => [
                'media_auto_read' => [
                    'summary' => 'Label photo',
                    'attachment_type' => 'device_serial',
                    'order_codes' => ['RDS22198'],
                    'serial_numbers' => ['10500999'],
                    'resolved_order_code' => 'RDS22198',
                ],
            ],
        ]);
        $without = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PLAIN',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hi',
            'media_status' => 'none',
        ]);

        $service = app(WhatsAppCloudInboxService::class);
        $serialized = $service->serializeMessage($with);
        $this->assertSame('Label photo', $serialized['media_auto_read']['summary']);
        $this->assertSame(['RDS22198'], $serialized['media_auto_read']['order_codes']);
        $this->assertSame('RDS22198', $serialized['media_auto_read']['resolved_order_code']);

        $this->assertNull($service->serializeMessage($without)['media_auto_read']);
    }

    /**
     * @param  array<string, mixed>  $autoRead
     */
    private function mediaInbound(array $autoRead, ?string $body = null): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.MEDIA',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'body' => $body,
            'media_status' => 'synced',
            'raw_payload' => ['media_auto_read' => $autoRead],
        ]);
    }
}