<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Jobs\SendWhatsAppCloudQaAutoReplyJob;
use App\Jobs\SyncWhatsAppCloudMediaJob;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Storage\CloudflareR2Client;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use App\Services\WhatsAppCloud\WhatsAppIraOrderLookupService;
use App\Services\WhatsAppCloud\WhatsAppMediaAutoReadService;
use App\Services\WhatsAppCloud\WhatsAppMediaOrderExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class WhatsAppMediaAutoReadTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    private const PHONE = '9876543210';

    private string $stubDir;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        // Stand-in for pdftotext: prints the bytes after the PDF header and records the temp path.
        $this->stubDir = sys_get_temp_dir().'/wa-auto-read-'.Str::random(10);
        mkdir($this->stubDir);
        file_put_contents($this->stubDir.'/pdftotext', "#!/bin/sh\nfor a; do prev=\"\$last\"; last=\"\$a\"; done\necho \"\$prev\" > \"{$this->stubDir}/seen\"\ntail -n +2 \"\$prev\"\n");
        chmod($this->stubDir.'/pdftotext', 0755);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.max_media_bytes' => 26214400,
            'whatsapp_cloud.offline_auto_reply_enabled' => false,
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_phase' => 'phase_2',
            'whatsapp_cloud.qa_auto_reply_max_per_thread_24h' => 5,
            'whatsapp_cloud.media_auto_read' => [
                'enabled' => true,
                'max_bytes' => 5242880,
                'pdftotext_binary' => $this->stubDir.'/pdftotext',
                'vision_api_key' => 'vision-test-key',
                'vision_model' => 'gemini-2.5-flash-lite',
                'vision_timeout_seconds' => 6,
            ],
            'r2.endpoint' => 'https://accountid.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'keyid',
            'r2.secret_access_key' => 'secretkey',
            'r2.region' => 'auto',
        ]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->stubDir.'/*') ?: []);
        rmdir($this->stubDir);

        parent::tearDown();
    }

    public function test_disabled_flag_does_nothing(): void
    {
        config(['whatsapp_cloud.media_auto_read.enabled' => false]);
        $this->rdOrder();
        $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision(['RDS22198']));

        $message = $this->sync('image');

        $this->assertSame('synced', $message->media_status);
        $this->assertArrayNotHasKey(WhatsAppMediaAutoReadService::PAYLOAD_KEY, $message->raw_payload);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage'));
        $this->assertSame(0, $this->outboundCount());
    }

    public function test_pdf_order_code_triggers_existing_lookup_reply_once(): void
    {
        $this->rdOrder();
        $pdf = "%PDF-1.4\nReceipt for order rds22198. No return after activation.";
        $this->fakeHttp('application/pdf', $pdf);

        $message = $this->sync('document');

        $expected = app(WhatsAppIraOrderLookupService::class)->lookup('RDS22198', 'rds22198', self::WA_ID)['reply'];
        $this->assertSame(['RDS22198'], $message->raw_payload['media_auto_read']['order_codes']);
        $this->assertSame('kept', $message->raw_payload['message']['marker']);
        $this->assertSame($expected, WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body'));
        $this->assertStringNotContainsString('REF998877', $expected);

        $tempPath = trim((string) file_get_contents($this->stubDir.'/seen'));
        $this->assertNotSame('', $tempPath);
        $this->assertFileDoesNotExist($tempPath);

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        app(WhatsAppMediaAutoReadService::class)->handle($message, $pdf);
        $this->assertFalse($service->processMediaOrderLookup($message, 'RDS22198'));
        $this->assertFalse($service->processInboundMessage($message));
        $this->assertSame(1, $this->outboundCount());
    }

    public function test_delayed_generic_handoff_skipped_when_media_order_lookup_already_replied(): void
    {
        $this->rdOrder();
        $pdf = "%PDF-1.4\nReceipt for order rds22198. No return after activation.";
        $this->fakeHttp('application/pdf', $pdf);

        $message = $this->sync('document');
        $this->assertSame(1, $this->outboundCount());
        $this->assertTrue($message->raw_payload['media_auto_read']['order_lookup_replied']);

        Cache::forget(WhatsAppMediaAutoReadService::repliedKey($message));

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));
        (new SendWhatsAppCloudQaAutoReplyJob($message->id))->handle(app(WhatsAppCloudQaAutoReplyService::class));
        $this->assertSame(1, $this->outboundCount());
    }

    public function test_generic_handoff_still_fires_when_media_auto_read_does_not_resolve_order(): void
    {
        $this->rdOrder();
        $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision(['RDS99999']));

        $message = $this->sync('image');
        $this->assertSame(0, $this->outboundCount());
        $this->assertFalse($message->raw_payload['media_auto_read']['order_lookup_replied'] ?? false);

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message->fresh()));
        $this->assertSame(1, $this->outboundCount());
        $body = (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('photo', strtolower($body));
        $this->assertStringNotContainsString('Thanks for sharing the details', $body);
    }

    public function test_media_order_lookup_skipped_when_generic_handoff_already_sent_first(): void
    {
        config([
            'whatsapp_cloud.qa_auto_reply_handoff_en' => 'Thanks, our team will review your file shortly.',
        ]);
        Http::fake([
            'graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]),
        ]);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.HANDOFF-FIRST',
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => self::PHONE,
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'synced',
            'raw_payload' => ['message' => ['marker' => 'kept']],
        ]);

        $this->rdOrder();
        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message));

        $pdf = "%PDF-1.4\nReceipt for order rds22198.";
        $this->fakeHttp('application/pdf', $pdf);

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processMediaOrderLookup($message->fresh(), 'RDS22198'));
        $this->assertSame(1, $this->outboundCount());
    }

    public function test_jpeg_vision_result_triggers_reply_for_matching_phone(): void
    {
        $this->hardwareOrder(self::PHONE);
        $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision(['RBP3346']));

        $this->sync('image');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/models/gemini-2.5-flash-lite:generateContent')
            && $request->hasHeader('x-goog-api-key', 'vision-test-key')
            && $request['contents'][0]['parts'][1]['inline_data']['data'] === base64_encode('jpeg-bytes'));
        $this->assertStringContainsString('RBP3346 has been shipped', (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body'));
    }

    public function test_serial_number_resolves_order_for_linked_secondary_phone(): void
    {
        $this->rdOrder('8886340672');
        WhatsAppCloudContact::query()->create([
            'wa_id' => self::WA_ID,
            'customer_phone' => self::PHONE,
            'linked_order_id' => 'RDS22198',
            'linked_customer_phone' => '8886340672',
            'linked_at' => now(),
        ]);
        $this->fakeHttp('image/png', 'png-bytes', $this->vision([], ['10500999']));

        $this->sync('image');

        $this->assertStringContainsString('RDS22198', (string) WhatsAppCloudMessage::query()->where('direction', 'outbound')->value('body'));
    }

    public function test_phone_mismatch_stays_silent_and_keeps_hint(): void
    {
        $this->rdOrder('9111111111');
        Order::factory()->create(['customer_phone' => self::PHONE]);
        $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision(['RDS22198'], ['10500999']));

        $message = $this->sync('image');

        $this->assertSame(0, $this->outboundCount());
        $this->assertSame('Order screenshot', $message->raw_payload['media_auto_read']['summary']);
    }

    public function test_unmatched_ambiguous_or_blurry_media_stays_silent(): void
    {
        $this->rdOrder();

        foreach ([[], ['RDS99999'], ['RDS22198', 'RDS33001'], ['not-an-order']] as $codes) {
            $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision($codes));
            $this->sync('image');
        }

        $this->assertSame(0, $this->outboundCount());
    }

    public function test_human_takeover_and_complaint_caption_stay_silent(): void
    {
        $this->rdOrder();
        $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision(['RDS22198']));

        $this->sync('image', ['body' => 'I want a refund']);
        $this->assertSame(0, $this->outboundCount());

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.HUMAN',
            'customer_phone' => self::PHONE,
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Checking for you',
            'media_status' => 'none',
            'is_auto_reply' => false,
        ]);
        $this->sync('image');

        $this->assertSame(0, WhatsAppCloudMessage::query()->where('is_auto_reply', true)->count());
    }

    public function test_vision_failures_do_not_break_media_sync(): void
    {
        $this->rdOrder();

        foreach ([Http::response('error', 500), Http::failedConnection('cURL error 28: timed out')] as $failure) {
            $this->fakeHttp('image/jpeg', 'jpeg-bytes', $failure);
            $message = $this->sync('image');

            $this->assertSame('synced', $message->media_status);
            $this->assertNull($message->error_code);
        }

        $this->assertSame(0, $this->outboundCount());
    }

    public function test_unexpected_exception_and_missing_binary_do_not_break_media_sync(): void
    {
        config(['whatsapp_cloud.media_auto_read.pdftotext_binary' => $this->stubDir.'/missing']);
        $this->fakeHttp('application/pdf', "%PDF-1.4\nRDS22198");
        $message = $this->sync('document');
        $this->assertSame('synced', $message->media_status);
        $this->assertNull(app(WhatsAppMediaOrderExtractor::class)->extract($message, "%PDF-1.4\nRDS22198"));

        $this->mock(WhatsAppMediaAutoReadService::class)
            ->shouldReceive('handle')->once()->andThrow(new RuntimeException('boom'));
        $this->assertSame('synced', $this->sync('document')->media_status);
    }

    public function test_oversized_stale_and_keyless_media_are_skipped(): void
    {
        $this->rdOrder();
        $this->fakeHttp('image/jpeg', str_repeat('a', 5242881), $this->vision(['RDS22198']));
        $this->assertSame('synced', $this->sync('image')->media_status);

        $this->fakeHttp('image/jpeg', 'jpeg-bytes', $this->vision(['RDS22198']));
        $this->sync('image', ['raw_payload' => ['message' => ['timestamp' => (string) now()->subHour()->getTimestamp()]]]);

        config(['whatsapp_cloud.media_auto_read.vision_api_key' => '']);
        $this->sync('image');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage'));
        $this->assertSame(0, $this->outboundCount());
    }

    private function fakeHttp(string $mime, string $bytes, mixed $vision = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]),
            'graph.facebook.com/*' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/media',
                'mime_type' => $mime,
                'file_size' => strlen($bytes),
            ]),
            'lookaside.fbsbx.com/*' => Http::response($bytes, 200, ['Content-Type' => $mime]),
            'accountid.r2.cloudflarestorage.com/*' => Http::response('', 200),
            'generativelanguage.googleapis.com/*' => $vision ?? Http::response('', 500),
        ]);
    }

    /**
     * @param  list<string>  $codes
     * @param  list<string>  $serials
     */
    private function vision(array $codes, array $serials = [], string $attachmentType = 'other'): mixed
    {
        return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'order_codes' => $codes,
            'serial_numbers' => $serials,
            'summary' => 'Order screenshot',
            'attachment_type' => $attachmentType,
        ])]]]]]]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function sync(string $type, array $overrides = []): WhatsAppCloudMessage
    {
        $this->sequence++;
        $message = WhatsAppCloudMessage::query()->create($overrides + [
            'wamid' => 'wamid.IN'.$this->sequence,
            'phone_number_id' => '100200300',
            'wa_id' => self::WA_ID,
            'customer_phone' => self::PHONE,
            'direction' => 'inbound',
            'message_type' => $type,
            'media_id' => 'media-'.$this->sequence,
            'media_status' => 'pending',
            'raw_payload' => ['message' => ['marker' => 'kept']],
        ]);

        (new SyncWhatsAppCloudMediaJob($message->id))->handle(app(CloudflareR2Client::class));

        return $message->refresh();
    }

    private function outboundCount(): int
    {
        return WhatsAppCloudMessage::query()->where('direction', 'outbound')->count();
    }

    private function rdOrder(string $phone = self::PHONE): void
    {
        Order::factory()->create([
            'order_id' => 'RDS22198',
            'customer_phone' => $phone,
            'transaction_id' => 'REF998877',
            'serial_number' => '10500999',
        ]);
    }

    private function hardwareOrder(string $phone): void
    {
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-RBP3346',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => 'RBP3346',
            'idempotency_key' => 'media:RBP3346',
            'payload_hash' => hash('sha256', 'RBP3346'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => $phone,
            'received_at' => now(),
        ]);

        Shipment::query()->create([
            'shipment_no' => 'HW-MEDIA-1',
            'commerce_order_id' => $commerce->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'awb' => 'AWB112233',
            'provider_track_status' => 'In transit',
            'external_order_id' => 'ext-1',
            'external_shipment_id' => 'ship-1',
            'idempotency_key' => 'media:track:1',
            'correlation_id' => (string) Str::uuid(),
        ]);
    }
}
