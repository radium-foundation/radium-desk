<?php

namespace Tests\Feature\IncomingEmail;

use App\Models\GmailMailboxSyncState;
use App\Models\IncomingEmailMessage;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use App\Services\IncomingEmail\IncomingEmailGmailSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IncomingEmailGmailReceivedAtSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'Asia/Kolkata',
            'inbound_email.enabled' => true,
            'inbound_email.gmail.enabled' => true,
            'inbound_email.gmail.sync_mailboxes' => ['mail@radiumbox.com'],
            'inbound_email.gmail.api_base_url' => 'https://gmail.googleapis.com',
            'inbound_email.gmail.service_account_json' => '{"client_email":"sa@test.iam.gserviceaccount.com","private_key":"unused-in-tests"}',
            'inbound_email.mailboxes' => [
                'mail@radiumbox.com' => 'support',
            ],
            'cache.default' => 'array',
        ]);

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_gmail_sync_stores_received_at_from_internal_date_not_stale_date_header(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 07:52:06', 'Asia/Kolkata'));

        $internalAt = Carbon::parse('2026-12-18 07:51:00', 'Asia/Kolkata');

        GmailMailboxSyncState::query()->create([
            'mailbox' => 'mail@radiumbox.com',
            'history_id' => '1000',
            'enabled_at' => now()->subMinute(),
            'baselined_at' => now()->subMinute(),
        ]);

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/history*' => Http::response([
                'history' => [
                    ['messagesAdded' => [['message' => ['id' => 'msg-received-at', 'threadId' => 'thr-received-at']]]],
                ],
                'historyId' => '1100',
            ], 200),
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/msg-received-at*' => Http::response([
                'id' => 'msg-received-at',
                'threadId' => 'thr-received-at',
                'labelIds' => ['INBOX'],
                'internalDate' => (string) $internalAt->getTimestampMs(),
                'payload' => [
                    'mimeType' => 'text/plain',
                    'headers' => [
                        ['name' => 'From', 'value' => 'customer@example.com'],
                        ['name' => 'To', 'value' => 'mail@radiumbox.com'],
                        ['name' => 'Subject', 'value' => 'Delivery issue'],
                        ['name' => 'Message-ID', 'value' => '<received-at-test@radium.test>'],
                        ['name' => 'Date', 'value' => 'Sat, 6 Dec 2026 21:10:04 +0530'],
                    ],
                    'body' => ['data' => rtrim(strtr(base64_encode('Body'), '+/', '-_'), '=')],
                ],
            ], 200),
        ]);

        app(IncomingEmailGmailSyncService::class)->sync();

        $message = IncomingEmailMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame('2026-12-18 07:51:00', $message->received_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'));
        $this->assertSame((string) $internalAt->getTimestampMs(), (string) ($message->raw_payload['gmail_internal_date_ms'] ?? ''));

        Carbon::setTestNow();
    }
}
