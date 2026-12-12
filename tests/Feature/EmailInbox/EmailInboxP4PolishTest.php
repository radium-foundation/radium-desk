<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IntakeChannel;
use App\Enums\IncomingEmailClassification;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Enums\OutgoingEmailMessageStatus;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\ZeptomailOutboundEmail;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmailInboxP4PolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.inbox.not_before' => '2026-12-11 00:00:00',
            'inbound_email.gmail.api_base_url' => 'https://gmail.googleapis.com',
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_text_first_render_omits_heavy_html_and_html_endpoint_is_auth_gated(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-text-first';

        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'fixture-html',
            'rfc_message_id' => '<html-body@test.local>',
            'thread_id' => $threadId,
            'from_email' => 'invoice@vendor.example',
            'subject' => 'Invoice attached',
            'preview' => 'Invoice summary',
            'received_at' => '2026-12-11 09:00:00',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
            'raw_payload' => [
                'body_html' => '<p>Visible</p><script>alert(1)</script><style>.x{color:red}</style>',
                'body_text' => "Visible\n\nOn Mon, Jan 1 Writer wrote:\n> quoted",
            ],
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $inbound = collect($detail['messages'])->firstWhere('type', 'inbound');
        $this->assertNotNull($inbound);
        $this->assertNull($inbound['body_html']);
        $this->assertStringContainsString('Visible', (string) $inbound['body_text']);
        $this->assertTrue((bool) ($inbound['has_full_html'] ?? false));

        $message = IncomingEmailMessage::query()->where('thread_id', $threadId)->firstOrFail();
        $this->actingAs($agent)
            ->getJson(route('email-inbox.messages.html', ['incomingEmailMessage' => $message->id]))
            ->assertOk()
            ->assertJsonFragment(['html' => '<p>Visible</p>']);

        config(['inbound_email.enabled' => false]);
        $outsider = User::factory()->create(['is_active' => true]);
        $this->actingAs($outsider)
            ->getJson(route('email-inbox.messages.html', ['incomingEmailMessage' => $message->id]))
            ->assertNotFound();
    }

    public function test_sent_tab_isolates_outbound_only_and_zeptomail_threads(): void
    {
        $sender = User::factory()->create();
        OutgoingEmailMessage::query()->create([
            'thread_id' => 'thr-desk-sent',
            'mailbox' => 'support@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'Driver Installation Guide',
            'body_html' => '<p>Guide</p>',
            'status' => OutgoingEmailMessageStatus::Sent,
            'sent_at' => '2026-12-11 10:30:00',
            'sent_by_user_id' => $sender->id,
        ]);

        ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-sent-tab',
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'Zepto dispatch',
            'event_status' => ZeptomailOutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-11 11:00:00',
        ]);

        $service = app(EmailInboxService::class);
        $sent = collect($service->threads(tab: 'sent', needsReplyOnly: false)['threads']);
        $this->assertNotNull($sent->firstWhere('thread_id', 'thr-desk-sent'));
        $this->assertTrue($sent->contains(fn (array $t): bool => ($t['is_zeptomail'] ?? false) && $t['subject'] === 'Zepto dispatch'));

        $auto = collect($service->threads(tab: 'auto', needsReplyOnly: false)['threads']);
        $this->assertFalse($auto->contains(fn (array $row): bool => ($row['subject'] ?? '') === 'Driver Installation Guide'));
        $this->assertEmpty(array_filter($auto->all(), fn (array $t): bool => (bool) ($t['is_zeptomail'] ?? false)));
    }

    public function test_promo_bulk_email_lands_in_auto_with_badge_and_not_needs_reply(): void
    {
        $this->createIncoming([
            'thread_id' => 'thr-promo',
            'from_email' => 'deals@retailer.example',
            'labels' => ['CATEGORY_PROMOTIONS'],
            'headers' => ['list-unsubscribe' => '<mailto:unsub@retailer.example>'],
            'preview' => 'Save 30% this weekend on accessories and more.',
            'received_at' => '2026-12-11 12:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-bank',
            'from_email' => 'alerts@kotak.com',
            'subject' => 'Account statement ready',
            'preview' => 'Your monthly statement is available.',
            'received_at' => '2026-12-11 12:05:00',
        ]);

        $service = app(EmailInboxService::class);
        $buckets = $this->allThreadBuckets();
        $this->assertSame('auto', $buckets['thr-promo']);
        $this->assertSame('others', $buckets['thr-bank']);

        $promoRow = collect($service->threads(tab: 'auto', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', 'thr-promo');
        $this->assertSame('promo', $promoRow['bulk_promo_kind'] ?? null);
        $this->assertFalse((bool) ($promoRow['needs_reply'] ?? true));

        $needsReply = collect($service->threads(needsReplyOnly: true)['threads']);
        $this->assertFalse($needsReply->contains(fn (array $row): bool => ($row['thread_id'] ?? '') === 'thr-promo'));
    }

    public function test_auto_tab_outbound_only_thread_has_stable_timestamp_not_now(): void
    {
        Carbon::setTestNow('2026-12-11 15:47:00');

        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'gmail',
            'provider_message_id' => 'outbound-echo',
            'thread_id' => 'thr-stable-time',
            'from_email' => 'support@radiumbox.com',
            'subject' => 'INQ-SC24924 update',
            'preview' => 'Automated notice',
            'received_at' => '2026-12-11 08:10:00',
            'status' => IncomingEmailMessageStatus::Ignored,
            'classification' => IncomingEmailClassification::OwnOutbound,
            'ignore_reason' => 'own_outbound',
            'labels' => [],
            'headers' => [],
        ]);

        OutgoingEmailMessage::query()->create([
            'thread_id' => 'thr-stable-time',
            'mailbox' => 'support@radiumbox.com',
            'to_email' => 'customer@example.com',
            'subject' => 'INQ-SC24924 update',
            'body_html' => '<p>Sent</p>',
            'status' => OutgoingEmailMessageStatus::Sent,
            'sent_at' => '2026-12-11 08:12:00',
        ]);

        $service = app(EmailInboxService::class);
        $first = collect($service->threads(tab: 'sent', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', 'thr-stable-time');
        $this->assertNotNull($first);

        Carbon::setTestNow('2026-12-11 16:48:00');
        $second = collect($service->threads(tab: 'sent', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', 'thr-stable-time');

        $this->assertSame(
            $first['sort_at']->toIso8601String(),
            $second['sort_at']->toIso8601String(),
        );
        $this->assertSame('08:12:00', $first['sort_at']->format('H:i:s'));

        $sentRows = collect($service->threads(tab: 'sent', needsReplyOnly: false)['threads'])
            ->where('thread_id', 'thr-stable-time');
        $this->assertCount(1, $sentRows);
    }

    public function test_merge_collapses_duplicate_thread_keys_to_single_row(): void
    {
        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'gmail',
            'provider_message_id' => 'dup-a',
            'thread_id' => 'gmail-thread-1',
            'from_email' => 'notify@amazon.com',
            'subject' => 'Shipment',
            'preview' => 'Shipped',
            'received_at' => '2026-12-11 09:00:00',
            'status' => IncomingEmailMessageStatus::Ignored,
            'ignore_reason' => 'known_system_email',
            'labels' => [],
            'headers' => [],
        ]);

        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'gmail',
            'provider_message_id' => 'dup-b',
            'thread_id' => 'msg:999',
            'from_email' => 'notify@amazon.com',
            'subject' => 'Shipment update',
            'preview' => 'Arriving',
            'received_at' => '2026-12-11 09:01:00',
            'status' => IncomingEmailMessageStatus::Ignored,
            'ignore_reason' => 'known_system_email',
            'labels' => [],
            'headers' => [],
            'raw_payload' => ['gmail_thread_id' => 'gmail-thread-1'],
        ]);

        $rows = collect(app(EmailInboxService::class)->threads(tab: 'auto', needsReplyOnly: false)['threads'])
            ->filter(fn (array $row): bool => in_array($row['thread_id'], ['gmail-thread-1', 'msg:999'], true));

        $this->assertCount(1, $rows);
    }

    private function supportAgent(): User
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        return $agent;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createIncoming(array $overrides = []): IncomingEmailMessage
    {
        return IncomingEmailMessage::query()->create(array_merge([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'fixture-'.uniqid(),
            'rfc_message_id' => '<'.uniqid().'@test.local>',
            'thread_id' => 'thr-'.uniqid(),
            'from_email' => 'sender@example.com',
            'subject' => 'Hello',
            'preview' => 'Preview',
            'received_at' => '2026-12-11 09:00:00',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ], $overrides));
    }

    /**
     * @return array<string, string>
     */
    private function allThreadBuckets(): array
    {
        $service = app(EmailInboxService::class);
        $merged = [];
        foreach (['customers', 'others', 'auto', 'sent', 'spam'] as $tab) {
            foreach ($service->threads(tab: $tab, needsReplyOnly: false)['threads'] as $thread) {
                $merged[(string) $thread['thread_id']] = (string) $thread['bucket'];
            }
        }

        return $merged;
    }
}