<?php

namespace Tests\Feature\IncomingEmail;

use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\User;
use App\Services\IncomingEmail\IncomingEmailGmailSpamRescueService;
use App\Services\IncomingEmail\IncomingEmailIngestService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GmailSpamRescueTest extends TestCase
{
    use RefreshDatabase;

    private const MAILBOX = 'mail@radiumbox.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.gmail.enabled' => true,
            'inbound_email.gmail.spam_rescue.enabled' => true,
            'inbound_email.gmail.spam_rescue.lookback_days' => 2,
            'inbound_email.gmail.spam_rescue.max_messages_per_run' => 50,
            'inbound_email.gmail.sync_mailboxes' => [self::MAILBOX],
            'inbound_email.gmail.api_base_url' => 'https://gmail.googleapis.com',
            'inbound_email.gmail.service_account_json' => '{"client_email":"sa@test.iam.gserviceaccount.com","private_key":"unused-in-tests"}',
            'inbound_email.mailboxes' => [self::MAILBOX => 'support'],
            'cashfree.system_user_email' => 'superadmin@radium.local',
            'service_case_assignment.automation_grace_period_enabled' => false,
            'service_case_assignment.round_robin_enabled' => false,
            'cache.default' => 'array',
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        User::factory()->create([
            'name' => 'System',
            'email' => 'superadmin@radium.local',
        ]);

        $this->mock(\App\Services\IncomingEmail\Gmail\GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_rescues_spam_from_existing_customer_even_with_empty_subject(): void
    {
        $this->seedOrderWithCustomerEmail('known.customer@example.com');

        $this->fakeSpamHttp('msg-customer', [
            'from' => 'Known Customer <known.customer@example.com>',
            'subject' => '',
            'body' => 'Please call me back.',
        ]);

        $result = app(IncomingEmailGmailSpamRescueService::class)->rescue(dryRun: false);

        $this->assertSame(1, $result['matched']);
        $this->assertSame(1, $result['rescued']);
        $this->assertSame('existing_customer', $result['matches'][0]['match_reason']);

        $message = IncomingEmailMessage::query()->where('provider_message_id', 'msg-customer')->first();
        $this->assertNotNull($message);
        $this->assertSame('known.customer@example.com', $message->from_email);
    }

    public function test_rescues_spam_with_radium_order_id_from_unknown_sender(): void
    {
        $this->fakeSpamHttp('msg-order-id', [
            'from' => 'Stranger <stranger@unknown.test>',
            'subject' => 'Question about RDS15160',
            'body' => 'Is my order shipped?',
        ]);

        $result = app(IncomingEmailGmailSpamRescueService::class)->rescue(dryRun: false);

        $this->assertSame(1, $result['matched']);
        $this->assertSame(1, $result['rescued']);
        $this->assertSame('order_id', $result['matches'][0]['match_reason']);
        $this->assertSame(1, IncomingEmailMessage::query()->count());
    }

    public function test_rescues_order_id_in_body_aw_format(): void
    {
        $this->fakeSpamHttp('msg-aw', [
            'from' => 'Stranger <other@unknown.test>',
            'subject' => 'Follow up',
            'body' => 'Payment for AW-20-01-27-01 received.',
        ]);

        $result = app(IncomingEmailGmailSpamRescueService::class)->rescue(dryRun: false);

        $this->assertSame(1, $result['rescued']);
        $this->assertSame('order_id', $result['matches'][0]['match_reason']);
    }

    public function test_skips_non_matching_promotional_spam(): void
    {
        $this->fakeSpamHttp('msg-junk', [
            'from' => 'Promo <promo@deals.test>',
            'subject' => '50% off everything today',
            'body' => 'Click here to claim your prize.',
        ]);

        $result = app(IncomingEmailGmailSpamRescueService::class)->rescue(dryRun: false);

        $this->assertSame(0, $result['matched']);
        $this->assertSame(0, $result['rescued']);
        $this->assertSame(1, $result['skipped_non_matching']);
        $this->assertSame(0, IncomingEmailMessage::query()->count());
    }

    public function test_skips_already_ingested_gmail_message_id(): void
    {
        IncomingEmailMessage::query()->create([
            'mailbox' => self::MAILBOX,
            'channel' => 'support',
            'provider' => 'gmail',
            'provider_message_id' => 'msg-dup',
            'from_email' => 'dup@example.com',
            'to_emails' => [self::MAILBOX],
            'subject' => 'Already here',
            'preview' => 'dup',
            'received_at' => now(),
            'status' => \App\Enums\IncomingEmailMessageStatus::Received,
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request): \GuzzleHttp\Promise\PromiseInterface {
            if (str_contains($request->url(), '/gmail/v1/users/me/messages') && ! preg_match('#/messages/[^/?]+#', $request->url())) {
                return Http::response([
                    'messages' => [['id' => 'msg-dup', 'threadId' => 'thr-dup']],
                ], 200);
            }

            return Http::response([], 500);
        });

        $result = app(IncomingEmailGmailSpamRescueService::class)->rescue(dryRun: false);

        $this->assertSame(1, $result['already_ingested']);
        $this->assertSame(0, $result['matched']);
        $this->assertSame(1, IncomingEmailMessage::query()->count());
    }

    public function test_dry_run_reports_matches_without_ingesting(): void
    {
        $this->seedOrderWithCustomerEmail('dry.run@example.com');

        $ingestSpy = $this->spy(IncomingEmailIngestService::class);

        $this->fakeSpamHttp('msg-dry', [
            'from' => 'Dry <dry.run@example.com>',
            'subject' => '(no subject)',
            'body' => 'Testing dry run.',
        ]);

        $result = app(IncomingEmailGmailSpamRescueService::class)->rescue(dryRun: true);

        $this->assertTrue($result['dry_run']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame(0, $result['rescued']);
        $this->assertCount(1, $result['matches']);
        $this->assertSame(0, IncomingEmailMessage::query()->count());
        $ingestSpy->shouldNotHaveReceived('ingest');
    }

    /**
     * @param  array{from: string, subject: string, body: string}  $options
     */
    private function fakeSpamHttp(string $messageId, array $options): void
    {
        $encodedBody = rtrim(strtr(base64_encode($options['body']), '+/', '-_'), '=');

        $messagePayload = [
            'id' => $messageId,
            'threadId' => 'thr-'.$messageId,
            'labelIds' => ['SPAM'],
            'snippet' => mb_substr($options['body'], 0, 80),
            'internalDate' => (string) now()->getTimestampMs(),
            'payload' => [
                'mimeType' => 'text/plain',
                'headers' => [
                    ['name' => 'From', 'value' => $options['from']],
                    ['name' => 'To', 'value' => self::MAILBOX],
                    ['name' => 'Subject', 'value' => $options['subject']],
                    ['name' => 'Message-ID', 'value' => '<'.$messageId.'@spam.test>'],
                ],
                'body' => [
                    'data' => $encodedBody,
                    'size' => strlen($options['body']),
                ],
            ],
        ];

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($messageId, $messagePayload): \GuzzleHttp\Promise\PromiseInterface {
            $url = $request->url();

            if (str_contains($url, '/messages/'.$messageId)) {
                return Http::response($messagePayload, 200);
            }

            if (str_contains($url, '/gmail/v1/users/me/messages') && ! preg_match('#/messages/[^/?]+#', $url)) {
                return Http::response([
                    'messages' => [['id' => $messageId, 'threadId' => 'thr-'.$messageId]],
                    'resultSizeEstimate' => 1,
                ], 200);
            }

            return Http::response([], 404);
        });
    }

    private function seedOrderWithCustomerEmail(string $email): void
    {
        $creator = User::factory()->create();
        $creator->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Order::query()->create([
            'order_id' => 'RD-SPAM-'.uniqid(),
            'serial_number' => 'SN-SPAM-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Spam Rescue Customer',
            'customer_phone' => '9876501234',
            'customer_email' => $email,
            'status' => 'active',
            'created_by' => $creator->id,
        ]);
    }
}