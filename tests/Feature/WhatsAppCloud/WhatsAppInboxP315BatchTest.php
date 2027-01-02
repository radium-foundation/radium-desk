<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use App\Services\WhatsAppCloud\WhatsAppIraOrderLookupService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppInboxP315BatchTest extends TestCase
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
            'whatsapp_cloud.media_auto_read.enabled' => true,
        ]);
    }

    public function test_inbox_ira_read_strip_exposes_device_model_and_l0(): void
    {
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P315.IRA',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'synced',
            'raw_payload' => [
                'media_auto_read' => [
                    'summary' => 'Device label',
                    'attachment_type' => 'device_serial',
                    'order_codes' => [],
                    'serial_numbers' => ['ABC1234567'],
                    'device_model' => 'Mantra MFS100',
                    'is_l0_device' => true,
                    'resolved_order_code' => null,
                ],
            ],
        ]);

        $serialized = app(WhatsAppCloudInboxService::class)->serializeMessage($message);

        $this->assertSame('Mantra MFS100', $serialized['media_auto_read']['device_model']);
        $this->assertTrue($serialized['media_auto_read']['is_l0_device']);
    }

    public function test_l0_device_photo_reply_shares_buy_link_for_non_customer_without_order(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT.L0']]], 200),
        ]);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.L0',
            'phone_number_id' => '100200300',
            'wa_id' => '919999999999',
            'customer_phone' => '9999999999',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'synced',
            'raw_payload' => [
                'media_auto_read' => [
                    'summary' => 'L0 scanner',
                    'attachment_type' => 'device_serial',
                    'order_codes' => [],
                    'serial_numbers' => [],
                    'device_model' => 'Mantra MFS100',
                    'is_l0_device' => true,
                    'resolved_order_code' => null,
                ],
            ],
        ]);

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));

        $body = (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('L0', $body);
        $this->assertStringContainsString('fingerprint-scanner', $body);
    }

    public function test_non_radium_invoice_media_reply_offers_paid_support_and_rd_link(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT.INV']]], 200),
        ]);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.INV',
            'phone_number_id' => '100200300',
            'wa_id' => '919999999999',
            'customer_phone' => '9999999999',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'synced',
            'raw_payload' => [
                'media_auto_read' => [
                    'summary' => 'Third party invoice',
                    'attachment_type' => 'invoice_or_order',
                    'order_codes' => [],
                    'serial_numbers' => [],
                    'device_model' => '',
                    'is_l0_device' => false,
                    'resolved_order_code' => null,
                ],
            ],
        ]);

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));

        $body = (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('RADIUM order', $body);
        $this->assertStringContainsString('techsupport', $body);
        $this->assertStringContainsString('rdservice.in', $body);
    }

    public function test_hardware_dispatch_query_and_pasted_awb_return_tracking_for_owner(): void
    {
        Order::factory()->create(['customer_phone' => '9876543210']);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-RBP5511',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => 'RBP5511',
            'idempotency_key' => 'qa:RBP5511',
            'payload_hash' => hash('sha256', 'RBP5511'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => '9876543210',
            'received_at' => now(),
        ]);

        Shipment::query()->create([
            'shipment_no' => 'HW-P315',
            'commerce_order_id' => $commerce->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'awb' => '284931207979493',
            'courier_name' => 'Delhivery',
            'tracking_url' => 'https://track.example/p315',
            'provider_track_status' => 'In transit',
            'external_order_id' => 'ext-p315',
            'external_shipment_id' => 'ship-p315',
            'idempotency_key' => 'test:p315',
            'correlation_id' => (string) Str::uuid(),
        ]);

        $lookup = app(WhatsAppIraOrderLookupService::class);

        $dispatch = $lookup->lookup('When send my device', 'when send my device', self::WA_ID);
        $this->assertNotNull($dispatch);
        $this->assertStringContainsString('RBP5511', $dispatch['reply']);
        $this->assertStringContainsString('284931207979493', $dispatch['reply']);

        $byAwb = $lookup->lookup('284931207979493', '284931207979493', self::WA_ID);
        $this->assertNotNull($byAwb);
        $this->assertStringContainsString('Delhivery', $byAwb['reply']);
        $this->assertStringContainsString('https://track.example/p315', $byAwb['reply']);
    }

    public function test_fingerprint_auth_tips_trigger_on_hinglish_not_ready_message(): void
    {
        Order::factory()->create(['customer_phone' => '9876543210']);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'divaij readi ho jati hai fingar lgata hu to not redi',
            'text',
            'existing_customer',
            true,
            self::WA_ID,
        );

        $this->assertSame('reply', $result['action']);
        $this->assertSame('fingerprint_auth_tips', $result['reason'] ?? null);
        $this->assertStringContainsString('स्कैनर', (string) $result['reply']);
    }

    public function test_oem_server_follow_up_after_agent_server_side_note(): void
    {
        Order::factory()->create(['customer_phone' => '9876543210']);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT.AGENT',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Issue is on Idemia server side right now.',
            'is_auto_reply' => false,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now()->subHours(2),
        ]);

        $first = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'Avi v same hai problem',
            'text',
            'existing_customer',
            true,
            self::WA_ID,
        );

        $this->assertSame('reply', $first['action']);
        $this->assertSame('oem_server_follow_up', $first['reason'] ?? null);
        $this->assertStringContainsString('OEM server', (string) $first['reply']);
    }
}