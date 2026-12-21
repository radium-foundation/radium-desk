<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IncomingEmailClassification;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use App\Enums\NotificationType;
use App\Models\EmailInboxNote;
use App\Models\EmailInboxSenderRule;
use App\Models\EmailInboxThreadState;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Services\IncomingEmail\EmailInboxMessageHtmlService;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use App\Services\IncomingEmail\IncomingEmailIntakeCounterService;
use App\Services\OutgoingEmail\OutgoingEmailMimeBuilder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmailInboxTest extends TestCase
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
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        Cache::flush();

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_tabs_classify_customers_others_auto_and_spam(): void
    {
        $this->createIncoming([
            'thread_id' => 'thr-customer',
            'from_email' => 'buyer@example.com',
            'order_id' => $this->seedOrder('buyer@example.com')->id,
            'received_at' => '2026-12-11 10:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-other',
            'from_email' => 'human@unknown.example',
            'received_at' => '2026-12-11 10:05:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-auto',
            'from_email' => 'notify@amazon.com',
            'received_at' => '2026-12-11 10:10:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-spam',
            'from_email' => 'scam@marketing.example',
            'labels' => ['SPAM'],
            'received_at' => '2026-12-11 10:15:00',
        ]);

        $buckets = $this->allThreadBuckets();

        $this->assertSame('customers', $buckets['thr-customer']);
        $this->assertSame('others', $buckets['thr-other']);
        $this->assertSame('auto', $buckets['thr-auto']);
        $this->assertSame('spam', $buckets['thr-spam']);
        $counts = app(EmailInboxService::class)->threads(needsReplyOnly: false)['tab_counts'];
        $this->assertSame(1, $counts['customers']);
        $this->assertSame(1, $counts['others']);
    }

    public function test_sender_rules_and_default_auto_domains(): void
    {
        EmailInboxSenderRule::query()->create([
            'match_type' => 'email',
            'match_value' => 'blocked@noise.test',
            'target_bucket' => 'spam',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-rule',
            'from_email' => 'blocked@noise.test',
            'received_at' => '2026-12-11 11:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-domain-auto',
            'from_email' => 'alerts@jio.com',
            'received_at' => '2026-12-11 11:05:00',
        ]);

        $buckets = $this->allThreadBuckets();

        $this->assertSame('spam', $buckets['thr-rule']);
        $this->assertSame('auto', $buckets['thr-domain-auto']);
    }

    public function test_not_before_filters_inbox_tab_counts_sidebar_and_dashboard_widget(): void
    {
        $agent = $this->supportAgent();

        $this->createIncoming([
            'thread_id' => 'thr-old',
            'from_email' => 'old@example.com',
            'received_at' => '2026-12-10 12:00:00',
        ]);
        $this->createIncoming([
            'thread_id' => 'thr-new',
            'from_email' => 'new@human.example',
            'received_at' => '2026-12-11 12:00:00',
        ]);

        $service = app(EmailInboxService::class);
        $counts = $service->threads(needsReplyOnly: false)['tab_counts'];
        $this->assertSame(1, $counts['others']);

        $this->assertTrue($service->sidebarShowsNeedsReplyDot());

        $widget = app(IncomingEmailIntakeCounterService::class)->dashboardWidget($agent);
        $this->assertNotNull($widget);
        $this->assertStringContainsString('/email-inbox', (string) $widget['url']);
        $this->assertSame(1, (int) $widget['needs_attention']);

        $response = $this->actingAs($agent)->get(route('email-inbox.index'));
        $response->assertOk();
        $response->assertSee('Email Inbox', false);
        $response->assertDontSee('thr-old', false);
    }

    public function test_needs_reply_default_filter_and_owner_auto_assign_on_reply(): void
    {
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response([
                'id' => 'out-1',
                'threadId' => 'thr-needs',
            ], 200),
        ]);

        $agent = $this->supportAgent();
        $message = $this->createIncoming([
            'thread_id' => 'thr-needs',
            'from_email' => 'needs@human.example',
            'received_at' => '2026-12-11 09:00:00',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-needs-1',
            'rfc_message_id' => '<needs@example.test>',
        ]);

        $indexDefault = $this->actingAs($agent)->get(route('email-inbox.index'));
        $indexDefault->assertOk();
        $indexDefault->assertSee('Needs Reply', false);

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Hello',
            'body_html' => '<p>On it</p>',
            'template_key' => 'blank',
        ])->assertOk();

        $state = EmailInboxThreadState::query()->where('thread_id', 'thr-needs')->first();
        $this->assertSame($agent->id, (int) $state?->assigned_to_user_id);
    }

    public function test_support_agent_can_reply_to_unlinked_needs_review_thread(): void
    {
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response([
                'id' => 'out-2',
                'threadId' => 'thr-review',
            ], 200),
        ]);

        $agent = $this->supportAgent();
        $message = $this->createIncoming([
            'thread_id' => 'thr-review',
            'from_email' => 'stranger@example.com',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'received_at' => '2026-12-11 08:00:00',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-review',
            'rfc_message_id' => '<review@example.test>',
        ]);

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Help',
            'body_html' => '<p>Sure</p>',
        ])->assertOk();
    }

    public function test_internal_note_does_not_send_email(): void
    {
        Http::fake();

        $agent = $this->supportAgent();
        $this->createIncoming([
            'thread_id' => 'thr-note',
            'from_email' => 'note@human.example',
            'received_at' => '2026-12-11 07:00:00',
        ]);

        $this->actingAs($agent)->postJson(route('email-inbox.threads.notes', ['threadId' => 'thr-note']), [
            'body' => 'Escalate to lead',
        ])->assertOk();

        Http::assertSentCount(0);
        $this->assertSame(1, EmailInboxNote::query()->count());
    }

    public function test_inbox_reply_mime_includes_branded_signature_in_plain_and_html(): void
    {
        $capturedRaw = null;
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => function ($request) use (&$capturedRaw) {
                $capturedRaw = $request->data()['raw'] ?? null;

                return Http::response([
                    'id' => 'out-signature',
                    'threadId' => 'thr-signature',
                ], 200);
            },
        ]);

        $agent = $this->supportAgent();
        $agent->update(['name' => 'Asha Patel']);

        $message = $this->createIncoming([
            'thread_id' => 'thr-signature',
            'from_email' => 'client@example.com',
            'received_at' => '2026-12-11 12:00:00',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-signature',
            'rfc_message_id' => '<signature@example.test>',
        ]);

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Help',
            'body_html' => '<p>We will assist you shortly.</p>',
        ])->assertOk();

        $this->assertIsString($capturedRaw);
        $decoded = $this->decodeMime($capturedRaw);
        $this->assertStringContainsString('text/plain', $decoded);
        $this->assertStringContainsString('text/html', $decoded);
        $this->assertStringContainsString('Asha Patel', $decoded);
        $this->assertStringContainsString('Customer Service', $decoded);
        $this->assertStringContainsString('Radium Company', $decoded);
        $this->assertStringContainsString('84343 84343', $decoded);
        $this->assertStringContainsString('tel:+918434384343', $decoded);
        $this->assertStringContainsString('#e5e7eb', $decoded);
        $this->assertStringContainsString('#1e293b', $decoded);
        $this->assertStringContainsString('#64748b', $decoded);
        $this->assertStringContainsString('radiumbox.com', $decoded);
        $this->assertStringContainsString('mail@radiumbox.com', $decoded);
        $this->assertStringContainsString('Harmony Mall', $decoded);
        $this->assertStringContainsString('40G, Harmony Mall', $decoded);
        $this->assertStringContainsString('--', $decoded);
        $this->assertStringNotContainsString('/brand/logo.png', $decoded);
        $this->assertStringNotContainsString('#e11d48', $decoded);
        $this->assertStringNotContainsString('48435 03425', $decoded);
        $this->assertStringNotContainsString('Phil Technologies (P) Limited', $decoded);
        $this->assertStringNotContainsString('Radium Box, Team', $decoded);
        $this->assertStringNotContainsString('data:image', $decoded);
        $this->assertStringNotContainsString('cid:', $decoded);
        $this->assertStringNotContainsString('shortly.Asha', $decoded);

        $outgoing = OutgoingEmailMessage::query()->latest('id')->first();
        $this->assertNotNull($outgoing);
        $this->assertStringContainsString("We will assist you shortly.\n\n--\n", (string) $outgoing->body_text);
        $this->assertStringNotContainsString('shortly.Asha', (string) $outgoing->body_text);

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', [
                'tab' => 'others',
                'needs_reply' => 0,
                'thread_id' => 'thr-signature',
            ]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('email-inbox-outbound-signature', $html);
        $this->assertStringContainsString('We will assist you shortly.', $html);
        $this->assertStringContainsString('Asha Patel', $html);
    }

    public function test_inbox_reply_skips_duplicate_signature_when_body_already_branded(): void
    {
        $capturedRaw = null;
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => function ($request) use (&$capturedRaw) {
                $capturedRaw = $request->data()['raw'] ?? null;

                return Http::response([
                    'id' => 'out-dedupe',
                    'threadId' => 'thr-dedupe',
                ], 200);
            },
        ]);

        $agent = $this->supportAgent();
        $message = $this->createIncoming([
            'thread_id' => 'thr-dedupe',
            'from_email' => 'client2@example.com',
            'received_at' => '2026-12-11 12:05:00',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-dedupe',
            'rfc_message_id' => '<dedupe@example.test>',
        ]);

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Thanks',
            'body_html' => '<p>Cheers</p><div>Phil Technologies (P) Limited</div>',
        ])->assertOk();

        $decoded = $this->decodeMime((string) $capturedRaw);
        $this->assertStringNotContainsString('84343 84343', $decoded);
        $this->assertStringNotContainsString('Radium Company', $decoded);
        $this->assertStringNotContainsString('#e5e7eb', $decoded);
        $this->assertStringNotContainsString('/brand/logo.png', $decoded);
    }

    public function test_inbox_reply_omits_auto_signature_when_config_disabled(): void
    {
        config(['inbound_email.inbox.signature_enabled' => false]);

        $capturedRaw = null;
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => function ($request) use (&$capturedRaw) {
                $capturedRaw = $request->data()['raw'] ?? null;

                return Http::response([
                    'id' => 'out-no-sig',
                    'threadId' => 'thr-no-sig',
                ], 200);
            },
        ]);

        $agent = $this->supportAgent();
        $agent->update(['name' => 'No Sig Agent']);

        $message = $this->createIncoming([
            'thread_id' => 'thr-no-sig',
            'from_email' => 'client3@example.com',
            'received_at' => '2026-12-11 12:10:00',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-no-sig',
            'rfc_message_id' => '<nosig@example.test>',
        ]);

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Plain',
            'body_html' => '<p>Plain body only</p>',
        ])->assertOk();

        $decoded = $this->decodeMime((string) $capturedRaw);
        $this->assertStringNotContainsString('Radium Company', $decoded);
        $this->assertStringNotContainsString('84343 84343', $decoded);
        $this->assertStringNotContainsString('/brand/logo.png', $decoded);
    }

    public function test_unlinked_thread_can_preview_canned_templates_via_inbox_reply_preview_route(): void
    {
        $agent = $this->supportAgent();
        $message = $this->createIncoming([
            'thread_id' => 'thr-unlinked-template',
            'from_email' => 'stranger@example.com',
            'from_name' => 'Priya Nair',
            'subject' => 'Need help with install',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'received_at' => '2026-12-11 13:00:00',
        ]);

        $this->actingAs($agent)->postJson(
            route('email-inbox.messages.reply-preview', $message),
            ['template_key' => 'blank'],
        )->assertOk()->assertJsonPath('template_key', 'blank');

        $canned = $this->actingAs($agent)->postJson(
            route('email-inbox.messages.reply-preview', $message),
            ['template_key' => NotificationType::CallbackSchedule->value],
        );
        $canned->assertOk();
        $canned->assertJsonPath('template_key', NotificationType::CallbackSchedule->value);
        $bodyHtml = (string) $canned->json('body_html');
        $this->assertStringContainsString('Priya Nair', $bodyHtml);
        $this->assertStringContainsString('Need help with install', $bodyHtml);
        $this->assertStringContainsString('Schedule Callback', $bodyHtml);
    }

    public function test_mime_builder_with_and_without_attachments(): void
    {
        $builder = app(OutgoingEmailMimeBuilder::class);

        $plain = $builder->buildRawBase64Url(
            'support@radiumbox.com',
            'a@example.com',
            'Hi',
            '<p>Hi</p>',
        );
        $this->assertStringNotContainsString('multipart/mixed', $this->decodeMime($plain));

        $withAttachment = $builder->buildRawBase64Url(
            'support@radiumbox.com',
            'a@example.com',
            'Hi',
            '<p>Hi</p>',
            attachments: [[
                'filename' => 'test.txt',
                'mime_type' => 'text/plain',
                'content' => 'hello',
            ]],
        );
        $decoded = $this->decodeMime($withAttachment);
        $this->assertStringContainsString('multipart/mixed', $decoded);
        $this->assertStringContainsString('Content-Disposition: attachment', $decoded);
    }

    public function test_mime_builder_formats_from_display_name_for_bare_mailbox(): void
    {
        config(['inbound_email.reply.from_name' => 'Radium Box']);

        $builder = app(OutgoingEmailMimeBuilder::class);
        $raw = $builder->buildRawBase64Url(
            'mail@radiumbox.com',
            'a@example.com',
            'Hi',
            '<p>Hi</p>',
        );

        $decoded = $this->decodeMime($raw);
        $this->assertStringContainsString('From: "Radium Box" <mail@radiumbox.com>', $decoded);
    }

    public function test_email_inbox_inline_attachment_returns_image_disposition_inline(): void
    {
        $agent = $this->supportAgent();
        $order = $this->seedOrder('attach@example.com');
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC-ATT',
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'Attach case',
            'description' => 'Attach.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $message = $this->createIncoming([
            'provider' => 'gmail',
            'provider_message_id' => 'msg-inline-img',
            'thread_id' => 'thr-inline-att',
            'from_email' => 'attach@example.com',
            'order_id' => $order->id,
            'incident_id' => $incident->id,
            'status' => IncomingEmailMessageStatus::Linked,
            'received_at' => '2026-12-11 08:00:00',
            'attachment_count' => 1,
            'raw_payload' => [
                'attachments' => [[
                    'attachment_id' => 'att-img',
                    'filename' => 'IMG_8385.jpg',
                    'mime_type' => 'image/jpeg',
                    'size' => 12,
                ]],
            ],
        ]);

        $binary = "\xFF\xD8\xFF\xE0";
        $encoded = rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/msg-inline-img/attachments/att-img*' => Http::response([
                'data' => $encoded,
            ], 200),
        ]);

        $response = $this->actingAs($agent)->get(
            route('email-inbox.messages.attachments.download', [
                'incomingEmailMessage' => $message,
                'attachment' => 'att-img',
                'inline' => 1,
            ]),
        );

        $response->assertOk();
        $this->assertStringContainsString('image/jpeg', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', (string) $response->headers->get('Cache-Control'));
    }

    public function test_desk_context_prefers_latest_order_for_customer_email(): void
    {
        $email = 'multi-order@example.com';

        $older = $this->seedOrder($email);
        $older->update(['order_id' => 'RD-OLD', 'created_at' => now()->subDays(10)]);

        $newer = Order::query()->create([
            'order_id' => 'RD-NEW',
            'serial_number' => 'SN-NEW',
            'customer_name' => 'Buyer',
            'customer_email' => $email,
            'customer_phone' => '9876500000',
            'created_at' => now(),
            'status' => 'active',
            'created_by' => $older->created_by,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $newer->id,
            'reference_no' => 'SC-NEW',
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'Newest',
            'description' => 'Newest.',
            'status' => IncidentStatus::Open,
            'created_by' => $older->created_by,
            'updated_by' => $older->created_by,
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-multi-order',
            'from_email' => $email,
            'order_id' => $older->id,
            'received_at' => '2026-12-11 09:00:00',
        ]);

        $thread = app(EmailInboxService::class)->threadDetail('thr-multi-order');
        $this->assertSame($newer->id, $thread['desk']['order_pk']);
        $this->assertSame($incident->id, $thread['desk']['incident_id']);
        $this->assertSame('RD-NEW', $thread['desk']['order_id']);
    }

    public function test_assignable_owners_exclude_admins(): void
    {
        $agent = $this->supportAgent();
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $admin->givePermissionTo(RolePermissionSeeder::PERMISSION_EMAIL_REPLY);

        $owners = collect(app(EmailInboxService::class)->assignableInboxOwners())->pluck('id');
        $this->assertTrue($owners->contains($agent->id));
        $this->assertFalse($owners->contains($admin->id));
    }

    public function test_auto_tab_returns_threads_when_needs_reply_filter_is_on(): void
    {
        $this->createIncoming([
            'thread_id' => 'thr-auto-needs-reply-param',
            'from_email' => 'notify@amazon.com',
            'received_at' => '2026-12-11 10:20:00',
        ]);

        $service = app(EmailInboxService::class);
        $threads = $service->threads(tab: 'auto', needsReplyOnly: true)['threads'];

        $this->assertNotEmpty($threads);
        $this->assertSame('thr-auto-needs-reply-param', $threads[0]['thread_id']);
    }

    public function test_support_agent_without_email_reply_permission_can_access_inbox_sidebar_and_reply(): void
    {
        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response([
                'id' => 'out-agent',
                'threadId' => 'thr-agent-access',
            ], 200),
        ]);

        $agent = $this->supportAgentWithoutEmailReply();

        $this->assertFalse($agent->can(RolePermissionSeeder::PERMISSION_EMAIL_REPLY));

        $message = $this->createIncoming([
            'thread_id' => 'thr-agent-access',
            'from_email' => 'stranger@example.com',
            'received_at' => '2026-12-11 08:30:00',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-agent-access',
            'rfc_message_id' => '<agent-access@example.test>',
        ]);

        $index = $this->actingAs($agent)->get(route('email-inbox.index', ['needs_reply' => 1]));
        $index->assertOk();
        $index->assertSee('Email Inbox', false);
        $index->assertSee('data-nav-key="email_inbox"', false);

        $this->actingAs($agent)->postJson(route('email-inbox.messages.reply', $message), [
            'subject' => 'Re: Help',
            'body_html' => '<p>Happy to help</p>',
        ])->assertOk();
    }

    public function test_customer_thread_stays_under_customer_after_radiumbox_reply_echo(): void
    {
        $order = $this->seedOrder('manusuya2018@gmail.com');
        $order->update(['customer_name' => 'anusuya m']);

        $this->createIncoming([
            'thread_id' => 'thr-anusuya',
            'from_email' => 'manusuya2018@gmail.com',
            'from_name' => 'anusuya m',
            'order_id' => $order->id,
            'received_at' => '2026-12-11 09:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-anusuya',
            'from_email' => 'mail@radiumbox.com',
            'from_name' => 'Radium Box',
            'classification' => IncomingEmailClassification::OwnOutbound,
            'received_at' => '2026-12-11 09:15:00',
        ]);

        OutgoingEmailMessage::query()->create([
            'mailbox' => 'mail@radiumbox.com',
            'thread_id' => 'thr-anusuya',
            'to_email' => 'manusuya2018@gmail.com',
            'subject' => 'Re: Your request',
            'body_html' => '<p>Thanks for writing in.</p>',
            'sent_at' => '2026-12-11 09:15:00',
            'incoming_email_message_id' => null,
            'sent_by_user_id' => User::factory()->create()->id,
        ]);

        $threads = app(EmailInboxService::class)->threads(tab: 'customers', needsReplyOnly: false)['threads'];
        $thread = collect($threads)->firstWhere('thread_id', 'thr-anusuya');

        $this->assertNotNull($thread);
        $this->assertSame('customers', $thread['bucket']);
        $this->assertSame('anusuya m', $thread['display_title']);
        $this->assertFalse($thread['needs_reply']);
        $this->assertStringContainsString('manusuya2018@gmail.com', (string) $thread['from_email']);

        $customersOnly = app(EmailInboxService::class)->threads(tab: 'customers', needsReplyOnly: false)['threads'];
        $this->assertNotNull(collect($customersOnly)->firstWhere('thread_id', 'thr-anusuya'));

        $auto = app(EmailInboxService::class)->threads(tab: 'auto', needsReplyOnly: false)['threads'];
        $this->assertNull(collect($auto)->firstWhere('thread_id', 'thr-anusuya'));
    }

    public function test_own_outbound_then_customer_reply_is_customers_with_needs_reply_not_auto(): void
    {
        $order = $this->seedOrder('sonu@example.com');
        $threadId = 'thr-sonu-own-outbound';

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'mail@radiumbox.com',
            'from_name' => 'Radium Box',
            'classification' => IncomingEmailClassification::OwnOutbound,
            'status' => IncomingEmailMessageStatus::Ignored,
            'ignore_reason' => 'own_outbound',
            'received_at' => '2026-12-11 09:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'sonu@example.com',
            'order_id' => $order->id,
            'received_at' => '2026-12-11 09:30:00',
        ]);

        $bucket = $this->allThreadBuckets()['thr-sonu-own-outbound'] ?? null;
        $this->assertSame('customers', $bucket);

        $thread = collect(app(EmailInboxService::class)->threads(tab: 'customers', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', $threadId);
        $this->assertNotNull($thread);
        $this->assertTrue($thread['needs_reply']);
        $this->assertNull(collect(app(EmailInboxService::class)->threads(tab: 'auto', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', $threadId));
    }

    public function test_customer_reply_after_order_confirmation_is_customers_with_needs_reply(): void
    {
        $order = $this->seedOrder('buyer@example.com');
        $threadId = 'thr-order-confirm-reply';

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'admin@rdserviceonline.com',
            'subject' => 'Order #3439407 confirmed',
            'status' => IncomingEmailMessageStatus::Ignored,
            'ignore_reason' => 'known_system_email',
            'received_at' => '2026-12-11 08:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'buyer@example.com',
            'order_id' => $order->id,
            'subject' => 'Re: Order #3439407 confirmed',
            'received_at' => '2026-12-11 08:45:00',
        ]);

        $bucket = $this->allThreadBuckets()['thr-order-confirm-reply'] ?? null;
        $this->assertSame('customers', $bucket);

        $thread = collect(app(EmailInboxService::class)->threads(tab: 'customers', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', $threadId);
        $this->assertNotNull($thread);
        $this->assertTrue($thread['needs_reply']);
    }

    public function test_pure_automated_threads_still_classify_as_auto(): void
    {
        $this->createIncoming([
            'thread_id' => 'thr-amazon-only',
            'from_email' => 'donotreply@amazon.com',
            'received_at' => '2026-12-11 10:10:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-rdservice-only',
            'from_email' => 'admin@rdserviceonline.com',
            'subject' => 'Order #3439407 confirmed',
            'received_at' => '2026-12-11 10:12:00',
        ]);

        $buckets = $this->allThreadBuckets();
        $this->assertSame('auto', $buckets['thr-amazon-only'] ?? null);
        $this->assertSame('auto', $buckets['thr-rdservice-only'] ?? null);
    }

    public function test_thread_detail_deduplicates_gmail_own_outbound_echo_when_outgoing_row_exists(): void
    {
        $agent = User::factory()->create(['name' => 'Shubhanshi Rathore']);
        $threadId = 'thr-dedupe-outbound';
        $providerId = 'gmail-out-dedupe-1';
        $sentAt = '2026-12-11 11:00:00';

        OutgoingEmailMessage::query()->create([
            'mailbox' => 'mail@radiumbox.com',
            'thread_id' => $threadId,
            'to_email' => 'buyer@example.com',
            'subject' => 'Re: Help request',
            'body_html' => '<p>Thanks for writing in.</p>',
            'sent_at' => $sentAt,
            'provider_message_id' => $providerId,
            'sent_by_user_id' => $agent->id,
        ]);

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'mail@radiumbox.com',
            'classification' => IncomingEmailClassification::OwnOutbound,
            'status' => IncomingEmailMessageStatus::Ignored,
            'ignore_reason' => 'own_outbound',
            'provider_message_id' => $providerId,
            'received_at' => $sentAt,
            'raw_payload' => ['body_text' => 'Thanks for writing in.'],
        ]);

        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'buyer@example.com',
            'received_at' => '2026-12-11 11:05:00',
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $outbound = collect($detail['messages'])->where('direction', 'outbound')->values();

        $this->assertCount(1, $outbound);
        $this->assertSame('Shubhanshi Rathore', $outbound->first()['agent_name'] ?? null);
    }

    public function test_outbound_signature_html_preserves_line_breaks_in_plain_text(): void
    {
        $service = app(EmailInboxMessageHtmlService::class);
        $html = <<<'HTML'
<p>Hello customer,</p>
<div style="color: #111827; font-weight: 600;">Shubhanshi Rathore</div>
<div style="color: #6b7280;">(Customer Service)</div>
<div style="color: #111827; font-weight: 600;">Phil Technologies (P) Limited</div>
<div><span style="color: #e11d48;">m:</span> <span>+91 970 200 4343</span></div>
<div><span style="color: #e11d48;">w:</span> <a href="https://www.radiumbox.com">www.radiumbox.com</a>&nbsp;<span style="color: #e11d48;">e:</span> <a href="mailto:mail@radiumbox.com">mail@radiumbox.com</a></div>
HTML;

        $text = $service->htmlToPlainText($html);
        $this->assertNotNull($text);
        $this->assertStringContainsString('Phil Technologies (P) Limited', $text);
        $this->assertStringContainsString('m:', $text);
        $this->assertStringNotContainsString('Limitedm:', $text);
        $this->assertStringNotContainsString('4343w:', $text);
        $this->assertStringNotContainsString('com:a:', $text);
    }

    public function test_radiumbox_and_own_outbound_messages_marked_outbound_in_stream(): void
    {
        $this->createIncoming([
            'thread_id' => 'thr-outbound-marks',
            'from_email' => 'mail@radiumbox.com',
            'from_name' => 'Radium Box',
            'classification' => IncomingEmailClassification::OwnOutbound,
            'received_at' => '2026-12-11 11:00:00',
            'raw_payload' => [
                'body_text' => "Dear Customer,\n\nWe received your note.\n",
            ],
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-outbound-marks',
            'from_email' => 'buyer@example.com',
            'received_at' => '2026-12-11 11:05:00',
            'raw_payload' => [
                'body_text' => "Need help with install.\n",
            ],
        ]);

        $messages = app(EmailInboxService::class)->threadDetail('thr-outbound-marks')['messages'];
        $directions = collect($messages)->pluck('direction', 'from_email');

        $this->assertSame('outbound', $directions['mail@radiumbox.com']);
        $this->assertSame('inbound', $directions['buyer@example.com']);
    }

    public function test_assignable_owners_expose_first_name_for_dropdowns(): void
    {
        $agent = $this->supportAgent();
        $agent->update(['name' => 'Jyotsana Sharma']);

        $owners = collect(app(EmailInboxService::class)->assignableInboxOwners());
        $match = $owners->firstWhere('id', $agent->id);

        $this->assertNotNull($match);
        $this->assertSame('Jyotsana', $match['first_name']);

        $html = (string) $this->actingAs($agent)->get(route('email-inbox.index'))->assertOk()->getContent();
        $this->assertStringContainsString('title="Jyotsana Sharma"', $html);
        $this->assertMatchesRegularExpression('/owner=1[^>]*>\s*Jyotsana\s*</', $html);
        $this->assertDoesNotMatchRegularExpression('/owner=1[^>]*>\s*Jyotsana Sharma\s*</', $html);
    }

    public function test_unified_needs_reply_lists_customers_before_others_with_combined_superscript(): void
    {
        $agent = $this->supportAgent();
        $this->seedOrder('cust@human.example');

        $this->createIncoming([
            'thread_id' => 'thr-cust-uni',
            'from_email' => 'cust@human.example',
            'received_at' => '2026-12-11 09:30:00',
        ]);
        $this->createIncoming([
            'thread_id' => 'thr-other-uni',
            'from_email' => 'other@stranger.example',
            'received_at' => '2026-12-11 10:00:00',
        ]);

        $payload = app(EmailInboxService::class)->threads(tab: 'customers', needsReplyOnly: true);
        $ids = collect($payload['threads'])->pluck('thread_id')->values()->all();
        $this->assertSame(['thr-cust-uni', 'thr-other-uni'], $ids);
        $this->assertSame(2, (int) $payload['needs_reply_total']);

        $html = (string) $this->actingAs($agent)->get(route('email-inbox.index', ['needs_reply' => 1, 'sync' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('Others · 1', $html);
        $this->assertMatchesRegularExpression('/email-inbox-needs-reply is-active[^<]*<sup[^>]*>2<\/sup>/', $html);
    }

    public function test_needs_reply_toggle_off_via_explicit_param(): void
    {
        $agent = $this->supportAgent();
        $this->createIncoming([
            'thread_id' => 'thr-toggle',
            'from_email' => 'toggle@human.example',
            'received_at' => '2026-12-11 10:10:00',
        ]);

        $off = $this->actingAs($agent)->get(route('email-inbox.index', ['needs_reply' => 0]));
        $off->assertOk();
        $off->assertDontSee('email-inbox-needs-reply is-active', false);
    }

    public function test_email_inbox_sidebar_highlights_only_email_icon_not_home(): void
    {
        $agent = $this->supportAgent();
        $html = (string) $this->actingAs($agent)->get(route('email-inbox.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-nav-key="email_inbox"[^>]*active|active[^>]*data-nav-key="email_inbox"/s', $html);
        $this->assertDoesNotMatchRegularExpression('/data-nav-key="home_desk\.destination"[^>]*active|active[^>]*data-nav-key="home_desk\.destination"/s', $html);
    }

    public function test_sla_dot_delayed_after_ten_working_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 11:20:00', config('app.timezone')));
        $this->createIncoming([
            'thread_id' => 'thr-sla',
            'from_email' => 'sla@human.example',
            'received_at' => '2026-12-11 10:55:00',
        ]);

        $thread = collect(app(EmailInboxService::class)->threads(tab: 'others', needsReplyOnly: false)['threads'])
            ->firstWhere('thread_id', 'thr-sla');

        $this->assertSame('wa-inbox-dot--delayed', $thread['sla_dot_class'] ?? null);
        Carbon::setTestNow();
    }

    /**
     * @return Collection<string, string>
     */
    private function allThreadBuckets()
    {
        $service = app(EmailInboxService::class);
        $merged = [];
        foreach (['customers', 'others', 'auto', 'sent', 'spam'] as $tab) {
            foreach ($service->threads(tab: $tab, needsReplyOnly: false)['threads'] as $thread) {
                $merged[$thread['thread_id']] = $thread['bucket'];
            }
        }

        return collect($merged);
    }

    private function supportAgent(): User
    {
        return $this->supportAgentWithoutEmailReply();
    }

    private function supportAgentWithoutEmailReply(): User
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

    private function seedOrder(string $email): Order
    {
        $creator = User::factory()->create();

        return Order::query()->create([
            'order_id' => 'RD-'.uniqid(),
            'serial_number' => 'SN-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Cust',
            'customer_email' => $email,
            'customer_phone' => '9876512345',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);
    }

    private function decodeMime(string $rawBase64Url): string
    {
        $decoded = base64_decode(strtr($rawBase64Url, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : '';
    }

    public function test_inbox_partial_request_returns_thread_pane_without_layout(): void
    {
        $agent = $this->supportAgent();
        $threadId = 'thr-partial-pane';
        $this->createIncoming([
            'thread_id' => $threadId,
            'from_email' => 'partial@example.com',
            'subject' => 'Partial pane subject',
            'preview' => 'Preview only',
            'received_at' => '2026-12-11 09:00:00',
        ]);

        $response = $this->actingAs($agent)
            ->withHeaders(['X-Inbox-Partial' => '1'])
            ->get(route('email-inbox.index', ['thread_id' => $threadId, 'needs_reply' => 0]));

        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringNotContainsString('<!DOCTYPE', $html);
        $this->assertStringContainsString('wa-inbox-chat', $html);
        $this->assertStringContainsString('Partial pane subject', $html);
    }

    public function test_thread_detail_fetches_full_gmail_body_beyond_preview(): void
    {
        $threadId = 'thr-gmail-full-body';
        $fullBody = "Dear Prakash ji,\n\nThank you for reaching out.\n\nWe will respond shortly.\n\nOn Mon, Jan 1, 2026 at 10:00 AM Writer <writer@example.com> wrote:\n> old quoted line";

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/gmail-full-body*' => Http::response(
                $this->gmailPlainMessagePayload('gmail-full-body', $threadId, $fullBody),
                200,
            ),
        ]);

        $this->createIncoming([
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-full-body',
            'thread_id' => $threadId,
            'from_email' => 'prakash@example.com',
            'preview' => 'Dear Prakash ji,',
            'received_at' => '2026-12-11 09:15:00',
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $inbound = collect($detail['messages'])->firstWhere('type', 'inbound');
        $this->assertNotNull($inbound);
        $this->assertStringContainsString('Thank you for reaching out.', (string) ($inbound['body_text'] ?? ''));
        $this->assertStringNotContainsString('old quoted line', (string) ($inbound['body_text'] ?? ''));
    }

    public function test_thread_detail_falls_back_to_preview_when_gmail_fetch_fails(): void
    {
        $threadId = 'thr-gmail-fallback';

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/gmail-fallback*' => Http::response([], 500),
        ]);

        $this->createIncoming([
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-fallback',
            'thread_id' => $threadId,
            'preview' => 'Dear Prakash ji,',
            'received_at' => '2026-12-11 09:20:00',
        ]);

        $detail = app(EmailInboxService::class)->threadDetail($threadId);
        $inbound = collect($detail['messages'])->firstWhere('type', 'inbound');
        $this->assertSame('Dear Prakash ji,', $inbound['body_text'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function gmailPlainMessagePayload(string $messageId, string $threadId, string $plainBody): array
    {
        $encoded = rtrim(strtr(base64_encode($plainBody), '+/', '-_'), '=');

        return [
            'id' => $messageId,
            'threadId' => $threadId,
            'payload' => [
                'mimeType' => 'text/plain',
                'body' => ['data' => $encoded],
                'headers' => [
                    ['name' => 'From', 'value' => 'Prakash <prakash@example.com>'],
                    ['name' => 'Subject', 'value' => 'Help'],
                ],
            ],
        ];
    }
}
