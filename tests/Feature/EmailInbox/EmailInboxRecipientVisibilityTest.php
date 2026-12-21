<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use App\Models\IncomingEmailMessage;
use App\Models\User;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class EmailInboxRecipientVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.reply.enabled' => true,
            'inbound_email.reply.mailboxes' => ['support@radiumbox.com'],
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

    public function test_inbox_payload_and_view_show_to_cc_and_in_cc_badge(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-in-cc';

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'oem@partner.example',
            'from_name' => 'Dileep OEM',
            'subject' => 'Need serial confirmation',
            'preview' => 'Please confirm the serial.',
            'headers' => [
                'to' => '"Dileep, OEM Support" <oem@partner.example>',
                'cc' => 'Radium Support <support@radiumbox.com>',
            ],
            'to_emails' => ['oem@partner.example', 'support@radiumbox.com'],
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $this->assertSame('cc', $detail['recipient_role']);
        $this->assertSame('In CC', $detail['recipient_role_label']);
        $this->assertSame('oem@partner.example', $detail['to_recipients'][0]['email']);
        $this->assertSame('support@radiumbox.com', $detail['cc_recipients'][0]['email']);

        $inbound = collect($detail['messages'])->firstWhere('type', 'inbound');
        $this->assertNotNull($inbound);
        $this->assertSame('cc', $inbound['recipient_role']);
        $this->assertSame('Dileep, OEM Support <oem@partner.example>', $inbound['to_display']);
        $this->assertSame('Radium Support <support@radiumbox.com>', $inbound['cc_display']);

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', [
                'tab' => 'others',
                'needs_reply' => 0,
                'thread_id' => $threadId,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('In CC', $html);
        $this->assertStringContainsString('email-inbox-role-badge--cc', $html);
        $this->assertStringContainsString('email-inbox-from-meta', $html);
        $this->assertStringContainsString('To:', $html);
        $this->assertStringContainsString('oem@partner.example', $html);
        $this->assertStringContainsString('CC:', $html);
        $this->assertStringContainsString('email-inbox-recipient-line--cc', $html);
        $this->assertStringContainsString('support@radiumbox.com', $html);
        $this->assertStringContainsString('email-inbox-reply-context', $html);
        $this->assertStringContainsString('CC thread — reply goes to sender only', $html);
        $this->assertStringContainsString('title="To: Dileep, OEM Support &lt;oem@partner.example&gt; · CC: Radium Support &lt;support@radiumbox.com&gt;"', $html);
        $this->assertStringNotContainsString('Replying on a CC thread.', $html);
        $this->assertStringNotContainsString('Direct (To)', $html);
    }

    public function test_direct_to_thread_shows_direct_badge_in_detail_without_list_cc_pill(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-direct-to';

        $this->createIncoming([
            'thread_id' => $threadId,
            'mailbox' => 'mail@radiumbox.com',
            'from_email' => 'buyer@example.com',
            'from_name' => 'Buyer',
            'subject' => 'Direct question',
            'headers' => [
                'to' => 'Support <support@radiumbox.com>',
            ],
            'to_emails' => ['support@radiumbox.com'],
        ]);

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', [
                'tab' => 'others',
                'needs_reply' => 0,
                'thread_id' => $threadId,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Direct (To)', $html);
        $this->assertStringContainsString('email-inbox-recipient-label--direct', $html);
        $this->assertStringContainsString('email-inbox-direct-dot', $html);
        $this->assertStringNotContainsString('email-inbox-role-badge--to', $html);
        $this->assertStringNotContainsString('email-inbox-role-badge--cc', $html);
        $this->assertStringNotContainsString('email-inbox-role-badge--bcc', $html);
        $this->assertStringNotContainsString('In BCC', $html);
        $this->assertStringNotContainsString('email-inbox-reply-context', $html);
        $this->assertStringContainsString('To:', $html);
        $this->assertStringContainsString('support@radiumbox.com', $html);
    }

    public function test_sister_domain_alias_in_to_shows_direct_badge_for_synced_radiumbox_mailbox(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-cross-domain-alias';

        $this->createIncoming([
            'thread_id' => $threadId,
            'mailbox' => 'mail@radiumbox.com',
            'from_email' => 'buyer@example.com',
            'subject' => 'RD Service question',
            'headers' => [
                'to' => 'Help <info@rdservice.in>',
            ],
            'to_emails' => ['info@rdservice.in'],
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $this->assertSame('to', $detail['recipient_role']);
        $this->assertSame('Direct (To)', $detail['recipient_role_label']);

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', [
                'tab' => 'others',
                'needs_reply' => 0,
                'thread_id' => $threadId,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Direct (To)', $html);
        $this->assertStringContainsString('email-inbox-recipient-label--direct', $html);
        $this->assertStringNotContainsString('In BCC', $html);
    }

    public function test_in_bcc_thread_shows_bcc_badge_and_reply_context(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-in-bcc';

        $this->createIncoming([
            'thread_id' => $threadId,
            'mailbox' => 'mail@radiumbox.com',
            'from_email' => 'buyer@example.com',
            'subject' => 'Quiet copy',
            'headers' => [
                'to' => 'Customer Desk <buyer@example.com>',
                'cc' => 'OEM <oem@partner.example>',
            ],
            'to_emails' => ['buyer@example.com', 'oem@partner.example'],
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $this->assertSame('bcc', $detail['recipient_role']);

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', [
                'tab' => 'others',
                'needs_reply' => 0,
                'thread_id' => $threadId,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('In BCC', $html);
        $this->assertStringContainsString('email-inbox-role-badge--bcc', $html);
        $this->assertStringContainsString('email-inbox-from-meta', $html);
        $this->assertStringContainsString('BCC thread — reply goes to sender only', $html);
        $this->assertStringContainsString('email-inbox-reply-context', $html);
        $this->assertStringContainsString('oem@partner.example', $html);
        $this->assertStringNotContainsString('Replying on a BCC thread.', $html);
    }

    public function test_empty_headers_do_not_render_misleading_role_badge(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-unknown-role';

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'legacy@example.com',
            'subject' => 'Legacy headers',
            'headers' => [],
            'to_emails' => [],
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $this->assertSame('unknown', $detail['recipient_role']);
        $this->assertNull($detail['recipient_role_label']);

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', [
                'tab' => 'others',
                'needs_reply' => 0,
                'thread_id' => $threadId,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('email-inbox-role-badge--to', $html);
        $this->assertStringNotContainsString('email-inbox-role-badge--cc', $html);
        $this->assertStringNotContainsString('email-inbox-role-badge--bcc', $html);
        $this->assertStringNotContainsString('Direct (To)', $html);
        $this->assertStringNotContainsString('In CC', $html);
        $this->assertStringNotContainsString('In BCC', $html);
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        return $user;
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
            'subject' => 'Subject',
            'preview' => 'Preview',
            'received_at' => '2026-12-11 10:00:00',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ], $overrides));
    }
}
