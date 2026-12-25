<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Jobs\SendWhatsAppCloudOfflineAutoReplyJob;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Models\WorkSession;
use App\Services\WhatsAppCloud\WhatsAppCloudOfflineAutoReplyService;
use App\Services\WhatsAppCloud\WhatsAppCloudWebhookProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppCloudOfflineAutoReplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.offline_auto_reply_enabled' => true,
            'whatsapp_cloud.offline_auto_reply_cooldown_hours' => 12,
            'whatsapp_cloud.offline_auto_reply_message' => 'Offline greeting',
            'presence.away_timeout_minutes' => 15,
        ]);

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_job_sends_auto_reply_when_no_live_agents(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.AUTO1']]], 200),
        ]);

        $inbound = $this->inboundMessage();

        (new SendWhatsAppCloudOfflineAutoReplyJob($inbound->id))->handle(
            app(WhatsAppCloudOfflineAutoReplyService::class),
            app(\App\Services\WhatsAppCloud\WhatsAppCloudClient::class),
            app(\App\Services\ShortLinks\ShortLinkService::class),
        );

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.AUTO1',
            'direction' => 'outbound',
            'is_auto_reply' => 1,
            'body' => 'Offline greeting',
        ]);
    }

    public function test_job_does_not_send_when_live_agent_has_recent_activity(): void
    {
        Http::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));

        $agent = User::factory()->create();
        WorkSession::query()->create([
            'user_id' => $agent->id,
            'work_date' => '2026-12-10',
            'login_at' => now()->subHour(),
            'logout_at' => null,
            'last_activity_at' => now()->subMinutes(2),
        ]);

        $inbound = $this->inboundMessage();

        (new SendWhatsAppCloudOfflineAutoReplyJob($inbound->id))->handle(
            app(WhatsAppCloudOfflineAutoReplyService::class),
            app(\App\Services\WhatsAppCloud\WhatsAppCloudClient::class),
            app(\App\Services\ShortLinks\ShortLinkService::class),
        );

        Http::assertNothingSent();
        $this->assertSame(1, WhatsAppCloudMessage::query()->count());
    }

    public function test_job_does_not_send_for_spam_contact(): void
    {
        Http::fake();

        $inbound = $this->inboundMessage();
        WhatsAppCloudContact::query()->create([
            'wa_id' => $inbound->wa_id,
            'customer_phone' => '9876543210',
            'is_spam' => true,
        ]);

        (new SendWhatsAppCloudOfflineAutoReplyJob($inbound->id))->handle(
            app(WhatsAppCloudOfflineAutoReplyService::class),
            app(\App\Services\WhatsAppCloud\WhatsAppCloudClient::class),
            app(\App\Services\ShortLinks\ShortLinkService::class),
        );

        Http::assertNothingSent();
    }

    public function test_cooldown_prevents_second_auto_reply_within_twelve_hours(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.AUTO1']]], 200),
        ]);

        $service = app(WhatsAppCloudOfflineAutoReplyService::class);
        $client = app(\App\Services\WhatsAppCloud\WhatsAppCloudClient::class);
        $shortLinks = app(\App\Services\ShortLinks\ShortLinkService::class);
        $first = $this->inboundMessage('wamid.IN1');
        $second = $this->inboundMessage('wamid.IN2');

        (new SendWhatsAppCloudOfflineAutoReplyJob($first->id))->handle($service, $client, $shortLinks);
        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());

        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.AUTO2']]], 200),
        ]);

        $this->assertFalse($service->shouldSendForInbound($second));
        (new SendWhatsAppCloudOfflineAutoReplyJob($second->id))->handle($service, $client, $shortLinks);

        $this->assertSame(1, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_webhook_does_not_dispatch_job_when_feature_disabled(): void
    {
        Queue::fake();
        config(['whatsapp_cloud.offline_auto_reply_enabled' => false]);

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.WEB1', '919876543210'));

        Queue::assertNotPushed(SendWhatsAppCloudOfflineAutoReplyJob::class);
    }

    public function test_webhook_dispatches_job_for_new_inbound_when_enabled(): void
    {
        Queue::fake();
        config(['whatsapp_cloud.offline_auto_reply_enabled' => true]);

        app(WhatsAppCloudWebhookProcessor::class)->process($this->webhookPayload('wamid.WEB2', '919876543210'));

        Queue::assertPushed(SendWhatsAppCloudOfflineAutoReplyJob::class, 1);
    }

    public function test_webhook_skips_offline_auto_reply_for_empty_unsupported_inbound(): void
    {
        Queue::fake();
        config(['whatsapp_cloud.offline_auto_reply_enabled' => true]);

        $payload = $this->webhookPayload('wamid.EMPTY', '919876543210');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type'] = 'unsupported';

        app(WhatsAppCloudWebhookProcessor::class)->process($payload);

        Queue::assertNotPushed(SendWhatsAppCloudOfflineAutoReplyJob::class);
    }

    public function test_webhook_skips_offline_auto_reply_for_automated_bot_prompt(): void
    {
        Queue::fake();
        config(['whatsapp_cloud.offline_auto_reply_enabled' => true]);

        $payload = $this->webhookPayload('wamid.BOT', '919876543210');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['text']['body'] = '_*Please note, this is an automated chat from our bot.*';

        app(WhatsAppCloudWebhookProcessor::class)->process($payload);

        Queue::assertNotPushed(SendWhatsAppCloudOfflineAutoReplyJob::class);
    }

    private function inboundMessage(string $wamid = 'wamid.INBOUND'): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100200300',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Help',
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