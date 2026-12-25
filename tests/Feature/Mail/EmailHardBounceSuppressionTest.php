<?php

namespace Tests\Feature\Mail;

use App\Mail\NotificationMail;
use App\Models\EmailSuppression;
use App\Models\ZeptomailOutboundEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailHardBounceSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST_ID = 'req-p10-suppression-001';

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

    public function test_hard_bounce_webhook_creates_suppression_row_and_greylist_soft_bounce_does_not(): void
    {
        $this->postJson(route('webhooks.zeptomail'), $this->hardBouncePayload(), $this->authHeaders())
            ->assertOk();

        $suppression = EmailSuppression::query()->where('email', 'bounced@example.com')->first();
        $this->assertNotNull($suppression);
        $this->assertSame(EmailSuppression::REASON_HARD_BOUNCE, $suppression->reason);
        $this->assertSame(EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK, $suppression->source);
        $this->assertNull($suppression->released_at);

        $this->postJson(route('webhooks.zeptomail'), $this->softBouncePayload(), $this->authHeaders())
            ->assertOk();

        $this->assertSame(1, EmailSuppression::query()->count());
        $this->assertNull(EmailSuppression::query()->where('email', 'buyer@example.com')->first());
    }

    public function test_suppressed_recipient_aborts_send_and_increments_hit_count_without_exception(): void
    {
        EmailSuppression::query()->create([
            'email' => 'blocked@example.com',
            'reason' => EmailSuppression::REASON_HARD_BOUNCE,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now(),
            'hit_count' => 0,
        ]);

        $before = $this->arrayMailCount();
        Mail::to('blocked@example.com')->send(new NotificationMail('Blocked test', htmlBody: '<p>Hello</p>'));
        $after = $this->arrayMailCount();

        $this->assertSame($before, $after);

        $row = EmailSuppression::query()->where('email', 'blocked@example.com')->first();
        $this->assertSame(1, $row?->hit_count);
        $this->assertNotNull($row?->last_blocked_at);
    }

    public function test_internal_radiumbox_addresses_are_never_suppressed(): void
    {
        EmailSuppression::query()->create([
            'email' => 'ops@radiumbox.com',
            'reason' => EmailSuppression::REASON_HARD_BOUNCE,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now(),
        ]);

        $before = $this->arrayMailCount();
        Mail::to('ops@radiumbox.com')->send(new NotificationMail('Internal', htmlBody: '<p>OK</p>'));
        $after = $this->arrayMailCount();

        $this->assertSame($before + 1, $after);
    }

    public function test_release_command_allows_sending_again(): void
    {
        EmailSuppression::query()->create([
            'email' => 'releaseme@example.com',
            'reason' => EmailSuppression::REASON_HARD_BOUNCE,
            'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            'suppressed_at' => now(),
        ]);

        $blockedBefore = $this->arrayMailCount();
        Mail::to('releaseme@example.com')->send(new NotificationMail('Blocked', htmlBody: '<p>x</p>'));
        $this->assertSame($blockedBefore, $this->arrayMailCount());

        Artisan::call('mail:suppressions', ['--release' => 'releaseme@example.com']);

        Mail::to('releaseme@example.com')->send(new NotificationMail('Allowed', htmlBody: '<p>ok</p>'));
        $this->assertSame($blockedBefore + 1, $this->arrayMailCount());
    }

    public function test_zoho_csv_import_dry_run_and_apply_are_idempotent(): void
    {
        $path = base_path('tests/fixtures/zoho-suppression-list.csv');

        Artisan::call('mail:suppressions', ['--import-zoho-csv' => $path]);
        $this->assertSame(0, EmailSuppression::query()->count());

        Artisan::call('mail:suppressions', [
            '--import-zoho-csv' => $path,
            '--apply' => true,
        ]);
        $this->assertSame(1, EmailSuppression::query()->count());
        $row = EmailSuppression::query()->first();
        $this->assertSame('bad.customer@example.com', $row?->email);
        $this->assertSame(EmailSuppression::REASON_ZOHO_IMPORT, $row?->reason);

        Artisan::call('mail:suppressions', [
            '--import-zoho-csv' => $path,
            '--apply' => true,
        ]);
        $this->assertSame(1, EmailSuppression::query()->count());
    }

    public function test_hard_bounce_webhook_does_not_suppress_internal_recipient(): void
    {
        $payload = $this->hardBouncePayload();
        $payload['event_message'][0]['event_data'][0]['details'][0]['bounced_recipient'] = 'internal@radiumbox.com';
        $payload['event_message'][0]['email_info']['to'][0]['email_address']['address'] = 'internal@radiumbox.com';

        $this->postJson(route('webhooks.zeptomail'), $payload, $this->authHeaders())->assertOk();

        $this->assertNull(EmailSuppression::query()->where('email', 'internal@radiumbox.com')->first());
    }

    public function test_real_smtp_hard_bounce_diagnostic_still_creates_suppression_row(): void
    {
        $payload = $this->hardBouncePayload();
        $payload['event_message'][0]['request_id'] = 'req-p22-real-hard-bounce';
        $payload['event_message'][0]['event_data'][0]['details'][0]['diagnostic_message'] =
            '550 5.1.1 User unknown';

        $this->postJson(route('webhooks.zeptomail'), $payload, $this->authHeaders())
            ->assertOk();

        $suppression = EmailSuppression::query()->where('email', 'bounced@example.com')->first();
        $this->assertNotNull($suppression);
        $this->assertStringContainsString('550', (string) $suppression->diagnostic);
    }

    public function test_zeptomail_554_suppression_webhook_logs_outbound_without_new_local_suppression(): void
    {
        $payload = $this->zeptomailRecipientSuppressionPayload();

        $this->postJson(route('webhooks.zeptomail'), $payload, $this->authHeaders())
            ->assertOk();

        $this->assertNull(EmailSuppression::query()->where('email', 'gmail-user@example.com')->first());
        $this->assertNotNull(
            ZeptomailOutboundEmail::query()->where('request_id', 'req-p22-zeptomail-suppressed')->first()
        );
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
    private function hardBouncePayload(): array
    {
        return [
            'event_name' => ['hardbounce'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID,
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-11T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'bounced@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                    'event_data' => [
                        [
                            'object' => 'hardbounce',
                            'details' => [
                                [
                                    'reason' => 'bad-mailbox',
                                    'bounced_recipient' => 'bounced@example.com',
                                    'time' => '2026-12-11T10:10:00Z',
                                    'diagnostic_message' => '550 5.1.1 User unknown',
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
    private function softBouncePayload(): array
    {
        return [
            'event_name' => ['softbounce'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID.'-soft',
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-11T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'buyer@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                    'event_data' => [
                        [
                            'object' => 'softbounce',
                            'details' => [
                                [
                                    'reason' => 'greylisted',
                                    'bounced_recipient' => 'buyer@example.com',
                                    'time' => '2026-12-11T10:10:00Z',
                                    'diagnostic_message' => '451 4.7.1 Try again later',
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
    private function zeptomailRecipientSuppressionPayload(): array
    {
        return [
            'event_name' => ['hardbounce'],
            'event_message' => [
                [
                    'request_id' => 'req-p22-zeptomail-suppressed',
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-25T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'gmail-user@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                    'event_data' => [
                        [
                            'object' => 'hardbounce',
                            'details' => [
                                [
                                    'reason' => 'email-suppression',
                                    'bounced_recipient' => 'gmail-user@example.com',
                                    'time' => '2026-12-25T10:10:00Z',
                                    'diagnostic_message' => '554 5.1.8 Email sending to the recipient is suppressed',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}