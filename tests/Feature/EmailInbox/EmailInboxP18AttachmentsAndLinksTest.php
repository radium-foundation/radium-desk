<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use App\Enums\OutgoingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmailInboxP18AttachmentsAndLinksTest extends TestCase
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
            'inbound_email.inbox.signature_enabled' => true,
            'inbound_email.inbox.max_attachments' => 3,
            'inbound_email.inbox.max_attachment_mb' => 10,
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_reply_sends_one_legacy_attachment_field_and_up_to_three_files(): void
    {
        $captured = [];
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => function ($request) use (&$captured) {
                $captured[] = $request->data()['raw'] ?? null;

                return Http::response([
                    'id' => 'out-'.count($captured),
                    'threadId' => 'thr-p18-files',
                ], 200);
            },
        ]);

        $agent = $this->supportAgent();
        $message = $this->createIncoming([
            'thread_id' => 'thr-p18-files',
            'from_email' => 'client@example.com',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-p18-files',
            'rfc_message_id' => '<p18-files@example.test>',
            'received_at' => '2026-12-11 12:00:00',
        ]);

        $this->actingAs($agent)->post(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: One file',
            'body_html' => '<p>One file</p>',
            'attachment' => UploadedFile::fake()->create('legacy.txt', 12, 'text/plain'),
        ], ['Accept' => 'application/json'])->assertOk();

        $single = $this->decodeMime((string) $captured[0]);
        $this->assertStringContainsString('filename="legacy.txt"', $single);
        $this->assertSame(1, OutgoingEmailMessage::query()->count());
        $this->assertSame('legacy.txt', OutgoingEmailMessage::query()->first()->attachments[0]['filename'] ?? null);

        $this->actingAs($agent)->post(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Three files',
            'body_html' => '<p>Three files</p>',
            'attachments' => [
                UploadedFile::fake()->create('one.txt', 20, 'text/plain'),
                UploadedFile::fake()->create('two.pdf', 30, 'application/pdf'),
                UploadedFile::fake()->create('three.csv', 15, 'text/csv'),
            ],
        ], ['Accept' => 'application/json'])->assertOk();

        $many = $this->decodeMime((string) $captured[1]);
        $this->assertStringContainsString('filename="one.txt"', $many);
        $this->assertStringContainsString('filename="two.pdf"', $many);
        $this->assertStringContainsString('filename="three.csv"', $many);
        $stored = OutgoingEmailMessage::query()->orderByDesc('id')->first();
        $this->assertCount(3, $stored->attachments ?? []);
    }

    public function test_reply_rejects_a_fourth_attachment_and_combined_size_over_ten_megabytes(): void
    {
        Http::fake();
        $agent = $this->supportAgent();
        $message = $this->createIncoming([
            'thread_id' => 'thr-p18-limit',
            'from_email' => 'client@example.com',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-p18-limit',
            'rfc_message_id' => '<p18-limit@example.test>',
            'received_at' => '2026-12-11 12:00:00',
        ]);

        $tooMany = $this->actingAs($agent)->post(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Too many',
            'body_html' => '<p>Too many</p>',
            'attachments' => [
                UploadedFile::fake()->create('a.txt', 4, 'text/plain'),
                UploadedFile::fake()->create('b.txt', 4, 'text/plain'),
                UploadedFile::fake()->create('c.txt', 4, 'text/plain'),
                UploadedFile::fake()->create('d.txt', 4, 'text/plain'),
            ],
        ], ['Accept' => 'application/json']);

        $tooMany->assertStatus(422);
        $tooMany->assertJsonPath('errors.attachments.0', 'You can attach at most 3 files.');

        $tooLarge = $this->actingAs($agent)->post(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Too large',
            'body_html' => '<p>Too large</p>',
            'attachments' => [
                UploadedFile::fake()->create('big-a.txt', 6144, 'text/plain'),
                UploadedFile::fake()->create('big-b.txt', 6144, 'text/plain'),
            ],
        ], ['Accept' => 'application/json']);

        $tooLarge->assertStatus(422);
        $tooLarge->assertJsonPath('errors.attachments.0', 'Attachments must be 10 MB or less combined.');
        Http::assertNothingSent();
        $this->assertSame(0, OutgoingEmailMessage::query()->count());
    }

    public function test_inbox_message_bodies_linkify_urls_without_rendering_markup(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-p18-links';

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'client@example.com',
            'subject' => 'Drive video',
            'received_at' => '2026-12-11 12:30:00',
            'raw_payload' => [
                'body_text' => "Please watch <https://drive.google.com/file/d/abc123>\n<script>alert(1)</script>",
                'body_html' => '<p>Watch <a href="https://drive.google.com/file/d/abc123" target="_self">video</a></p><script>alert(1)</script>',
            ],
        ]);

        OutgoingEmailMessage::query()->create([
            'thread_id' => $threadId,
            'mailbox' => 'support@radiumbox.com',
            'to_email' => 'client@example.com',
            'subject' => 'Re: Drive video',
            'body_text' => 'Here is http://example.com/photo.jpg',
            'body_html' => '<p>Here is http://example.com/photo.jpg</p>',
            'status' => OutgoingEmailMessageStatus::Sent,
            'sent_at' => '2026-12-11 12:40:00',
            'sent_by_user_id' => $agent->id,
        ]);

        $html = (string) $this->actingAs($agent)->get(route('email-inbox.index', [
            'thread_id' => $threadId,
            'needs_reply' => 0,
        ]))->assertOk()->getContent();

        $this->assertStringContainsString(
            'href="https://drive.google.com/file/d/abc123" target="_blank" rel="noopener noreferrer"',
            $html,
        );
        $this->assertStringNotContainsString('&lt;https://drive.google.com/file/d/abc123&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString(
            'href="http://example.com/photo.jpg" target="_blank" rel="noopener noreferrer"',
            $html,
        );

        $message = IncomingEmailMessage::query()->where('thread_id', $threadId)->firstOrFail();
        $fragment = (string) $this->actingAs($agent)
            ->getJson(route('email-inbox.messages.html', ['incomingEmailMessage' => $message->id]))
            ->assertOk()
            ->json('html');

        $this->assertStringContainsString(
            '<a href="https://drive.google.com/file/d/abc123" target="_blank" rel="noopener noreferrer">video</a>',
            $fragment,
        );
        $this->assertStringNotContainsString('<script>', $fragment);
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
            'received_at' => now(),
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ], $overrides));
    }

    private function decodeMime(string $rawBase64Url): string
    {
        $decoded = base64_decode(strtr($rawBase64Url, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : '';
    }
}
