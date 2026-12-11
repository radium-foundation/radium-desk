<?php

namespace Tests\Feature\Inbox;

use App\Broadcasting\ResilientRealtimeBroadcaster;
use App\Events\Dashboard\EmailInboxUpdated;
use App\Events\Dashboard\WhatsAppInboxUpdated;
use App\Models\IncomingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use App\Services\Inbox\InboxLiveBroadcastService;
use App\Services\WhatsAppCloud\WhatsAppCloudWebhookProcessor;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Database\Seeders\SystemSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class InboxP15RealtimeSyncTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(SystemSettingsSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'inbound_email.enabled' => true,
            'inbound_email.reply.enabled' => true,
            'inbound_email.reply.mailboxes' => ['support@radiumbox.com'],
            'inbound_email.inbox.not_before' => '2026-12-11 00:00:00',
            'inbound_email.gmail.api_base_url' => 'https://gmail.googleapis.com',
            'broadcasting.default' => 'log',
            'broadcasting.connections.ably.key' => 'test-public:test-secret',
        ]);

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_email_inbox_list_partial_returns_json_with_filters(): void
    {
        $agent = $this->supportAgent();
        $this->createIncomingEmail('thr-p15-a', 'alice@example.com');

        $response = $this->actingAs($agent)
            ->withHeaders(['X-Inbox-List-Partial' => '1'])
            ->get(route('email-inbox.index', [
                'tab' => 'customers',
                'needs_reply' => 1,
                'owner' => 'unassigned',
            ]));

        $response->assertOk();
        $response->assertJsonStructure(['list_html', 'needs_reply_count']);
        $this->assertIsString($response->json('list_html'));
        $this->assertStringContainsString('wa-inbox-thread-list', (string) $response->json('list_html'));
    }

    public function test_whatsapp_inbox_list_partial_returns_json_with_filters(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_ID, 'wamid.P15-LIST', 'Partial list', now()->subMinutes(2));

        $response = $this->actingAs($agent)
            ->withHeaders(['X-Inbox-List-Partial' => '1'])
            ->get(route('whatsapp-cloud.inbox', [
                'tab' => 'customers',
                'needs_reply' => 1,
                'owner' => 'unassigned',
                'wa_id' => self::WA_ID,
            ]));

        $response->assertOk();
        $response->assertJsonStructure(['list_html', 'needs_reply_count']);
        $this->assertStringContainsString('wa-inbox-thread-list', (string) $response->json('list_html'));
    }

    public function test_active_messages_html_excludes_email_composer(): void
    {
        $agent = $this->supportAgent();
        $message = $this->createIncomingEmail('thr-p15-compose', 'compose@example.com');

        $response = $this->actingAs($agent)
            ->withHeaders([
                'X-Inbox-List-Partial' => '1',
                'X-Inbox-Event-Thread' => 'thr-p15-compose',
            ])
            ->get(route('email-inbox.index', [
                'thread_id' => 'thr-p15-compose',
                'tab' => 'customers',
                'needs_reply' => 1,
            ]));

        $response->assertOk();
        $html = (string) $response->json('active_messages_html');
        $this->assertNotSame('', $html);
        $this->assertStringContainsString('id="emailInboxMessages"', $html);
        $this->assertStringNotContainsString('id="emailInboxComposer"', $html);
        $this->assertStringNotContainsString('id="emailInboxComposerBody"', $html);
        $this->assertNotNull($message->id);
    }

    public function test_active_messages_html_excludes_whatsapp_composer(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_ID, 'wamid.P15-MSG', 'Bubble sync', now()->subMinutes(1));

        $response = $this->actingAs($agent)
            ->withHeaders([
                'X-Inbox-List-Partial' => '1',
                'X-Inbox-Event-Thread' => self::WA_ID,
            ])
            ->get(route('whatsapp-cloud.inbox', [
                'wa_id' => self::WA_ID,
                'tab' => 'customers',
                'needs_reply' => 1,
            ]));

        $response->assertOk();
        $html = (string) $response->json('active_messages_html');
        $this->assertStringContainsString('id="waInboxMessages"', $html);
        $this->assertStringNotContainsString('id="waComposerShell"', $html);
        $this->assertStringNotContainsString('id="waComposerTextarea"', $html);
    }

    public function test_email_inbound_reply_and_archive_dispatch_events_and_broadcast_failures_do_not_break_requests(): void
    {
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response([
                'id' => 'out-p15',
                'threadId' => 'thr-p15-bc',
            ], 200),
        ]);

        $broadcast = $this->spy(InboxLiveBroadcastService::class);

        $agent = $this->supportAgent();
        $message = $this->createIncomingEmail('thr-p15-bc', 'bc@example.com');

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Help',
            'body_html' => '<p>Reply</p>',
        ])->assertOk();

        $broadcast->shouldHaveReceived('notifyEmailInboxChange')
            ->with('outbound', 'thr-p15-bc')
            ->once();

        $this->actingAs($agent)->postJson(route('email-inbox.threads.archive', ['threadId' => 'thr-p15-bc']))
            ->assertOk();

        $broadcast->shouldHaveReceived('notifyEmailInboxChange')
            ->with('state', 'thr-p15-bc')
            ->once();

        $broadcaster = Mockery::mock(ResilientRealtimeBroadcaster::class);
        $broadcaster->shouldReceive('dispatch')->andThrow(new \RuntimeException('Ably quota exceeded'));
        $this->app->instance(ResilientRealtimeBroadcaster::class, $broadcaster);

        $this->actingAs($agent)->postJson(route('email-inbox.threads.archive', ['threadId' => 'thr-p15-bc']))
            ->assertOk();
    }

    public function test_whatsapp_inbound_and_state_change_dispatch_events(): void
    {
        $broadcast = $this->spy(InboxLiveBroadcastService::class);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '555666777'],
                        'messages' => [[
                            'id' => 'wamid.P15-IN',
                            'from' => self::WA_ID,
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Webhook inbound'],
                        ]],
                    ],
                ]],
            ]],
        ];

        app(WhatsAppCloudWebhookProcessor::class)->process($payload);

        $broadcast->shouldHaveReceived('notifyWhatsAppInboxChange')
            ->with('inbound', self::WA_ID)
            ->once();

        $agent = $this->supportAgent();

        $this->actingAs($agent)->post(route('whatsapp-cloud.threads.archive', ['waId' => self::WA_ID]), [
            '_token' => csrf_token(),
        ])->assertRedirect();

        $broadcast->shouldHaveReceived('notifyWhatsAppInboxChange')
            ->with('state', self::WA_ID)
            ->once();
    }

    public function test_inbox_broadcast_events_use_tiny_shared_channel_payload(): void
    {
        $event = new EmailInboxUpdated('inbound', 'thr-tiny', time());
        $payload = $event->broadcastWith();
        $encoded = json_encode($payload);

        $this->assertSame('private-email-inbox', $event->broadcastOn()[0]->name);
        $this->assertSame('thr-tiny', $payload['thread_key']);
        $this->assertIsString($encoded);
        $this->assertLessThan(200, strlen($encoded));

        $waEvent = new WhatsAppInboxUpdated('state', self::WA_ID, time());
        $this->assertSame('private-whatsapp-inbox', $waEvent->broadcastOn()[0]->name);
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create([
            'name' => 'Agent P15',
            'bonvoice_extension' => '7015',
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function seedInbound(string $waId, string $wamid, string $body, $at): void
    {
        WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => $at,
        ]);
    }

    private function createIncomingEmail(string $threadId, string $fromEmail): IncomingEmailMessage
    {
        return IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'channel' => 'support',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-'.$threadId,
            'thread_id' => $threadId,
            'from_email' => $fromEmail,
            'from_name' => 'Cust',
            'to_emails' => ['support@radiumbox.com'],
            'subject' => 'Help',
            'preview' => 'Help body',
            'received_at' => '2026-12-11 10:00:00',
            'attachment_count' => 0,
            'status' => IncomingEmailMessageStatus::Received,
        ]);
    }
}