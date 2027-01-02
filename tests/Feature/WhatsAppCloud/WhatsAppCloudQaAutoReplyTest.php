<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentStatus;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Jobs\SendWhatsAppCloudQaAutoReplyJob;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceDocument;
use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudMessage;
use App\Services\ShortLinks\ShortLinkService;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use App\Services\WhatsAppCloud\WhatsAppCloudWebhookProcessor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppCloudQaAutoReplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.offline_auto_reply_enabled' => false,
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_phase' => 'phase_1',
            'whatsapp_cloud.qa_auto_reply_max_per_thread_24h' => 2,
        ]);

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_feature_flag_off_sends_zero_messages(): void
    {
        Http::fake();
        config(['whatsapp_cloud.qa_auto_reply_enabled' => false]);

        $this->seedApprovedRule();
        $inbound = $this->inboundMessage('driver link please');

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));

        Http::assertNothingSent();
    }

    public function test_unapproved_rule_never_matches_or_sends(): void
    {
        Http::fake();

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-001',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver download'],
            'reply_en' => 'Download at radiumbox.com/download',
            'is_approved' => false,
        ]);

        $inbound = $this->inboundMessage('need driver download link');
        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate($inbound->body);
        $this->assertSame('none', $result['action']);

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
        Http::assertNothingSent();
    }

    public function test_approved_phase_one_rule_matches_non_customer_and_increments_hit_count(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.QA1']]], 200),
        ]);

        $rule = $this->seedApprovedRule();
        $inbound = $this->inboundMessage('please send driver download link');

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.QA1',
            'direction' => 'outbound',
            'is_auto_reply' => 1,
        ]);

        $this->assertSame(1, $rule->fresh()->hit_count);
        $this->assertNotNull($rule->fresh()->last_hit_at);
    }

    public function test_phase_one_ignores_existing_customers(): void
    {
        Http::fake();

        Order::factory()->create(['customer_phone' => '9876543210']);
        $this->seedApprovedRule();
        $inbound = $this->inboundMessage('driver download please');

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
        Http::assertNothingSent();
    }

    public function test_sensitive_keywords_trigger_handoff_once(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.H1']]], 200),
        ]);

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $first = $this->inboundMessage('i need refund for this', 'wamid.IN1');
        $second = $this->inboundMessage('refund status?', 'wamid.IN2');

        $this->assertFalse($service->processInboundMessage($first));
        $this->assertTrue($service->processInboundMessage($second));
        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_order_id_pattern_triggers_handoff_for_non_customer(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.H2']]], 200),
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate('my order RDS11278 status');
        $this->assertSame('handoff', $result['action']);
        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage(
            $this->inboundMessage('my order RDS11278 status'),
        ));
    }

    public function test_media_messages_trigger_handoff(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.H3']]], 200),
        ]);

        $message = $this->inboundMessage('');
        $message->forceFill(['message_type' => 'image'])->save();

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($message->fresh()));
        Http::assertSentCount(1);
    }

    public function test_human_agent_reply_within_mute_window_suppresses_auto_reply(): void
    {
        Http::fake();
        config(['whatsapp_cloud.qa_auto_reply_human_mute_minutes' => 120]);
        $this->seedApprovedRule();

        $inbound = $this->inboundMessage('driver download');
        $human = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.HUMAN',
            'phone_number_id' => '100200300',
            'wa_id' => $inbound->wa_id,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Agent reply',
            'media_status' => 'none',
            'is_auto_reply' => false,
        ]);
        $human->forceFill(['created_at' => now()->subHour()])->save();

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
        Http::assertNothingSent();
    }

    public function test_human_agent_reply_after_mute_window_allows_auto_reply(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.AFTERMUTE']]], 200),
        ]);
        config(['whatsapp_cloud.qa_auto_reply_human_mute_minutes' => 120]);
        $this->seedApprovedRule();

        $inbound = $this->inboundMessage('driver download');
        $human = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.HUMAN.OLD',
            'phone_number_id' => '100200300',
            'wa_id' => $inbound->wa_id,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Agent reply yesterday',
            'media_status' => 'none',
            'is_auto_reply' => false,
        ]);
        $human->forceFill(['created_at' => now()->subHours(3)])->save();

        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound));
    }

    public function test_max_two_auto_replies_per_24h_enforced(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.A']],
            ], 200),
        ]);

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $waId = '919876543210';

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AR1',
            'phone_number_id' => '100200300',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Auto 1',
            'media_status' => 'none',
            'is_auto_reply' => true,
            'created_at' => now()->subHours(2),
        ]);
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AR2',
            'phone_number_id' => '100200300',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Auto 2',
            'media_status' => 'none',
            'is_auto_reply' => true,
            'created_at' => now()->subHour(),
        ]);

        $this->seedApprovedRule();
        $third = $this->inboundMessage('driver download again', 'wamid.IN3');

        $this->assertFalse($service->processInboundMessage($third));
    }

    public function test_webhook_dispatches_qa_job_when_enabled(): void
    {
        Queue::fake();
        config([
            'whatsapp_cloud.qa_auto_reply_enabled' => true,
            'whatsapp_cloud.qa_auto_reply_min_delay_seconds' => 20,
            'whatsapp_cloud.qa_auto_reply_max_delay_seconds' => 50,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-19 14:00:00'));

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.WEB', '919876543210'));

        Queue::assertPushed(SendWhatsAppCloudQaAutoReplyJob::class, function (SendWhatsAppCloudQaAutoReplyJob $job): bool {
            if ($job->delay === null) {
                return false;
            }

            $delayAt = Carbon::parse($job->delay);
            $seconds = (int) now()->diffInSeconds($delayAt, false);

            return $seconds >= 20 && $seconds <= 50;
        });
    }

    public function test_delayed_qa_job_aborts_when_human_agent_replied_after_inbound(): void
    {
        Http::fake();
        $this->seedApprovedRule();

        $base = Carbon::parse('2026-12-19 15:00:00');
        Carbon::setTestNow($base);

        $inbound = $this->inboundMessage('driver download please', 'wamid.DELAY.HUMAN');
        $inbound->forceFill(['created_at' => $base])->save();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AGENT.BEFORE_JOB',
            'phone_number_id' => '100200300',
            'wa_id' => $inbound->wa_id,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Agent beat Ira',
            'media_status' => 'none',
            'is_auto_reply' => false,
            'created_at' => $base->copy()->addSeconds(25),
        ]);

        Carbon::setTestNow($base->copy()->addSeconds(40));

        $this->assertFalse(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($inbound->fresh()));

        Http::assertNothingSent();
    }

    public function test_rapid_three_message_burst_yields_older_jobs_and_sends_one_reply(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.BURST.ONE']]], 200),
        ]);

        $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $base = Carbon::parse('2026-12-19 16:00:00');
        Carbon::setTestNow($base);

        $first = $this->inboundMessage('please', 'wamid.BURST1');
        $first->forceFill(['created_at' => $base, 'body' => 'driver'])->save();
        $second = $this->inboundMessage('send', 'wamid.BURST2');
        $second->forceFill(['created_at' => $base->copy()->addSeconds(4), 'body' => 'driver download'])->save();
        $third = $this->inboundMessage('link', 'wamid.BURST3');
        $third->forceFill(['created_at' => $base->copy()->addSeconds(8), 'body' => 'driver link'])->save();

        Carbon::setTestNow($base->copy()->addSeconds(45));

        $this->assertFalse($service->processInboundMessage($first->fresh()));
        $this->assertFalse($service->processInboundMessage($second->fresh()));
        $this->assertTrue($service->processInboundMessage($third->fresh()));

        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_superadmin_can_manage_and_dry_test_rules(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertOk();

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.store'), [
                'code' => 'QA-TEST',
                'phase' => 'phase_1',
                'segment' => 'non_customer',
                'category' => 'Test',
                'trigger_phrases' => "driver\npricing",
                'reply_en' => 'English reply',
                'reply_hi' => '',
                'after_reply_action' => 'wait_for_customer',
            ])
            ->assertRedirect(route('whatsapp-cloud.auto-replies.index'));

        $rule = WhatsAppAutoReplyRule::query()->where('code', 'QA-TEST')->first();
        $this->assertNotNull($rule);

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.toggle-approval', $rule))
            ->assertRedirect();

        $this->assertTrue($rule->fresh()->is_approved);

        $this->actingAs($superadmin)
            ->postJson(route('whatsapp-cloud.auto-replies.test'), [
                'body' => 'need driver please',
                'segment' => 'non_customer',
                'message_type' => 'text',
                'only_approved' => true,
            ])
            ->assertOk()
            ->assertJsonPath('action', 'reply');

        $this->actingAs($superadmin)
            ->postJson(route('whatsapp-cloud.auto-replies.test'), [
                'body' => 'hi',
                'segment' => 'non_customer',
                'message_type' => 'text',
                'only_approved' => true,
            ])
            ->assertOk()
            ->assertJsonPath('action', 'ask_follow_up')
            ->assertJsonPath('reason', 'vague_greeting')
            ->assertJsonPath('reply', 'Hi, how can I help you?');
    }

    public function test_vague_greeting_hi_uses_warm_personalized_english_with_desk_customer_name(): void
    {
        $this->seedApprovedRule();

        Order::factory()->create([
            'customer_phone' => '9876543210',
            'customer_name' => 'Rahul Kumar',
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'hi',
            'text',
            'non_customer',
            true,
            '919876543210',
        );

        $this->assertSame('ask_follow_up', $result['action']);
        $this->assertSame('vague_greeting', $result['reason']);
        $this->assertSame('Hi Rahul, how can I help you?', $result['reply']);
    }

    public function test_vague_greeting_hi_falls_back_to_warm_generic_when_name_not_usable(): void
    {
        $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);

        foreach (['FLX⚡⚡', ''] as $contactName) {
            $result = $service->evaluate(
                'hi',
                'text',
                'non_customer',
                true,
                '919876543210',
                $contactName,
            );

            $this->assertSame('ask_follow_up', $result['action']);
            $this->assertSame('vague_greeting', $result['reason']);
            $this->assertSame('Hi, how can I help you?', $result['reply']);
        }
    }

    public function test_vague_greeting_drops_short_and_all_caps_and_invalid_first_names(): void
    {
        $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);

        Order::factory()->create([
            'customer_phone' => '9876543210',
            'customer_name' => 'MGN TRADERS',
        ]);
        $this->assertSame(
            'Hi, how can I help you?',
            $service->evaluate('hi', 'text', 'non_customer', true, '919876543210')['reply'],
        );

        Order::query()->where('customer_phone', '9876543210')->update(['customer_name' => 'md ali']);
        $this->assertSame(
            'Hi, how can I help you?',
            $service->evaluate('hi', 'text', 'non_customer', true, '919876543210')['reply'],
        );

        Order::query()->where('customer_phone', '9876543210')->update(['customer_name' => 'R@hul!']);
        $this->assertSame(
            'Hi, how can I help you?',
            $service->evaluate('hi', 'text', 'non_customer', true, '919876543210')['reply'],
        );
    }

    public function test_vague_greeting_hindi_and_namaste_use_warm_personalized_hindi(): void
    {
        $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $expected = 'नमस्ते Ranjeet जी, बताइए मैं आपकी क्या मदद कर सकती हूँ?';

        foreach (['नमस्ते', 'namaste'] as $greeting) {
            $result = $service->evaluate(
                $greeting,
                'text',
                'non_customer',
                true,
                '919876543210',
                'Ranjeet',
            );

            $this->assertSame('ask_follow_up', $result['action']);
            $this->assertSame($expected, $result['reply']);
        }
    }

    public function test_non_superadmin_gets_403_on_auto_reply_admin(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertForbidden();
    }

    public function test_phase_two_matches_existing_customer_static_driver_rule(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        Order::factory()->create(['customer_phone' => '9876543210']);

        $rule = WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-201',
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver link'],
            'reply_en' => 'EN driver https://www.radiumbox.com/download',
            'reply_hi' => 'HI driver https://www.radiumbox.com/download',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'please send driver link',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('reply', $result['action']);
        $this->assertSame($rule->id, $result['rule']?->id);
        $this->assertStringContainsString('radiumbox.com/download', (string) ($result['reply'] ?? ''));
    }

    public function test_phase_two_mfs100_hinglish_returns_hindi_reply(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-202',
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
            'category' => 'MFS100',
            'trigger_phrases' => ['mfs100 chalega'],
            'reply_en' => 'EN L1 upgrade',
            'reply_hi' => 'हिंदी L1 अपग्रेड मैसेज',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'mfs100 chalega kya ab',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('reply', $result['action']);
        $this->assertStringContainsString('हिंदी', (string) ($result['reply'] ?? ''));
    }

    public function test_phase_two_live_order_tracking_returns_status_for_matching_phone(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        $sourceId = 'RBP112233';
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'qa:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => '9876543210',
            'received_at' => now(),
        ]);

        Shipment::query()->create([
            'shipment_no' => 'HW-TRACK-1',
            'commerce_order_id' => $commerce->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'awb' => 'AWB112233',
            'tracking_url' => 'https://track.example/awb112233',
            'provider_track_status' => 'In transit',
            'external_order_id' => 'ext-1',
            'external_shipment_id' => 'ship-1',
            'idempotency_key' => 'test:track:1',
            'correlation_id' => (string) Str::uuid(),
        ]);

        Order::factory()->create(['customer_phone' => '9876543210']);

        $this->seedDynamicRule('QA-208', [
            'where is my order',
        ], 'Hi, your order {{order_id}} is currently {{status}}.{{tracking_suffix_en}}', 'सर, आपका ऑर्डर {{order_id}} अभी {{status}} है।{{tracking_suffix_hi}}');

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'where is my order',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('reply', $result['action']);
        $this->assertStringContainsString($sourceId, (string) $result['reply']);
        $this->assertStringContainsString('https://track.example/awb112233', (string) $result['reply']);
        $this->assertStringNotContainsString('{{', (string) $result['reply']);
    }

    public function test_phase_two_order_tracking_hands_off_when_order_belongs_to_another_customer(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        $sourceId = 'RBP998877';
        CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'qa:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => '9111111111',
            'received_at' => now(),
        ]);

        Order::factory()->create(['customer_phone' => '9876543210']);
        $this->seedDynamicRule('QA-208', ['order status'], 'Order {{order_id}} {{status}}.{{tracking_suffix_en}}', 'ऑर्डर {{order_id}} {{status}}.{{tracking_suffix_hi}}');

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'order status for '.$sourceId,
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('handoff', $result['action']);
        $this->assertSame('dynamic_context_unavailable', $result['reason'] ?? null);
    }

    public function test_phase_two_rd_activation_states_never_leak_placeholders(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);
        $this->seedDynamicRule('QA-209', ['activation status'], 'Order {{order_id}}', 'ऑर्डर {{order_id}}');

        Order::factory()->create([
            'customer_phone' => '9876543210',
            'order_id' => 'RD10001',
            'serial_number' => 'SER-ACTIVATED',
            'completed_at' => now(),
            'transaction_id' => 'TXN-1',
        ]);
        $activated = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'activation status please',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );
        $this->assertSame('reply', $activated['action']);
        $this->assertStringContainsString('RD10001', (string) $activated['reply']);
        $this->assertStringNotContainsString('{{', (string) $activated['reply']);

        Order::query()->where('order_id', 'RD10001')->delete();
        Order::factory()->create([
            'customer_phone' => '9876543210',
            'order_id' => 'RD10002',
            'serial_number' => '',
        ]);
        $missing = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'activation status',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );
        $this->assertSame('reply', $missing['action']);
        $this->assertStringContainsString('RD10002', (string) $missing['reply']);

        Order::query()->where('order_id', 'RD10002')->delete();
        Order::factory()->create([
            'customer_phone' => '9876543210',
            'order_id' => 'RD10003',
            'serial_number' => 'SER-PROGRESS',
            'completed_at' => null,
            'transaction_id' => null,
        ]);
        $inProgress = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'activation status',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );
        $this->assertSame('reply', $inProgress['action']);
        $this->assertStringContainsString('in progress', strtolower((string) $inProgress['reply']));

        $notFound = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'activation status',
            'text',
            'existing_customer',
            true,
            '919111111111',
        );
        $this->assertSame('handoff', $notFound['action']);
    }

    public function test_phase_two_invoice_pdf_reply_attaches_document_and_fails_closed_without_pdf(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);
        Order::factory()->create(['customer_phone' => '9876543210']);

        $this->seedDynamicRule('QA-210', ['share invoice'], 'Invoice {{invoice_number}} order {{order_id}}', 'बिल {{invoice_number}} {{order_id}}');

        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-QA-210',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::CommerceOrder,
            'source_id' => 'RBP554433',
            'source_order_id' => 'RBP554433',
            'idempotency_key' => 'qa:invoice:210',
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'buyer_name' => 'Test Buyer',
            'buyer_phone' => '9876543210',
            'billing_address' => 'Delhi',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => '100.00',
            'discount' => '0.00',
            'tax_total' => '18.00',
            'cgst' => '9.00',
            'sgst' => '9.00',
            'igst' => '0.00',
            'rounding' => '0.00',
            'invoice_value' => '118.00',
            'issued_at' => now(),
        ]);

        Storage::fake('local');
        $path = 'statutory-invoices/'.$invoice->id.'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 invoice');

        StatutoryInvoiceDocument::query()->create([
            'invoice_id' => $invoice->id,
            'status' => StatutoryInvoiceDocumentStatus::Generated,
            'disk' => 'local',
            'path' => $path,
            'content_type' => 'application/pdf',
            'checksum' => hash('sha256', '%PDF-1.4 invoice'),
            'generated_at' => now(),
        ]);

        $withPdf = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'please share invoice',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('reply', $withPdf['action']);
        $this->assertArrayNotHasKey('document', $withPdf);
        $this->assertStringContainsString(
            'Would you like me to share the PDF copy here on WhatsApp as well?',
            (string) $withPdf['reply'],
        );
        $this->assertStringContainsString('/login', (string) $withPdf['reply']);

        Http::fake([
            'graph.facebook.com/*/media' => Http::response(['id' => 'media-upload-qa210'], 200),
            'graph.facebook.com/*/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.INV1']]], 200)
                ->push(['messages' => [['id' => 'wamid.INV2']]], 200)
                ->push(['messages' => [['id' => 'wamid.INV3']]], 200)
                ->push(['messages' => [['id' => 'wamid.INV4']]], 200),
        ]);

        $this->assertTrue(Cache::has('wa:ira:invoice_offer:919876543210'));

        $confirm = $this->inboundMessage('yes please share pdf', 'wamid.INBOUND-YES');
        $this->assertTrue(app(WhatsAppCloudQaAutoReplyService::class)->processInboundMessage($confirm));

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'direction' => 'outbound',
            'message_type' => 'document',
            'is_auto_reply' => 1,
        ]);

        StatutoryInvoiceDocument::query()->where('invoice_id', $invoice->id)->delete();
        Cache::flush();
        $withoutPdf = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'share invoice',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );
        $this->assertSame('handoff', $withoutPdf['action']);
    }

    public function test_phase_two_refund_keyword_blocks_auto_reply_for_existing_customers(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        Order::factory()->create(['customer_phone' => '9876543210']);
        $this->seedApprovedRule();

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'i need refund for my order',
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('handoff', $result['action']);
        $this->assertSame('sensitive_keyword', $result['reason'] ?? null);
    }

    public function test_punctuation_stripped_phrase_matches_driver_installation_rule(): void
    {
        $this->seedApprovedRule();

        $rule = WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-008',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver installation'],
            'reply_en' => 'Driver install steps',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate('driver installation.');
        $this->assertSame('reply', $result['action']);
        $this->assertSame($rule->id, $result['rule']?->id);
    }

    public function test_expanded_vague_greetings_match_follow_up(): void
    {
        $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);

        foreach (['hlo', 'sir', 'hello sir'] as $greeting) {
            $result = $service->evaluate($greeting, 'text', 'non_customer', true);
            $this->assertSame('ask_follow_up', $result['action'], "Failed for greeting: {$greeting}");
            $this->assertSame('vague_greeting', $result['reason']);
        }
    }

    public function test_commerce_order_only_phone_resolves_existing_customer_segment(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        CommerceOrder::query()->create([
            'order_no' => 'CO-HW-ONLY',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => 'RBP776655',
            'idempotency_key' => 'qa:hw-only',
            'payload_hash' => hash('sha256', 'hw-only'),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => '9876543210',
            'received_at' => now(),
        ]);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-201',
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver link'],
            'reply_en' => 'Hardware buyer driver',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $message = $this->inboundMessage('please send driver link');
        $segment = app(WhatsAppCloudQaAutoReplyService::class)->resolveSegment($message);
        $this->assertSame('existing_customer', $segment);
    }

    public function test_evaluate_shortens_urls_when_short_links_enabled(): void
    {
        config(['short_links.enabled' => true]);
        $this->seedApprovedRule();

        app(ShortLinkService::class)->upsert([
            'slug' => 'drv',
            'target_url' => 'https://radiumbox.com/download',
            'source' => 'manual',
            'is_static' => true,
            'is_active' => true,
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate('please send driver download link');
        $this->assertSame('reply', $result['action']);
        $this->assertStringContainsString('https://ra8.in/drv', (string) ($result['reply'] ?? ''));
        $this->assertStringNotContainsString('radiumbox.com/download', (string) ($result['reply'] ?? ''));
    }

    public function test_inbound_after_ira_reply_does_not_recombine_prior_inbound_text(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TX1']]], 200),
        ]);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-TX',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Transaction',
            'trigger_phrases' => ['forgot transaction'],
            'reply_en' => 'Please open your email for the transaction ID.',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $base = Carbon::parse('2027-01-02 10:00:00');
        Carbon::setTestNow($base);

        $first = $this->inboundMessage('i forgot my transaction id', 'wamid.TX.IN1');
        $first->forceFill(['created_at' => $base])->save();
        $this->assertTrue($service->processInboundMessage($first->fresh()));

        Carbon::setTestNow($base->copy()->addMinute());
        $phoneOnly = $this->inboundMessage('9876543210', 'wamid.TX.IN2');
        $phoneOnly->forceFill(['created_at' => $base->copy()->addMinute()])->save();

        $this->assertFalse($service->processInboundMessage($phoneOnly->fresh()));
        Http::assertSentCount(1);
    }

    public function test_same_qa_rule_is_not_sent_twice_within_24_hours(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.DEDUP1']]], 200),
        ]);

        $rule = $this->seedApprovedRule();
        $service = app(WhatsAppCloudQaAutoReplyService::class);
        $first = $this->inboundMessage('please send driver download link', 'wamid.DEDUP.IN1');

        $this->assertTrue($service->processInboundMessage($first));

        $second = $this->inboundMessage('driver download link again', 'wamid.DEDUP.IN2');
        $this->assertFalse($service->processInboundMessage($second));
        $this->assertSame(1, $rule->fresh()->hit_count);
        Http::assertSentCount(1);
    }

    public function test_technical_error_message_does_not_trigger_rd_service_sales_reply(): void
    {
        Http::fake();
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-RD',
            'phase' => 'phase_2',
            'segment' => 'non_customer',
            'category' => 'RD Service',
            'trigger_phrases' => ['rd service'],
            'reply_en' => 'Purchase or renew RD Service at https://rdservice.in/buy',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $body = 'rd service integrity check failed error; file signature integrity';
        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate($body);

        $this->assertSame('handoff', $result['action']);
        $this->assertSame('technical_error', $result['reason']);
        $this->assertStringNotContainsString('rdservice.in/buy', (string) ($result['reply'] ?? ''));
        Http::assertNothingSent();
    }

    public function test_bare_order_id_matches_qa_208_for_existing_customer(): void
    {
        config(['whatsapp_cloud.qa_auto_reply_phase' => 'phase_2']);

        $sourceId = 'RNP445566';
        CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'qa:bare:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_phone' => '9876543210',
            'received_at' => now(),
        ]);

        Order::factory()->create(['customer_phone' => '9876543210']);
        $this->seedDynamicRule('QA-208', ['track order'], 'Order {{order_id}} {{status}}.{{tracking_suffix_en}}', 'ऑर्डर {{order_id}} {{status}}.{{tracking_suffix_hi}}');

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            $sourceId,
            'text',
            'existing_customer',
            true,
            '919876543210',
        );

        $this->assertSame('reply', $result['action']);
        $this->assertStringContainsString($sourceId, (string) $result['reply']);
    }

    public function test_auto_replies_breadcrumb_renders_q_and_a_without_double_escape(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $response = $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertOk();

        $response->assertSeeInOrder(['WhatsApp Inbox', 'WhatsApp Q&A Auto-Replies']);
        $response->assertSee(
            '<nav aria-label="breadcrumb" class="app-navigation-breadcrumb mb-3">',
            false,
        );
        $this->assertStringNotContainsString(
            'WhatsApp Q&amp;amp;A Auto-Replies',
            (string) $response->getContent(),
        );
    }

    /**
     * @param  list<string>  $triggers
     */
    private function seedDynamicRule(string $code, array $triggers, string $replyEn, string $replyHi): WhatsAppAutoReplyRule
    {
        return WhatsAppAutoReplyRule::query()->create([
            'code' => $code,
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
            'category' => 'Dynamic',
            'trigger_phrases' => $triggers,
            'reply_en' => $replyEn,
            'reply_hi' => $replyHi,
            'is_approved' => true,
            'approved_at' => now(),
        ]);
    }

    private function seedApprovedRule(): WhatsAppAutoReplyRule
    {
        return WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-001',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver download', 'driver link'],
            'reply_en' => 'Download RD Service driver: https://radiumbox.com/download',
            'is_approved' => true,
            'approved_at' => now(),
        ]);
    }

    private function inboundMessage(string $body, string $wamid = 'wamid.INBOUND'): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100200300',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function webhookPayload(string $wamid, string $from): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300'],
                        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Tester']]],
                        'messages' => [[
                            'id' => $wamid,
                            'from' => $from,
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Ping'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}
