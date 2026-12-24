<?php

namespace Tests\Feature\Mail;

use App\Mail\NotificationMail;
use App\Models\EmailSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailSoftBounceSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST_ID = 'req-p1-soft-bounce-001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'array',
            'mail.hard_bounce_suppression_enabled' => true,
            'mail.soft_bounce_cooldown_enabled' => true,
            'mail.soft_bounce_cooldown_days' => 14,
            'mail.nxdomain_guard_enabled' => false,
            'inbound_email.zeptomail.webhook_secret' => 'test-webhook-secret',
        ]);
    }

    public function test_mailbox_full_soft_bounce_webhook_suppresses_follow_up_outbound_mail(): void
    {
        $this->postJson(route('webhooks.zeptomail'), $this->mailboxFullSoftBouncePayload(), $this->authHeaders())
            ->assertOk();

        $suppression = EmailSuppression::query()->where('email', 'fullbox@example.com')->first();
        $this->assertNotNull($suppression);
        $this->assertSame(EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL, $suppression->reason);

        $before = $this->arrayMailCount();
        Mail::to('fullbox@example.com')->send(new NotificationMail('Retry', htmlBody: '<p>hi</p>'));
        $this->assertSame($before, $this->arrayMailCount());
    }

    public function test_soft_bounce_cooldown_expires_after_fourteen_days_and_mail_sends_again(): void
    {
        $suppressedAt = Carbon::parse('2026-12-01T10:00:00Z');

        EmailSuppression::query()->create([
            'email' => 'fullbox@example.com',
            'reason' => EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => $suppressedAt,
        ]);

        Carbon::setTestNow($suppressedAt->copy()->addDays(13));
        $blockedBefore = $this->arrayMailCount();
        Mail::to('fullbox@example.com')->send(new NotificationMail('Still blocked', htmlBody: '<p>x</p>'));
        $this->assertSame($blockedBefore, $this->arrayMailCount());

        Carbon::setTestNow($suppressedAt->copy()->addDays(14));
        Mail::to('fullbox@example.com')->send(new NotificationMail('Allowed', htmlBody: '<p>ok</p>'));
        $this->assertSame($blockedBefore + 1, $this->arrayMailCount());

        $row = EmailSuppression::query()->where('email', 'fullbox@example.com')->first();
        $this->assertNotNull($row?->released_at);

        Carbon::setTestNow();
    }

    public function test_soft_bounce_does_not_downgrade_existing_hard_bounce_suppression(): void
    {
        EmailSuppression::query()->create([
            'email' => 'fullbox@example.com',
            'reason' => EmailSuppression::REASON_HARD_BOUNCE,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now(),
        ]);

        $this->postJson(route('webhooks.zeptomail'), $this->mailboxFullSoftBouncePayload(), $this->authHeaders())
            ->assertOk();

        $row = EmailSuppression::query()->where('email', 'fullbox@example.com')->first();
        $this->assertSame(EmailSuppression::REASON_HARD_BOUNCE, $row?->reason);
    }

    public function test_delivered_webhook_releases_temporary_soft_bounce_but_not_hard_bounce(): void
    {
        EmailSuppression::query()->create([
            'email' => 'fullbox@example.com',
            'reason' => EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now()->subDay(),
        ]);

        $this->postJson(route('webhooks.zeptomail'), $this->deliveredPayload(), $this->authHeaders())
            ->assertOk();

        $row = EmailSuppression::query()->where('email', 'fullbox@example.com')->first();
        $this->assertNotNull($row?->released_at);

        EmailSuppression::query()->where('email', 'fullbox@example.com')->update([
            'reason' => EmailSuppression::REASON_HARD_BOUNCE,
            'released_at' => null,
        ]);

        $this->postJson(route('webhooks.zeptomail'), $this->deliveredPayload('req-delivered-2'), $this->authHeaders())
            ->assertOk();

        $hard = EmailSuppression::query()->where('email', 'fullbox@example.com')->first();
        $this->assertNull($hard?->released_at);
        $this->assertSame(EmailSuppression::REASON_HARD_BOUNCE, $hard?->reason);
    }

    public function test_opened_webhook_releases_temporary_soft_bounce_cooldown(): void
    {
        EmailSuppression::query()->create([
            'email' => 'fullbox@example.com',
            'reason' => EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now()->subDay(),
        ]);

        $this->postJson(route('webhooks.zeptomail'), $this->openedPayload(), $this->authHeaders())
            ->assertOk();

        $row = EmailSuppression::query()->where('email', 'fullbox@example.com')->first();
        $this->assertNotNull($row?->released_at);
    }

    public function test_system_alert_header_bypasses_soft_bounce_suppression(): void
    {
        EmailSuppression::query()->create([
            'email' => 'fullbox@example.com',
            'reason' => EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now(),
        ]);

        $before = $this->arrayMailCount();
        Mail::to('fullbox@example.com')->send(new NotificationMail('[Desk Alert] quota issue', htmlBody: '<p>alert</p>'));
        $this->assertSame($before + 1, $this->arrayMailCount());
    }

  /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return ['X-ZeptoMail-Webhook-Secret' => 'test-webhook-secret'];
    }

    private function arrayMailCount(): int
    {
        /** @var Mailer $mailer */
        $mailer = Mail::mailer('array');
        $transport = $mailer->getSymfonyTransport();

        return $transport->messages()->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function mailboxFullSoftBouncePayload(): array
    {
        return [
            'event_name' => ['softbounce'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID,
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-11T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'fullbox@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                    'event_data' => [
                        [
                            'object' => 'softbounce',
                            'details' => [
                                [
                                    'reason' => 'mailbox-full',
                                    'bounced_recipient' => 'fullbox@example.com',
                                    'time' => '2026-12-11T10:10:00Z',
                                    'diagnostic_message' => '452 4.2.2 Mailbox full',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveredPayload(string $requestId = 'req-delivered-1'): array
    {
        return [
            'event_name' => ['delivered'],
            'event_message' => [
                [
                    'request_id' => $requestId,
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-12T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'fullbox@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function openedPayload(): array
    {
        return [
            'event_name' => ['email_open'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID.'-open',
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-12T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'fullbox@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                ],
            ],
        ];
    }
}