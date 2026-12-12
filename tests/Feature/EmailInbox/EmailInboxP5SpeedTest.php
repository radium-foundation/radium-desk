<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IntakeChannel;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\ZeptomailOutboundEmail;
use App\Services\IncomingEmail\EmailInboxMessageHtmlService;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class EmailInboxP5SpeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.inbox.not_before' => '2026-12-11 00:00:00',
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_deferred_shell_skips_thread_list_and_hydrates_via_list_partial(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-shell', 'Help', 'Unique Shell Subject XYZ');

        $direct = (string) $this->actingAs($agent)->get(route('email-inbox.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Unique Shell Subject XYZ', $direct);
        $this->assertStringNotContainsString('data-defer-hydration="1"', $direct);

        $shell = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', ['defer' => 1]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('email-inbox-thread-list-skeleton', $shell);
        $this->assertStringContainsString('data-defer-hydration="1"', $shell);
        $this->assertStringNotContainsString('Unique Shell Subject XYZ', $shell);

        $partial = $this->actingAs($agent)
            ->get(route('email-inbox.index', ['list_partial' => 1]))
            ->assertOk()
            ->json();
        $this->assertStringContainsString('Unique Shell Subject XYZ', (string) $partial['list_html']);
    }

    public function test_thread_index_cache_version_bumps_on_archive(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-cache', 'Cache subject', 'Cache Sender');

        $service = app(EmailInboxService::class);
        $versionBefore = (int) Cache::get('email_inbox:index_version', 1);
        $service->threads();
        $this->assertTrue(Cache::has('email_inbox:thread_index:v'.$versionBefore));

        $service->archiveNeedsReply('thr-cache', (int) $agent->id);
        $versionAfter = (int) Cache::get('email_inbox:index_version', 1);
        $this->assertGreaterThan($versionBefore, $versionAfter);
        $service->threads();
        $this->assertTrue(Cache::has('email_inbox:thread_index:v'.$versionAfter));
    }

    public function test_html_to_plain_text_preserves_block_line_breaks_and_table_spacing(): void
    {
        $service = app(EmailInboxMessageHtmlService::class);
        $html = '<p>Hello</p><div>Line two</div><table><tr><td>City</td><td>State</td></tr></table><p>Thanks<br>Team</p>';

        $text = $service->htmlToPlainText($html);
        $this->assertNotNull($text);
        $this->assertStringContainsString("Hello\n", $text);
        $this->assertStringContainsString("Line two\n", $text);
        $this->assertStringContainsString('City State', $text);
        $this->assertStringContainsString("Thanks\nTeam", $text);
    }

    public function test_zeptomail_body_endpoint_uses_payload_outgoing_and_fallback(): void
    {
        $agent = $this->supportAgent();

        $withPayload = ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-body-payload',
            'from_email' => 'mail@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'Payload body',
            'event_status' => ZeptomailOutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-11 10:00:00',
            'raw_payload' => ['body_text' => 'Stored snapshot text'],
        ]);

        $this->actingAs($agent)
            ->get(route('email-inbox.zeptomail.body', ['zeptomailOutboundEmail' => $withPayload->id]))
            ->assertOk()
            ->assertJson([
                'has_body' => true,
                'body_text' => 'Stored snapshot text',
            ]);

        $withOutgoing = ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-body-outgoing',
            'message_id' => '<outbound-msg@test.local>',
            'from_email' => 'mail@radiumbox.com',
            'to_email' => 'match@example.com',
            'subject' => 'Matched outgoing',
            'event_status' => ZeptomailOutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-11 11:00:00',
        ]);

        OutgoingEmailMessage::query()->create([
            'to_email' => 'match@example.com',
            'subject' => 'Matched outgoing',
            'body_text' => 'Body from outgoing row',
            'provider_message_id' => '<outbound-msg@test.local>',
            'mailbox' => 'support@radiumbox.com',
            'sent_at' => '2026-12-11 11:00:00',
        ]);

        $this->actingAs($agent)
            ->get(route('email-inbox.zeptomail.body', ['zeptomailOutboundEmail' => $withOutgoing->id]))
            ->assertOk()
            ->assertJson([
                'has_body' => true,
                'body_text' => 'Body from outgoing row',
            ]);

        $metadataOnly = ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-body-empty',
            'from_email' => 'mail@radiumbox.com',
            'to_email' => 'orphan@example.com',
            'subject' => 'Webhook only',
            'event_status' => ZeptomailOutboundEmail::STATUS_DELIVERED,
            'sent_at' => '2026-12-11 12:00:00',
            'raw_payload' => ['event_name' => ['delivered']],
        ]);

        $this->actingAs($agent)
            ->get(route('email-inbox.zeptomail.body', ['zeptomailOutboundEmail' => $metadataOnly->id]))
            ->assertOk()
            ->assertJson([
                'has_body' => false,
                'body_text' => '',
            ]);
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        return $user;
    }

    private function seedThread(string $threadId, string $subject, ?string $fromName = null): void
    {
        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => $threadId.'-msg',
            'thread_id' => $threadId,
            'from_email' => 'human@unknown.example',
            'from_name' => $fromName,
            'subject' => $subject,
            'preview' => 'Preview',
            'received_at' => '2026-12-11 10:00:00',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ]);
    }
}