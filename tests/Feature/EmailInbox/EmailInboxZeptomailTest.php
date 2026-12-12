<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IntakeChannel;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\User;
use App\Models\ZeptomailOutboundEmail;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class EmailInboxZeptomailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_zeptomail_rows_appear_only_on_sent_tab_and_respect_not_before(): void
    {
        ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-auto-1',
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'After cutover',
            'event_status' => ZeptomailOutboundEmail::STATUS_DELIVERED,
            'sent_at' => '2026-12-11 10:00:00',
        ]);

        ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-legacy',
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'legacy@example.com',
            'subject' => 'Before cutover',
            'event_status' => ZeptomailOutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-10 23:59:00',
        ]);

        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'fixture-needs-reply',
            'rfc_message_id' => '<needs-reply@test.local>',
            'thread_id' => 'thr-needs-reply',
            'from_email' => 'human@unknown.example',
            'subject' => 'Help',
            'preview' => 'Preview',
            'received_at' => '2026-12-11 11:00:00',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ]);

        $service = app(EmailInboxService::class);
        $sentThreads = collect($service->threads(tab: 'sent', needsReplyOnly: false)['threads']);
        $this->assertTrue($sentThreads->contains(fn (array $t): bool => ($t['is_zeptomail'] ?? false) && $t['subject'] === 'After cutover'));
        $this->assertFalse($sentThreads->contains(fn (array $t): bool => ($t['subject'] ?? '') === 'Before cutover'));

        $autoThreads = collect($service->threads(tab: 'auto', needsReplyOnly: false)['threads']);
        $this->assertEmpty(array_filter($autoThreads->all(), fn (array $t): bool => (bool) ($t['is_zeptomail'] ?? false)));

        foreach (['customers', 'others'] as $tab) {
            $tabThreads = $service->threads(tab: $tab, needsReplyOnly: false)['threads'];
            $this->assertEmpty(array_filter($tabThreads, fn (array $t): bool => (bool) ($t['is_zeptomail'] ?? false)));
        }

        $needsReply = $service->threads(tab: 'customers', needsReplyOnly: true)['threads'];
        $this->assertEmpty(array_filter($needsReply, fn (array $t): bool => (bool) ($t['is_zeptomail'] ?? false)));
    }

    public function test_zeptomail_thread_detail_is_read_only(): void
    {
        $mail = ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-detail',
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'Shipment notice',
            'event_status' => ZeptomailOutboundEmail::STATUS_DELIVERED,
            'sent_at' => '2026-12-11 12:00:00',
            'delivered_at' => '2026-12-11 12:05:00',
        ]);

        $detail = app(EmailInboxService::class)->threadDetail(ZeptomailOutboundEmail::inboxThreadId((int) $mail->id));
        $this->assertTrue($detail['is_zeptomail']);
        $this->assertSame('sent', $detail['bucket']);
        $this->assertNull($detail['reply_incoming_message_id']);
        $this->assertSame('Delivered', $detail['zeptomail']['status_label']);
    }

    public function test_zeptomail_auto_list_uses_customer_name_and_hides_branding_pills(): void
    {
        $creator = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD3201753',
            'serial_number' => 'SN-P10',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'JOHN MATHEWS',
            'customer_email' => 'akshaya175@gmail.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-customer-row',
            'order_id' => $order->id,
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'akshaya175@gmail.com',
            'subject' => 'Your shipment is on the way',
            'event_status' => ZeptomailOutboundEmail::STATUS_OPENED,
            'sent_at' => '2026-12-11 10:00:00',
        ]);

        $threads = collect(app(EmailInboxService::class)->threads(tab: 'sent', needsReplyOnly: false)['threads']);
        $row = $threads->first(fn (array $t): bool => ($t['is_zeptomail'] ?? false) && $t['subject'] === 'Your shipment is on the way');
        $this->assertNotNull($row);
        $this->assertSame('JOHN MATHEWS', $row['display_title']);
        $this->assertSame('RD3201753 · akshaya175@gmail.com', $row['display_subtitle']);
        $this->assertSame('Opened', $row['zeptomail_status_label']);

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        $html = (string) $this->actingAs($agent)->get(route('email-inbox.index', ['tab' => 'sent', 'sync' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('JOHN MATHEWS', $html);
        $this->assertStringContainsString('wa-inbox-delivery-status-pill', $html);
        $this->assertStringContainsString('>Opened<', $html);
        $this->assertStringNotContainsString('email-inbox-zeptomail-pill', $html);
        $this->assertDoesNotMatchRegularExpression('/wa-inbox-owner-chip[^>]*>\s*ZM\s*</', $html);
    }

    public function test_zeptomail_detail_pane_omits_zeptomail_badge(): void
    {
        $mail = ZeptomailOutboundEmail::query()->create([
            'request_id' => 'zm-detail-pane',
            'from_email' => 'notify@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'Status detail',
            'event_status' => ZeptomailOutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-11 12:30:00',
        ]);

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $html = (string) $this->actingAs($agent)
            ->withHeaders(['X-Inbox-Partial' => '1'])
            ->get(route('email-inbox.index', [
                'tab' => 'sent',
                'thread_id' => ZeptomailOutboundEmail::inboxThreadId((int) $mail->id),
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('>ZeptoMail<', $html);
        $this->assertStringContainsString('email-inbox-delivery-badge--sent', $html);
        $this->assertStringContainsString('>Sent<', $html);
    }
}