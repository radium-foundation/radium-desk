<?php

namespace Tests\Feature\Inbox;

use App\Models\EmailInboxThreadState;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxAcknowledgmentDetector;
use App\Services\Inbox\InboxPerformanceService;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InboxP18PerformanceAndAckTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'inbound_email.enabled' => true,
        ]);
    }

    public function test_acknowledgment_detector_flags_closing_messages_only_after_recent_outbound(): void
    {
        $detector = app(InboxAcknowledgmentDetector::class);

        $this->assertTrue($detector->isClosingAckBody('👍'));
        $this->assertTrue($detector->isClosingAckBody('ok'));
        $this->assertTrue($detector->isClosingAckBody('Thank you sir'));
        $this->assertFalse($detector->isClosingAckBody('ok when will it arrive?'));

        $inboundOnly = $this->waMessage('inbound', 'wamid.ACK-ONLY', 'ok', now()->subMinute());
        $this->assertFalse($detector->isWhatsAppClosingAck($inboundOnly));

        $this->waMessage('outbound', 'wamid.ACK-OUT', 'Your order is shipped', now()->subMinutes(10), false);
        $ack = $this->waMessage('inbound', 'wamid.ACK-IN', 'ok', now());
        $this->assertTrue($detector->isWhatsAppClosingAck($ack));
    }

    public function test_closing_ack_threads_suppress_red_sla_dot_on_whatsapp_inbox(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-07-06 11:25:00', $tz));

        $this->waMessage('inbound', 'wamid.P18-DELAY', 'Question', Carbon::parse('2026-07-06 10:50:00', $tz));
        $this->waMessage('outbound', 'wamid.P18-OUT', 'Answer', Carbon::parse('2026-07-06 10:55:00', $tz), false, $agent->id);
        $this->waMessage('inbound', 'wamid.P18-ACK', '👍', Carbon::parse('2026-07-06 11:20:00', $tz));

        $payload = app(WhatsAppCloudInboxService::class)->threads(
            tab: 'customers',
            needsReplyOnly: true,
            preferredWaId: self::WA_ID,
        );

        $this->assertNotEmpty($payload['threads']);
        $thread = $payload['threads'][0];
        $this->assertTrue($thread['needs_reply']);
        $this->assertTrue($thread['is_closing_ack']);
        $this->assertSame('wa-inbox-dot--closing-ack', $thread['sla_dot_class']);
        $this->assertNotSame('wa-inbox-dot--delayed', $thread['sla_dot_class']);

        Carbon::setTestNow();
    }

    public function test_archive_records_dismissed_by_user_and_clears_on_next_inbound(): void
    {
        $agent = $this->supportAgent();
        $this->waMessage('inbound', 'wamid.P18-ARCH', 'Please help', now()->subMinutes(5));

        $this->actingAs($agent)->post(route('whatsapp-cloud.threads.archive', self::WA_ID), [
            'needs_reply' => '1',
        ])->assertRedirect();

        $contact = WhatsAppCloudContact::query()->where('wa_id', self::WA_ID)->first();
        $this->assertNotNull($contact?->needs_reply_dismissed_at);
        $this->assertSame($agent->id, (int) $contact->needs_reply_dismissed_by_user_id);

        $this->waMessage('inbound', 'wamid.P18-ARCH-2', 'New question', now());
        app(WhatsAppCloudInboxService::class)->clearNeedsReplyDismissOnInbound(self::WA_ID);
        $contact->refresh();
        $this->assertNull($contact->needs_reply_dismissed_at);
        $this->assertNull($contact->needs_reply_dismissed_by_user_id);
    }

    public function test_email_archive_records_dismissed_by_user(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-p18-archive';
        $this->createIncomingEmail($threadId);

        $this->actingAs($agent)->postJson(route('email-inbox.threads.archive', ['threadId' => $threadId]))
            ->assertOk();

        $state = EmailInboxThreadState::query()->where('thread_id', $threadId)->first();
        $this->assertNotNull($state?->needs_reply_dismissed_at);
        $this->assertSame($agent->id, (int) $state->needs_reply_dismissed_by_user_id);
    }

    public function test_email_unarchive_clears_dismissed_state_and_restores_needs_reply_filter(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-p8-email-unarchive';
        $this->createIncomingEmail($threadId);
        $emailInbox = app(EmailInboxService::class);

        $this->assertTrue(
            collect($emailInbox->threads(needsReplyOnly: true)['threads'])->contains(
                fn (array $row): bool => $row['thread_id'] === $threadId && $row['needs_reply'],
            ),
        );

        $this->actingAs($agent)->postJson(route('email-inbox.threads.archive', ['threadId' => $threadId]))
            ->assertOk();

        $state = EmailInboxThreadState::query()->where('thread_id', $threadId)->first();
        $this->assertNotNull($state?->needs_reply_dismissed_at);

        $this->assertFalse(
            collect($emailInbox->threads(needsReplyOnly: true)['threads'])->contains(
                fn (array $row): bool => $row['thread_id'] === $threadId,
            ),
        );

        $this->actingAs($agent)->postJson(route('email-inbox.threads.unarchive', ['threadId' => $threadId]))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $state->refresh();
        $this->assertNull($state->needs_reply_dismissed_at);
        $this->assertNull($state->needs_reply_dismissed_by_user_id);

        $this->assertTrue(
            collect($emailInbox->threads(needsReplyOnly: true)['threads'])->contains(
                fn (array $row): bool => $row['thread_id'] === $threadId && $row['needs_reply'],
            ),
        );
    }

    public function test_whatsapp_unarchive_clears_dismissed_state_and_restores_needs_reply_filter(): void
    {
        $agent = $this->supportAgent();
        $this->waMessage('inbound', 'wamid.P8-UNARCH', 'Need help', now()->subMinutes(5));
        $waInbox = app(WhatsAppCloudInboxService::class);

        $this->assertTrue(
            collect($waInbox->threads(tab: 'customers', needsReplyOnly: true)['threads'])->contains(
                fn (array $row): bool => $row['wa_id'] === self::WA_ID && $row['needs_reply'],
            ),
        );

        $this->actingAs($agent)->post(route('whatsapp-cloud.threads.archive', self::WA_ID), [
            'needs_reply' => '1',
        ])->assertRedirect();

        $contact = WhatsAppCloudContact::query()->where('wa_id', self::WA_ID)->first();
        $this->assertNotNull($contact?->needs_reply_dismissed_at);

        $this->assertFalse(
            collect($waInbox->threads(tab: 'customers', needsReplyOnly: true)['threads'])->contains(
                fn (array $row): bool => $row['wa_id'] === self::WA_ID,
            ),
        );

        $this->actingAs($agent)->post(route('whatsapp-cloud.threads.unarchive', self::WA_ID), [
            'needs_reply' => '1',
        ])->assertRedirect()
            ->assertSessionHas('status', 'Restored to Needs Reply.');

        $contact->refresh();
        $this->assertNull($contact->needs_reply_dismissed_at);
        $this->assertNull($contact->needs_reply_dismissed_by_user_id);

        $this->assertTrue(
            collect($waInbox->threads(tab: 'customers', needsReplyOnly: true)['threads'])->contains(
                fn (array $row): bool => $row['wa_id'] === self::WA_ID && $row['needs_reply'],
            ),
        );
    }

    public function test_inbox_performance_route_is_admin_only_and_reports_metrics(): void
    {
        $agent = $this->supportAgent();
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->actingAs($agent)->get(route('operations.inbox-performance'))->assertForbidden();

        $this->waMessage('inbound', 'wamid.P18-PERF', 'Help me', now()->subMinutes(30));
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response(['messages' => [['id' => 'm-out-perf']]], 200),
        ]);
        $this->actingAs($agent)->post(route('whatsapp-cloud.threads.reply', self::WA_ID), [
            'body' => 'On it now',
            'needs_reply' => '1',
            'tab' => 'customers',
        ])->assertRedirect();

        $report = app(InboxPerformanceService::class)->buildReport('today', 'whatsapp');
        $row = collect($report['agents'])->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($row);
        $this->assertGreaterThanOrEqual(1, (int) $row['replied']);
        $this->assertGreaterThanOrEqual(1, (int) $row['messages_sent']);

        $this->actingAs($admin)->get(route('operations.inbox-performance'))->assertOk();
    }

    private function supportAgent(string $name = 'Support Agent'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function waMessage(
        string $direction,
        string $wamid,
        string $body,
        Carbon $at,
        bool $autoReply = false,
        ?int $sentByUserId = null,
    ): WhatsAppCloudMessage {
        Order::query()->firstOrCreate(
            ['customer_phone' => '9876543210'],
            [
                'order_id' => 'RD-P18',
                'serial_number' => 'SN-P18',
                'product_name' => 'MFS',
                'device_model' => 'MFS',
                'transaction_id' => 'TX-P18',
                'customer_name' => 'Cust',
                'customer_email' => 'p18@example.com',
                'status' => 'active',
                'created_by' => User::factory()->create()->id,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ],
        );

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => $direction,
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'is_auto_reply' => $autoReply,
            'sent_by_user_id' => $sentByUserId,
        ]);
        $message->forceFill([
            'created_at' => $at,
            'updated_at' => $at,
        ])->saveQuietly();

        return $message->fresh();
    }

    private function createIncomingEmail(string $threadId): void
    {
        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'channel' => 'support',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-'.$threadId,
            'thread_id' => $threadId,
            'from_email' => 'customer@example.com',
            'from_name' => 'Customer',
            'to_emails' => ['support@radiumbox.com'],
            'subject' => 'Need help',
            'preview' => 'Please assist',
            'received_at' => now()->subMinutes(10),
            'attachment_count' => 0,
            'status' => IncomingEmailMessageStatus::Received,
        ]);
    }
}