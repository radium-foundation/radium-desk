<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncidentReferenceService;
use App\Models\TeamMemberWorkSchedule;
use App\Services\Operations\BusinessHoursSlaCalculator;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppCloudInboxTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        config(['whatsapp_cloud.inbox_not_before' => null]);

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'r2.endpoint' => 'https://abc123.r2.cloudflarestorage.com',
            'r2.bucket' => 'radium-desk-private',
            'r2.access_key_id' => 'TESTACCESSKEY',
            'r2.secret_access_key' => 'TESTSECRETKEY',
            'r2.region' => 'auto',
        ]);
    }

    public function test_guest_is_redirected_and_disabled_feature_returns_404(): void
    {
        $this->get(route('whatsapp-cloud.inbox'))->assertRedirect(route('login'));

        config(['whatsapp_cloud.enabled' => false]);

        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($user)->get(route('whatsapp-cloud.inbox'))->assertNotFound();
    }

    public function test_inbox_lists_threads_search_filters_and_renders_media_thumbnail_for_document_png(): void
    {
        $user = $this->agent();

        $this->seedInbound(self::WA_ID, 'wamid.IN1', 'Hello', now()->subMinutes(5));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT1',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Ravi Test',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Reply',
            'media_status' => 'none',
            'delivery_status' => 'sent',
        ]);

        $imageDoc = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.DOCIMG',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Ravi Test',
            'direction' => 'inbound',
            'message_type' => 'document',
            'body' => null,
            'media_mime' => 'image/png',
            'media_filename' => 'scan.png',
            'media_r2_key' => 'whatsapp/2026/scan.png',
            'media_size_bytes' => 2048,
            'media_status' => 'synced',
            'delivery_status' => null,
        ]);

        $otherWa = '919111222333';
        $this->seedInbound($otherWa, 'wamid.OTHER', 'Other person', now(), 'Other Person', '9111222333');

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));

        $response->assertOk();
        $response->assertSee('Ravi Test', false);
        $response->assertSee('Hello', false);
        $response->assertSee(route('whatsapp-cloud.media', $imageDoc), false);
        $response->assertSee('data-wa-load-media', false);
        $response->assertSee('bi-arrow-clockwise', false);
        $response->assertSee('aria-label="Load Photo"', false);
        $response->assertDontSee('>Load Photo<', false);
        $response->assertDontSee('<img loading="lazy"', false);

        $searchResponse = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'unknown',
            'q' => 'Other',
        ]));
        $searchResponse->assertOk();
        $searchResponse->assertSee('Other Person', false);
        $searchResponse->assertDontSee('Ravi Test', false);
    }

    public function test_reply_succeeds_within_24h_window_and_persists_outbound(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUTBOUND2']],
            ], 200),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.FRESH', 'Need help', now()->subHour());

        $this->actingAs($user)
            ->post(route('whatsapp-cloud.threads.reply', self::WA_ID), ['body' => 'On it'])
            ->assertRedirect(route('whatsapp-cloud.inbox', [
                'wa_id' => self::WA_ID,
                'tab' => 'customers',
                'needs_reply' => 1,
            ]));

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.OUTBOUND2',
            'wa_id' => self::WA_ID,
            'direction' => 'outbound',
            'body' => 'On it',
            'sent_by_user_id' => $user->id,
            'is_auto_reply' => 0,
        ]);
    }

    public function test_reply_blocked_when_last_inbound_older_than_24_hours(): void
    {
        Http::fake();

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.OLD', 'Old msg', now()->subHours(30));

        $response = $this->actingAs($user)
            ->postJson(route('whatsapp-cloud.threads.reply', self::WA_ID), ['body' => 'Too late']);

        $response->assertUnprocessable();
        $response->assertJsonFragment(['body' => ['The 24-hour free reply window has expired for this contact. Template messages will be available in a later release.']]);

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_media_redirects_when_synced_and_404_when_not_synced(): void
    {
        $user = $this->agent();

        $synced = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.SYNC',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_mime' => 'image/jpeg',
            'media_r2_key' => 'whatsapp/2026/wamid.SYNC.jpg',
            'media_status' => 'synced',
        ]);

        $redirect = $this->actingAs($user)->get(route('whatsapp-cloud.media', $synced));
        $redirect->assertRedirect();
        $this->assertStringContainsString('wamid.SYNC.jpg', (string) $redirect->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $redirect->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $redirect->headers->get('Cache-Control'));

        $pending = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PEND',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'pending',
        ]);

        $this->actingAs($user)->get(route('whatsapp-cloud.media', $pending))->assertNotFound();

        $expired = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.EXP',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_status' => 'expired',
            'media_r2_key' => 'whatsapp/expired.jpg',
        ]);

        $this->actingAs($user)->get(route('whatsapp-cloud.media', $expired))->assertNotFound();
    }

    public function test_synced_media_in_inbox_uses_click_to_load_not_auto_embeds(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.CTL', 'Media thread', now()->subMinute());

        $image = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IMGCTL',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_mime' => 'image/jpeg',
            'media_r2_key' => 'whatsapp/2026/img.jpg',
            'media_status' => 'synced',
        ]);

        $video = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.VIDCTL',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'video',
            'media_mime' => 'video/mp4',
            'media_r2_key' => 'whatsapp/2026/vid.mp4',
            'media_status' => 'synced',
        ]);

        $audio = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUDCTL',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'audio',
            'media_mime' => 'audio/ogg',
            'media_r2_key' => 'whatsapp/2026/aud.ogg',
            'media_status' => 'synced',
        ]);

        $pdf = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PDFCTL',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'document',
            'media_mime' => 'application/pdf',
            'media_filename' => 'invoice.pdf',
            'media_size_bytes' => 1500000,
            'media_r2_key' => 'whatsapp/2026/invoice.pdf',
            'media_status' => 'synced',
        ]);

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));

        $response->assertOk();
        $response->assertDontSee('<img loading="lazy"', false);
        $response->assertDontSee('<video controls preload="none"', false);
        $response->assertDontSee('<audio controls preload="none"', false);
        $response->assertSee('data-wa-load-media', false);
        $response->assertSee('data-media-url="'.route('whatsapp-cloud.media', $image).'"', false);
        $response->assertSee('data-media-url="'.route('whatsapp-cloud.media', $video).'"', false);
        $response->assertSee('data-media-url="'.route('whatsapp-cloud.media', $audio).'"', false);
        $response->assertSee('bi-arrow-clockwise', false);
        $response->assertSee('aria-label="Load Photo"', false);
        $response->assertSee('aria-label="Load Video"', false);
        $response->assertSee('aria-label="Load Audio"', false);
        $response->assertDontSee('>Load Photo<', false);
        $response->assertDontSee('>Load Video<', false);
        $response->assertDontSee('>Load Audio<', false);
        $response->assertSee('wa-inbox-media-placeholder--file', false);
        $response->assertSee('target="_blank"', false);
        $response->assertSee(route('whatsapp-cloud.media', $pdf), false);
        $response->assertSee('Open PDF', false);
        $response->assertSee('invoice.pdf', false);
        $response->assertSee('1.4 MB', false);
    }

    public function test_threads_split_across_tabs_with_counts_and_needs_reply_filter(): void
    {
        $user = $this->agent();
        $agent = $user;

        $customerWa = self::WA_ID;
        $unknownWa = '919111222333';
        $spamWa = '919555666777';

        $this->seedInbound($customerWa, 'wamid.CUST', 'Customer ping', now()->subMinutes(3));
        $this->seedInbound($unknownWa, 'wamid.UNK', 'Unknown ping', now()->subMinutes(2), 'Unknown', '9111222333');
        $this->seedInbound($spamWa, 'wamid.SPAM', 'Spam ping', now()->subMinute(), 'Spammer', '9555666777');

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.CUST_OUT',
            'phone_number_id' => '100',
            'wa_id' => $customerWa,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'We replied',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        Order::query()->create([
            'order_id' => 'RD-TAB-CUST',
            'serial_number' => 'SN-TAB',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-TAB',
            'customer_name' => 'Desk Match',
            'customer_email' => 'tab@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        WhatsAppCloudContact::query()->create([
            'wa_id' => $spamWa,
            'customer_phone' => '9555666777',
            'is_spam' => true,
            'marked_spam_by' => $agent->id,
            'marked_spam_at' => now(),
        ]);

        $index = $this->actingAs($user)->get(route('whatsapp-cloud.inbox'));
        $index->assertOk();
        $tabCounts = app(WhatsAppCloudInboxService::class)->threads(needsReplyOnly: false)['tab_counts'];
        $this->assertSame(['customers' => 1, 'unknown' => 1, 'auto' => 0, 'spam' => 1], $tabCounts);
        $index->assertSee('aria-label="Customers"', false);
        $index->assertSee('aria-label="Others"', false);
        $index->assertSee('aria-label="Auto"', false);
        $index->assertSee('aria-label="Spam"', false);

        $unknownTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'unknown', 'needs_reply' => 0]));
        $unknownTab->assertOk();
        $unknownTab->assertSee('Unknown ping', false);
        $unknownTab->assertDontSee('Customer ping', false);

        $needsReply = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 1]));
        $needsReply->assertOk();
        $needsReply->assertSee('Unknown ping', false);
        $needsReply->assertDontSee('Customer ping', false);
        $needsReply->assertDontSee('We replied', false);

        $needsReplyUnknown = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'unknown', 'needs_reply' => 1]));
        $needsReplyUnknown->assertOk();
        $needsReplyUnknown->assertSee('Unknown ping', false);
        $needsReplyUnknown->assertDontSee('Customer ping', false);
    }

    public function test_toggle_spam_moves_thread_and_restores_on_second_post(): void
    {
        $user = $this->agent();
        $waId = '919888777666';
        $this->seedInbound($waId, 'wamid.TOGGLE', 'Spam me', now(), 'Toggle User', '9888777666');

        $this->actingAs($user)
            ->post(route('whatsapp-cloud.threads.spam', $waId))
            ->assertRedirect(route('whatsapp-cloud.inbox', ['wa_id' => $waId, 'tab' => 'spam']))
            ->assertSessionHas('status', 'Contact marked as spam.');

        $this->assertDatabaseHas('whatsapp_cloud_contacts', [
            'wa_id' => $waId,
            'is_spam' => 1,
            'marked_spam_by' => $user->id,
        ]);

        $spamTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'spam', 'wa_id' => $waId]));
        $spamTab->assertOk();
        $spamTab->assertSee('Spam me', false);

        $this->actingAs($user)
            ->post(route('whatsapp-cloud.threads.spam', $waId))
            ->assertRedirect()
            ->assertSessionHas('status', 'Contact restored from spam.');

        $this->assertDatabaseHas('whatsapp_cloud_contacts', [
            'wa_id' => $waId,
            'is_spam' => 0,
            'marked_spam_by' => null,
            'marked_spam_at' => null,
        ]);

        $unknownTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'unknown', 'wa_id' => $waId]));
        $unknownTab->assertOk();
        $unknownTab->assertSee('Spam me', false);
    }

    public function test_wa_id_deep_link_auto_selects_matching_tab(): void
    {
        $user = $this->agent();

        $unknownWa = '919444333222';
        $this->seedInbound($unknownWa, 'wamid.LINK', 'Deep link', now(), 'Linker', '9444333222');

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => $unknownWa]));
        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/class="wa-inbox-tab wa-inbox-tab--icon is-active"[^>]*title="Others"/',
            (string) $response->getContent(),
        );
        $response->assertSee('Deep link', false);
        $response->assertSee('Find Order / Case', false);
    }

    public function test_needs_reply_includes_threads_whose_latest_message_is_auto_reply_until_human_replies(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.NEEDS1', 'Morning ping', now()->subMinutes(10));

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUTO_GREET',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Offline greeting',
            'is_auto_reply' => true,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        Order::query()->create([
            'order_id' => 'RD-AUTO-REPLY',
            'serial_number' => 'SN-AR',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-AR',
            'customer_name' => 'Auto Reply Cust',
            'customer_email' => 'ar@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $needsReply = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 1]));
        $needsReply->assertOk();
        $needsReply->assertSee('Morning ping', false);
        $needsReply->assertDontSee('Offline greeting', false);
        $needsReply->assertDontSee('No conversations in this tab', false);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.HUMAN',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Human reply',
            'is_auto_reply' => false,
            'sent_by_user_id' => $user->id,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now()->addSecond(),
        ]);

        $cleared = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 1]));
        $cleared->assertOk();
        $cleared->assertSee('No conversations in this tab', false);
    }

    public function test_inbox_shows_sender_attribution_and_case_owner_pill(): void
    {
        $user = User::factory()->create(['name' => 'Jyotsana Ravi']);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-CASE-PILL',
            'serial_number' => 'SN-PILL',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-PILL',
            'customer_name' => 'Pill Customer',
            'customer_email' => 'pill@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Open case',
            'description' => 'Open case.',
            'status' => IncidentStatus::Open,
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'assigned_to_user_id' => $user->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.PILL', 'Need case owner', now()->subMinutes(2));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.ATTR',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Pill Customer',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Agent line',
            'sent_by_user_id' => $user->id,
            'is_auto_reply' => false,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $response->assertOk();
        $response->assertSee('title="Jyotsana Ravi"', false);
        $response->assertSee('Owner: Jyotsana', false);
        $response->assertDontSee('Case: JR', false);
        $response->assertSee('Jyotsana Ravi', false);
    }

    public function test_inbox_composer_exposes_structured_catalog_without_chip_bar(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.COMPOSER', 'Hi', now()->subHour());

        $open = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $open->assertOk();
        $open->assertDontSee('id="waQuickReplies"', false);
        $open->assertSee('id="waComposerBoot"', false);
        $open->assertSee('Type a reply…  /', false);
        $open->assertSee('"shortcut":"order"', false);
        $open->assertSee('id="waQuickRepliesBtn"', false);
        $open->assertSee('id="waUpiQrBtn"', false);
        $open->assertDontSee('id="waTemplatesBtn"', false);
        $open->assertSee('"mediaUrl":', false);
        $open->assertDontSee('const mediaUrl', false);

        $expiredWa = '919988776655';
        $this->seedInbound($expiredWa, 'wamid.OLD_UI', 'Expired', now()->subHours(30), 'Expired User', '9988776655');

        $closed = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => $expiredWa]));
        $closed->assertOk();
        $closed->assertSee('24-hour free reply window has expired.', false);
        $closed->assertSee('id="waTemplatesExpiredBtn"', false);
        $closed->assertSee('id="waTemplatesBtn"', false);
        $closed->assertSee('id="waUpiQrBtn"', false);
        $closed->assertDontSee('id="waQuickRepliesBtn"', false);
        $closed->assertSee('Send a Template', false);
    }

    public function test_inbox_loads_meta_approved_templates_and_sends_exact_language_code(): void
    {
        Cache::flush();

        config(['whatsapp_cloud.waba_id' => 'waba-999']);

        Http::fake([
            'graph.facebook.com/v25.0/waba-999/message_templates*' => Http::response([
                'data' => [
                    [
                        'name' => 'hello_world',
                        'language' => 'en_US',
                        'category' => 'UTILITY',
                        'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Hello World']],
                    ],
                    [
                        'name' => 'order_tracking_update',
                        'language' => 'en',
                        'category' => 'UTILITY',
                        'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, your order {{2}} for {{3}} is on the way.']],
                    ],
                ],
            ], 200),
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.TPL_LANG']],
            ], 200),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.META_TPL', 'Hi', now()->subHours(40));

        $inbox = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $inbox->assertOk();
        $inbox->assertSee('"name":"hello_world"', false);
        $inbox->assertSee('"language":"en_US"', false);
        $inbox->assertDontSee('driver_installation_guide', false);

        $this->actingAs($user)->postJson(
            route('whatsapp-cloud.threads.template', self::WA_ID),
            ['template_name' => 'hello_world', 'parameters' => []],
        )->assertOk();

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/messages')) {
                return false;
            }
            $json = $request->data();

            return ($json['template']['language']['code'] ?? null) === 'en_US';
        });
    }

    public function test_template_context_null_device_model_is_not_literal_null_string(): void
    {
        $user = $this->agent();

        Order::query()->create([
            'order_id' => 'RD-NULL-DM',
            'serial_number' => 'SN-NULL',
            'product_name' => 'MFS 110',
            'device_model' => null,
            'transaction_id' => 'TXN-NULL',
            'customer_name' => 'Null Device Cust',
            'customer_email' => 'null@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.NULL_DM', 'Context', now()->subHour());

        $response = $this->actingAs($user)->getJson(route('whatsapp-cloud.threads.messages', self::WA_ID));
        $response->assertOk();
        $response->assertJsonPath('template_context.device_model', '');

        $inbox = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $inbox->assertOk();
        $inbox->assertDontSee('"device_model":"null"', false);
        $inbox->assertSee('"device_model":""', false);
    }

    public function test_whatsapp_inbox_js_wires_enter_key_to_open_customer_360(): void
    {
        $js = file_get_contents(resource_path('js/pages/whatsapp-inbox.js'));
        $this->assertIsString($js);
        $this->assertStringContainsString('initWaCustomer360EnterShortcut', $js);
        $this->assertStringContainsString('waOpenCustomer360', $js);
        $this->assertStringContainsString('wa-inbox-thread', $js);
        $this->assertStringContainsString('canWaInboxEnterOpenCustomer360', $js);
    }

    public function test_thread_messages_json_includes_template_context_from_desk_order(): void
    {
        $user = $this->agent();

        Order::query()->create([
            'order_id' => 'RD-TPL-CTX',
            'serial_number' => 'SN-TPL',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110 Pro',
            'transaction_id' => 'TXN-TPL',
            'customer_name' => 'Template Context Cust',
            'customer_email' => 'tpl@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.TPLCTX', 'Context', now()->subHour());

        $response = $this->actingAs($user)->getJson(route('whatsapp-cloud.threads.messages', self::WA_ID));
        $response->assertOk();
        $response->assertJsonPath('template_context.customer_name', 'Template Context Cust');
        $response->assertJsonPath('template_context.order_id', 'RD-TPL-CTX');
        $response->assertJsonPath('template_context.device_model', 'MFS 110 Pro');
    }

    public function test_send_template_succeeds_when_24h_window_expired(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.TEMPLATE_OUT']],
            ], 200),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.TPL_OLD', 'Old inbound', now()->subHours(40));

        $response = $this->actingAs($user)->postJson(
            route('whatsapp-cloud.threads.template', self::WA_ID),
            [
                'template_name' => 'request_serial_number',
                'parameters' => ['Template Cust', 'MFS 110', 'RD-TPL-CTX'],
            ],
        );

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonStructure(['thread' => ['messages']]);

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.TEMPLATE_OUT',
            'wa_id' => self::WA_ID,
            'direction' => 'outbound',
            'message_type' => 'template',
            'sent_by_user_id' => $user->id,
        ]);
    }

    public function test_send_template_rejects_unknown_template_name(): void
    {
        Http::fake();

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.TPL_BAD', 'Hi', now()->subHour());

        $response = $this->actingAs($user)->postJson(
            route('whatsapp-cloud.threads.template', self::WA_ID),
            ['template_name' => 'not_a_real_template'],
        );

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['template_name']]);
        Http::assertNothingSent();
    }

    public function test_inbox_blade_has_no_inline_style_block(): void
    {
        $blade = file_get_contents(resource_path('views/whatsapp-cloud/inbox.blade.php'));
        $this->assertIsString($blade);
        $this->assertStringNotContainsString('<style>', $blade);
    }

    public function test_reply_meta_oauth_400_returns_422_json_without_outbound_row(): void
    {
        $metaError = 'Invalid OAuth access token - Cannot parse access token';

        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'error' => [
                    'message' => $metaError,
                    'type' => 'OAuthException',
                    'code' => 190,
                ],
            ], 400),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.META_FAIL', 'Help', now()->subHour());

        $response = $this->actingAs($user)->postJson(
            route('whatsapp-cloud.threads.reply', self::WA_ID),
            ['body' => 'Hello'],
        );

        $response->assertUnprocessable();
        $response->assertJsonPath('message', $metaError);
        $response->assertJsonPath('errors.body.0', $metaError);
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_reply_meta_oauth_400_redirects_with_errors_for_form_post(): void
    {
        $metaError = 'Invalid OAuth access token - Cannot parse access token';

        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'error' => [
                    'message' => $metaError,
                    'type' => 'OAuthException',
                    'code' => 190,
                ],
            ], 400),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.META_FAIL_FORM', 'Help', now()->subHour());

        $response = $this->actingAs($user)->post(
            route('whatsapp-cloud.threads.reply', self::WA_ID),
            ['body' => 'Hello'],
        );

        $response->assertRedirect(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $response->assertSessionHasErrors(['body' => $metaError]);
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_send_template_meta_400_returns_422_without_outbound_row(): void
    {
        $metaError = 'Template name does not exist in the translation';

        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'error' => [
                    'message' => $metaError,
                    'type' => 'OAuthException',
                    'code' => 100,
                ],
            ], 400),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.TPL_META_FAIL', 'Old inbound', now()->subHours(40));

        $response = $this->actingAs($user)->postJson(
            route('whatsapp-cloud.threads.template', self::WA_ID),
            [
                'template_name' => 'request_serial_number',
                'parameters' => ['Customer', 'MFS 110', 'RD-999'],
            ],
        );

        $response->assertUnprocessable();
        $response->assertJsonPath('message', $metaError);
        $response->assertJsonPath('errors.template_name.0', $metaError);
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_send_media_meta_400_returns_422_without_outbound_row(): void
    {
        $metaError = 'Unsupported post request. Object with ID does not exist';

        Http::fake([
            'graph.facebook.com/v25.0/555666777/media' => Http::response(['id' => 'meta-media-id'], 200),
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'error' => [
                    'message' => $metaError,
                    'type' => 'OAuthException',
                    'code' => 100,
                ],
            ], 400),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.MEDIA_META_FAIL', 'Photo please', now()->subHour());

        $file = UploadedFile::fake()->image('scan.jpg');

        $response = $this->actingAs($user)->post(
            route('whatsapp-cloud.threads.media', self::WA_ID),
            ['file' => $file],
            ['Accept' => 'application/json'],
        );

        $response->assertUnprocessable();
        $response->assertJsonPath('message', $metaError);
        $response->assertJsonPath('errors.file.0', $metaError);
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_inbox_customer_360_drawer_host_and_incident_button_in_header(): void
    {
        $agent = $this->agent();

        $order = Order::query()->create([
            'order_id' => 'RD-WA-C360',
            'serial_number' => 'SN-C360',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-C360',
            'customer_name' => 'C360 Customer',
            'customer_email' => 'c360@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'C360 case',
            'description' => 'C360 case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.C360URL', 'Ping', now(), 'C360 Customer', '9876543210');

        $inbox = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $inbox->assertOk();
        $inbox->assertSee('data-customer-360-drawer', false);
        $inbox->assertSee('data-incident-id="'.$incident->id.'"', false);
        $inbox->assertSee('aria-label="Open Customer 360"', false);
        $inbox->assertSee('bi-person-vcard', false);
        $inbox->assertSee('wa-inbox-chat-header__identity', false);
        $inbox->assertSee('data-wa-window-expires-at', false);
        $inbox->assertSee('aria-label="Mark Spam"', false);
        $inbox->assertSee('bi-slash-circle', false);
        $inbox->assertDontSee('Open Customer 360 →', false);
        $inbox->assertDontSee('24h window open', false);

        $json = $this->actingAs($agent)->getJson(route('whatsapp-cloud.threads.messages', self::WA_ID));
        $json->assertOk();
        $json->assertJsonPath('incident_id', $incident->id);
        $json->assertJsonPath('order_id', 'RD-WA-C360');
        $json->assertJsonPath('customer_360_url', route('dashboard.service-cases.customer-360', $incident));
    }

    public function test_thread_desk_reference_prefers_order_id_over_incident_reference_in_threads(): void
    {
        $agent = $this->agent();

        $order = Order::query()->create([
            'order_id' => 'RDS9358',
            'serial_number' => 'SN-REF',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-REF',
            'customer_name' => 'Srinivasarao G',
            'customer_email' => 'ref@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $reference = app(IncidentReferenceService::class)->generate();

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => $reference,
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Reference order',
            'description' => 'Reference order.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.REF', 'Reference ping', now()->subMinutes(4));

        $payload = app(WhatsAppCloudInboxService::class)->threads(tab: 'customers');
        $thread = collect($payload['threads'])->firstWhere('wa_id', self::WA_ID);

        $this->assertIsArray($thread);
        $this->assertSame('RDS9358', $thread['desk_reference']);
        $this->assertNotSame($reference, $thread['desk_reference']);
    }

    public function test_thread_list_uses_needs_reply_blue_dot_and_owner_chip_without_legacy_case_pill(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.DOT', 'Needs dot', now()->subMinutes(5));

        Order::query()->create([
            'order_id' => 'RD-DOT',
            'serial_number' => 'SN-DOT',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-DOT',
            'customer_name' => 'Dot Customer',
            'customer_email' => 'dot@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'wa_id' => self::WA_ID]));
        $response->assertOk();
        $response->assertSee('wa-inbox-unread-dot', false);
        $response->assertSee('wa-inbox-owner-chip', false);
        $response->assertDontSee('wa-inbox-window-dot', false);
        $response->assertDontSee('wa-inbox-case-owner-pill', false);
        $response->assertDontSee('Case:', false);
    }

    public function test_customers_and_others_default_to_needs_reply_until_explicitly_disabled(): void
    {
        $user = $this->agent();
        $customerWa = self::WA_ID;
        $unknownWa = '919111222333';

        $this->seedInbound($customerWa, 'wamid.DEF1', 'Customer open', now()->subMinutes(5));
        $this->seedInbound($unknownWa, 'wamid.DEF2', 'Unknown open', now()->subMinutes(4), 'Stranger', '9111222333');

        Order::query()->create([
            'order_id' => 'RD-DEF-CUST',
            'serial_number' => 'SN-DEF',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-DEF',
            'customer_name' => 'Default Cust',
            'customer_email' => 'def@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.DEF_REPLIED',
            'phone_number_id' => '100',
            'wa_id' => '919900001111',
            'customer_phone' => '9900001111',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Closed thread',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);
        $this->seedInbound('919900001111', 'wamid.DEF_OLD', 'Old inbound', now()->subHours(2), 'Done', '9900001111');
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.DEF_OUT',
            'phone_number_id' => '100',
            'wa_id' => '919900001111',
            'customer_phone' => '9900001111',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'We replied',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $defaultCustomers = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers']));
        $defaultCustomers->assertOk();
        $defaultCustomers->assertSee('Customer open', false);
        $defaultCustomers->assertDontSee('We replied', false);
        $defaultCustomers->assertSee('wa-inbox-needs-reply is-active', false);

        $disabled = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 0]));
        $disabled->assertOk();
        $disabled->assertDontSee('wa-inbox-needs-reply is-active', false);
    }

    public function test_owner_assignment_rejects_admin_and_allows_support_agent_on_linked_incident(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $agent = $this->agent();
        $supportB = User::factory()->create(['name' => 'Support B']);
        $supportB->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-OWN',
            'serial_number' => 'SN-OWN',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-OWN',
            'customer_name' => 'Owner Cust',
            'customer_email' => 'own@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::WhatsApp,
            'title' => 'WA owner',
            'description' => 'WA owner test',
            'status' => IncidentStatus::Open,
            'assigned_to_user_id' => $admin->id,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.OWN', 'Assign me', now()->subMinute());

        $assignable = app(WhatsAppCloudInboxService::class)->assignableInboxOwners();
        $this->assertNotEmpty($assignable);
        $this->assertFalse(collect($assignable)->contains(fn (array $row): bool => (int) $row['id'] === (int) $admin->id));

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.owner', self::WA_ID), [
                'assigned_to_user_id' => $admin->id,
            ])
            ->assertUnprocessable();

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.owner', self::WA_ID), [
                'assigned_to_user_id' => $supportB->id,
            ])
            ->assertOk();

        $incident->refresh();
        $this->assertSame($supportB->id, (int) $incident->assigned_to_user_id);
    }

    public function test_sla_dot_turns_red_after_ten_working_minutes_and_stays_blue_during_lunch(): void
    {
        Cache::flush();
        config(['whatsapp_cloud.inbox_not_before' => null]);

        $slaWaId = '919888777666';
        $tz = config('app.timezone');

        $user = $this->agent();
        WhatsAppCloudMessage::query()->where('wa_id', $slaWaId)->delete();
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:55:00', $tz));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.SLA',
            'phone_number_id' => '100',
            'wa_id' => $slaWaId,
            'customer_phone' => '9888777666',
            'contact_name' => 'SLA Test',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Delayed',
            'media_status' => 'none',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-07-06 11:20:00', $tz));

        Order::query()->create([
            'order_id' => 'RD-SLA',
            'serial_number' => 'SN-SLA',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-SLA',
            'customer_name' => 'SLA Cust',
            'customer_email' => 'sla@example.com',
            'customer_phone' => '9888777666',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $schedule = new TeamMemberWorkSchedule([
            'work_start_time' => '10:00:00',
            'work_end_time' => '19:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:30:00',
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);
        $workingMinutes = app(BusinessHoursSlaCalculator::class)->elapsedBusinessMinutes(
            Carbon::parse('2026-07-06 10:55:00', $tz),
            Carbon::parse('2026-07-06 11:20:00', $tz),
            null,
            $schedule,
        );
        $this->assertGreaterThan(10, $workingMinutes);

        $payload = app(WhatsAppCloudInboxService::class)->threads(
            tab: 'customers',
            needsReplyOnly: false,
            preferredWaId: $slaWaId,
        );
        $this->assertNotEmpty($payload['threads']);
        $this->assertSame('wa-inbox-dot--delayed', $payload['threads'][0]['sla_dot_class'] ?? null);

        $delayed = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'wa_id' => $slaWaId, 'needs_reply' => 0]));
        $delayed->assertOk();
        $delayed->assertSee('wa-inbox-dot--delayed', false);

        Carbon::setTestNow(Carbon::parse('2026-07-06 13:20:00', $tz));
        WhatsAppCloudMessage::query()->where('wa_id', $slaWaId)->delete();
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.LUNCH',
            'phone_number_id' => '100',
            'wa_id' => $slaWaId,
            'customer_phone' => '9888777666',
            'contact_name' => 'SLA Test',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Lunch window',
            'media_status' => 'none',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-07-06 13:50:00', $tz));

        $lunchPayload = app(WhatsAppCloudInboxService::class)->threads(
            tab: 'customers',
            needsReplyOnly: false,
            preferredWaId: $slaWaId,
        );
        $this->assertNotEmpty($lunchPayload['threads']);
        $this->assertNotSame('wa-inbox-dot--delayed', $lunchPayload['threads'][0]['sla_dot_class'] ?? null);

        Carbon::setTestNow();
    }

    public function test_note_tab_saves_internal_remark_on_linked_incident(): void
    {
        $agent = $this->agent();

        $order = Order::query()->create([
            'order_id' => 'RD-NOTE',
            'serial_number' => 'SN-NOTE',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-NOTE',
            'customer_name' => 'Note Cust',
            'customer_email' => 'note@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::WhatsApp,
            'title' => 'WA note',
            'description' => 'WA note test',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.NOTE', 'Note thread', now()->subMinute());

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.note', self::WA_ID), [
                'body' => 'Internal WA inbox note',
            ])
            ->assertOk();

        $this->assertDatabaseHas('remarks', [
            'remarkable_type' => $incident->getMorphClass(),
            'remarkable_id' => $incident->id,
            'body' => 'Internal WA inbox note',
            'user_id' => $agent->id,
        ]);
    }

    public function test_inbox_not_before_cutoff_hides_older_threads_counts_and_kpi(): void
    {
        Cache::flush();
        config(['whatsapp_cloud.inbox_not_before' => '2026-12-10 20:00:00']);

        $user = $this->agent();

        Order::query()->create([
            'order_id' => 'RD-CUT',
            'serial_number' => 'SN-CUT',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-CUT',
            'customer_name' => 'Cut Cust',
            'customer_email' => 'cut@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.OLD', 'Before cutoff', Carbon::parse('2026-12-10 19:30:00', config('app.timezone')));
        $this->seedInbound(self::WA_ID, 'wamid.NEW', 'After cutoff', Carbon::parse('2026-12-10 20:30:00', config('app.timezone')));

        $counts = app(WhatsAppCloudInboxService::class)->needsReplyCounts();
        $this->assertSame(1, $counts['total']);

        $html = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'needs_reply' => 0]))->assertOk()->getContent();
        $this->assertStringContainsString('After cutoff', $html);
        $this->assertStringNotContainsString('Before cutoff', $html);
    }

    public function test_thread_header_single_formatted_phone_spam_in_identity_and_lightbox_markup(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.P29HDR', 'Header polish', now()->subMinutes(2));

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $response->assertOk();
        $response->assertSee('+91 98765 43210', false);
        $response->assertDontSee('+'.self::WA_ID.' · 9876543210', false);
        $response->assertDontSee('9876543210 · 9876543210', false);
        $response->assertSee('wa-inbox-chat-header__phone-row', false);
        $response->assertSee('aria-label="Mark Spam"', false);
        $response->assertSee('id="waInboxImageLightbox"', false);
        $response->assertSee('data-wa-lightbox-close', false);
        $lightboxJs = file_get_contents(resource_path('js/pages/whatsapp-inbox.js'));
        $bubble = file_get_contents(resource_path('views/whatsapp-cloud/partials/message-bubble.blade.php'));
        $this->assertIsString($lightboxJs);
        $this->assertIsString($bubble);
        $this->assertStringContainsString('data-wa-image-lightbox', $lightboxJs);
        $this->assertStringContainsString('data-wa-load-media', $bubble);
    }

    public function test_customer_360_shows_whatsapp_chat_link_when_messages_exist(): void
    {
        $agent = $this->agent();

        $order = Order::query()->create([
            'order_id' => 'RD-WA-LINK',
            'serial_number' => 'SN-WA',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-WA',
            'customer_name' => 'WA Customer',
            'customer_email' => 'wa@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'WA case',
            'description' => 'WA case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.C360', 'Ping', now(), 'WA Customer', '9876543210');

        $response = $this->actingAs($agent)->get(route('dashboard.service-cases.customer-360', $incident));

        $response->assertOk();
        $response->assertSee('c360-header-shortcut--whatsapp', false);
        $response->assertSee(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]), false);
        $response->assertDontSee('WhatsApp Chat', false);
    }

    public function test_thread_list_shows_desk_name_and_reference_phone_for_customers(): void
    {
        $user = $this->agent();

        Order::query()->create([
            'order_id' => 'SC85745',
            'serial_number' => 'SN-NAME',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-NAME',
            'customer_name' => 'Desk Customer Name',
            'customer_email' => 'desk@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.NAME1', 'Hi', now()->subMinute(), 'WhatsApp Profile Name');

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'wa_id' => self::WA_ID]));
        $response->assertOk();
        $response->assertSee('Desk Customer Name', false);
        $response->assertSee('SC85745 · +91 98765 43210', false);
        $response->assertDontSee('WhatsApp Profile Name ·', false);
    }

    public function test_thread_list_unknown_tab_uses_profile_name_with_phone_subtitle(): void
    {
        $user = $this->agent();
        $unknownWaId = '918888888888';
        $this->seedInbound($unknownWaId, 'wamid.UNK1', 'Ping', now()->subMinute(), 'Unknown Friend', '8888888888');

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'unknown', 'wa_id' => $unknownWaId]));
        $response->assertOk();
        $response->assertSee('Unknown Friend', false);
        $response->assertSee('+91 88888 88888', false);
    }

    public function test_send_template_stores_human_readable_body_without_legacy_prefix(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.HUMAN_TPL']],
            ], 200),
        ]);

        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.HUMAN_IN', 'Hi', now()->subHour());

        $this->actingAs($user)->postJson(
            route('whatsapp-cloud.threads.template', self::WA_ID),
            [
                'template_name' => 'request_serial_number',
                'parameters' => ['Vishal', 'MFS 110', 'SC85745'],
            ],
        )->assertOk();

        $stored = WhatsAppCloudMessage::query()->where('wamid', 'wamid.HUMAN_TPL')->value('body');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('[Template:', $stored);
        $this->assertStringContainsString('Vishal', $stored);
        $this->assertStringContainsString('SC85745', $stored);
    }

    public function test_legacy_template_body_renders_cleanly_with_template_tag(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.LEG_IN', 'Help', now()->subHour());

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.LEG_TPL',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => '[Template: support_schedule_followup] body:Mani|RDS9423; btn:tracking',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'sent_at' => now(),
            'sent_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));
        $response->assertOk();
        $response->assertSee('Hi Mani, following up on support request RDS9423.', false);
        $response->assertSee('wa-inbox-bubble-template-tag', false);
        $response->assertDontSee('[Template:', false);
        $response->assertDontSee('btn:tracking', false);
    }

    public function test_outbound_only_template_thread_appears_in_auto_not_customers(): void
    {
        $user = $this->agent();
        $autoWa = '919900011122';

        Order::query()->create([
            'order_id' => 'RD-AUTO-TAB',
            'serial_number' => 'SN-AUTO',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-AUTO',
            'customer_name' => 'Template Only Cust',
            'customer_email' => 'auto@example.com',
            'customer_phone' => '9900011122',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUTO_ONLY',
            'phone_number_id' => '100',
            'wa_id' => $autoWa,
            'customer_phone' => '9900011122',
            'contact_name' => 'Template Only Cust',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'Hi Template Only Cust, your order RD-AUTO-TAB is on the way.',
            'media_status' => 'none',
            'delivery_status' => 'delivered',
            'created_at' => now(),
        ]);

        $customersTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers']));
        $customersTab->assertOk();
        $autoCounts = app(WhatsAppCloudInboxService::class)->threads(needsReplyOnly: false)['tab_counts'];
        $this->assertSame(1, $autoCounts['auto']);
        $this->assertSame(0, $autoCounts['customers']);
        $customersTab->assertDontSee('RD-AUTO-TAB', false);

        $autoTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'auto']));
        $autoTab->assertOk();
        $autoTab->assertSee('RD-AUTO-TAB', false);
        $autoTab->assertSee('Template Only Cust', false);
    }

    public function test_inbound_on_auto_thread_moves_to_customers_with_needs_reply(): void
    {
        $user = $this->agent();
        $waId = '919900011122';

        Order::query()->create([
            'order_id' => 'RD-AUTO-IN',
            'serial_number' => 'SN-AUTO-IN',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-AUTO-IN',
            'customer_name' => 'Replied Cust',
            'customer_email' => 'replied@example.com',
            'customer_phone' => '9900011122',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUTO_BEFORE',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9900011122',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'Automated outreach',
            'media_status' => 'none',
            'delivery_status' => 'delivered',
            'created_at' => now()->subHour(),
        ]);

        $this->seedInbound($waId, 'wamid.AUTO_REPLY', 'Thanks', now(), 'Replied Cust', '9900011122');

        $customersTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'customers', 'wa_id' => $waId]));
        $customersTab->assertOk();
        $this->assertMatchesRegularExpression(
            '/class="wa-inbox-tab wa-inbox-tab--icon is-active"[^>]*title="Customers"/',
            (string) $customersTab->getContent(),
        );
        $movedCounts = app(WhatsAppCloudInboxService::class)->threads(needsReplyOnly: false)['tab_counts'];
        $this->assertSame(1, $movedCounts['customers']);
        $this->assertSame(0, $movedCounts['auto']);
        $customersTab->assertSee('Thanks', false);
        $customersTab->assertDontSee('wa-inbox-unread-dot', false);

        $autoTab = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'auto']));
        $autoTab->assertOk();
        $autoTab->assertSee('No conversations in this tab', false);
    }

    public function test_wa_id_deep_link_selects_auto_tab_when_thread_is_outbound_only(): void
    {
        $user = $this->agent();
        $waId = '919911223344';

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.DEEP_AUTO',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9911223344',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'Template only',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', [
            'wa_id' => $waId,
            'tab' => 'customers',
        ]));
        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/class="wa-inbox-tab wa-inbox-tab--icon is-active"[^>]*title="Auto"/',
            (string) $response->getContent(),
        );
        $response->assertSee('Template only', false);
    }

    public function test_needs_reply_counts_exclude_spam_and_sidebar_shows_dot_without_digits(): void
    {
        Cache::flush();
        $user = $this->agent();

        $this->seedInbound(self::WA_ID, 'wamid.NR1', 'Customer ping', now()->subMinutes(4));
        $this->seedInbound('918888888888', 'wamid.NR2', 'Unknown ping', now()->subMinutes(3), contactName: 'Stranger', customerPhone: '8888888888');

        Order::query()->create([
            'order_id' => 'NR-CUST',
            'serial_number' => 'SN-NR',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-NR',
            'customer_name' => 'Needs Reply Cust',
            'customer_email' => 'nr@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        WhatsAppCloudContact::query()->create([
            'wa_id' => '917777777777',
            'customer_phone' => '7777777777',
            'is_spam' => true,
        ]);
        $this->seedInbound('917777777777', 'wamid.NR_SPAM', 'Spam ping', now()->subMinutes(2), contactName: 'Spammy', customerPhone: '7777777777');

        $counts = app(WhatsAppCloudInboxService::class)->needsReplyCounts();
        $this->assertSame(2, $counts['total']);
        $this->assertSame(1, $counts['customers']);
        $this->assertSame(1, $counts['unknown']);

        $this->assertTrue(app(WhatsAppCloudInboxService::class)->sidebarShowsNeedsReplyDot());

        $inbox = $this->actingAs($user)->get(route('whatsapp-cloud.inbox'));
        $inbox->assertOk();
        $inbox->assertSee('app-sidebar-wa-dot', false);
        $inbox->assertDontSee('app-sidebar-wa-badge', false);
        $inbox->assertSee('WhatsApp Inbox', false);
        $inbox->assertSee('needs reply', false);
    }

    public function test_auto_tab_returns_threads_when_needs_reply_filter_is_on(): void
    {
        $user = $this->agent();
        $autoWa = '919911223344';

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUTO_TAB_ONLY',
            'phone_number_id' => '100',
            'wa_id' => $autoWa,
            'customer_phone' => '9911223344',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Template blast only',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['tab' => 'auto', 'needs_reply' => 1]));
        $response->assertOk();
        $response->assertSee('Template blast only', false);
    }

    public function test_unified_needs_reply_lists_customers_before_others_with_combined_superscript(): void
    {
        $user = $this->agent();
        $customerWa = self::WA_ID;
        $unknownWa = '918800001111';

        $this->seedInbound($customerWa, 'wamid.UNI1', 'Customer latest', now()->subMinute());
        $this->seedInbound($unknownWa, 'wamid.UNI2', 'Others latest', now(), 'Gurmit Singh', '8800001111');

        Order::query()->create([
            'order_id' => 'RD-UNI',
            'serial_number' => 'SN-UNI',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-UNI',
            'customer_name' => 'Desk Unified',
            'customer_email' => 'uni@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $payload = app(WhatsAppCloudInboxService::class)->threads(tab: 'customers', needsReplyOnly: true);
        $titles = collect($payload['threads'])->pluck('display_title')->values()->all();
        $this->assertSame(['Desk Unified', 'Gurmit Singh'], $titles);
        $this->assertSame(2, (int) $payload['needs_reply_count']);

        $html = (string) $this->actingAs($user)->get(route('whatsapp-cloud.inbox', ['needs_reply' => 1]))->assertOk()->getContent();
        $customerPos = strpos($html, 'Customer latest');
        $othersPos = strpos($html, 'Gurmit Singh');
        $this->assertNotFalse($customerPos);
        $this->assertNotFalse($othersPos);
        $this->assertLessThan($othersPos, $customerPos);
        $this->assertStringContainsString('Others · 1', $html);
        $this->assertMatchesRegularExpression('/wa-inbox-needs-reply is-active[^<]*<sup[^>]*>2<\/sup>/', $html);
    }

    public function test_needs_reply_preview_uses_last_inbound_instead_of_auto_reply(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.PREV_IN', 'Real customer question', now()->subMinutes(5));

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PREV_AUTO',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'AUTO-REPLY offline greeting',
            'is_auto_reply' => true,
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $thread = collect(app(WhatsAppCloudInboxService::class)->threads(tab: 'customers', needsReplyOnly: true)['threads'])
            ->firstWhere('wa_id', self::WA_ID);
        $this->assertIsArray($thread);
        $this->assertSame('Real customer question', $thread['preview']);
    }

    public function test_inbox_sidebar_highlights_only_whatsapp_icon_not_home(): void
    {
        $user = $this->agent();

        $html = (string) $this->actingAs($user)->get(route('whatsapp-cloud.inbox'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-nav-key="whatsapp_cloud\.inbox"[^>]*active|active[^>]*data-nav-key="whatsapp_cloud\.inbox"/s', $html);
        $this->assertDoesNotMatchRegularExpression('/data-nav-key="home_desk\.destination"[^>]*active|active[^>]*data-nav-key="home_desk\.destination"/s', $html);
    }

    public function test_unsupported_inbound_renders_muted_system_notice_in_thread_view(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.VISIBLE', 'Visible line', now()->subMinute());

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.EMPTY',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'unsupported',
            'body' => null,
            'raw_payload' => [
                'message' => [
                    'errors' => [
                        ['title' => 'Message type is not supported'],
                    ],
                ],
            ],
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => now(),
        ]);

        $payload = app(WhatsAppCloudInboxService::class)->threadMessages(self::WA_ID);
        $this->assertCount(2, $payload['messages']);
        $unsupported = collect($payload['messages'])->firstWhere('message_type', 'unsupported');
        $this->assertIsArray($unsupported);
        $this->assertSame('Message type is not supported', $unsupported['unsupported_notice']);

        $html = (string) $this->actingAs($user)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('wa-inbox-system-pill', $html);
        $this->assertStringContainsString('Message type is not supported', $html);
    }

    public function test_composer_controls_are_initialized_from_the_module_inside_the_thread_pane(): void
    {
        $blade = file_get_contents(resource_path('views/whatsapp-cloud/partials/thread-pane.blade.php'));
        $this->assertIsString($blade);
        $sectionEnd = strrpos($blade, '</section>');
        $this->assertNotFalse($sectionEnd);
        $afterSection = substr($blade, (int) $sectionEnd);
        $this->assertDoesNotMatchRegularExpression('/<script\b(?![^>]*type="application\/json")/i', $afterSection);
        $this->assertStringContainsString("'mediaUrl'", $blade);
        $this->assertStringContainsString("'customerPhone'", $blade);
        $this->assertStringContainsString("'waId'", $blade);
        $this->assertStringContainsString("'contactName'", $blade);
        $this->assertStringContainsString('id="waComposerBoot"', $blade);

        $page = file_get_contents(resource_path('js/pages/whatsapp-inbox.js'));
        $composer = file_get_contents(resource_path('js/whatsapp-inbox-composer.js'));
        $this->assertIsString($page);
        $this->assertIsString($composer);
        $this->assertStringContainsString('initWaComposerControls(pageRoot', $page);
        $this->assertStringContainsString('dataset.waComposerBound', $composer);
        $this->assertStringContainsString('boot.customerPhone', $composer);
        $this->assertStringContainsString('normalizePhoneDigits', $composer);
        $this->assertStringContainsString('AbortController', $composer);
        $this->assertStringContainsString('dataset.noteUrl', $composer);
        $this->assertStringContainsString("Accept: 'application/json'", $composer);
    }

    public function test_agent_role_can_reply_send_media_template_and_save_note(): void
    {
        Http::fake([
            'graph.facebook.com/*/media' => Http::response(['id' => 'meta-media-agent'], 200),
            'graph.facebook.com/*/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.AGENT.REPLY']]], 200)
                ->push(['messages' => [['id' => 'wamid.AGENT.MEDIA']]], 200)
                ->push(['messages' => [['id' => 'wamid.AGENT.TPL']]], 200),
        ]);

        config([
            'r2.endpoint' => '',
            'r2.bucket' => '',
            'r2.access_key_id' => '',
            'r2.secret_access_key' => '',
        ]);

        $agent = User::factory()->create(['name' => 'Shubhanshi']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->assertFalse($agent->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN));

        $this->seedInbound(self::WA_ID, 'wamid.AGENT.IN', 'Need help', now()->subHour());

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.note', self::WA_ID), ['body' => 'Unlinked note'])
            ->assertCreated()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('whatsapp_thread_notes', [
            'wa_id' => self::WA_ID,
            'body' => 'Unlinked note',
            'author_user_id' => $agent->id,
        ]);

        $order = Order::query()->create([
            'order_id' => 'RD-AGENT-NOTE',
            'serial_number' => 'SN-AGENT',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-AGENT',
            'customer_name' => 'Agent Note Cust',
            'customer_email' => 'agent-note@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::WhatsApp,
            'title' => 'Agent note',
            'description' => 'Agent note',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.reply', self::WA_ID), ['body' => 'Agent reply'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($agent)
            ->post(route('whatsapp-cloud.threads.media', self::WA_ID), [
                'file' => UploadedFile::fake()->image('scan.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.template', self::WA_ID), [
                'template_name' => 'request_serial_number',
                'parameters' => ['Agent Note Cust', 'MFS 110', 'RD-AGENT'],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($agent)
            ->postJson(route('whatsapp-cloud.threads.note', self::WA_ID), ['body' => 'Saved by agent'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('remarks', [
            'remarkable_type' => $incident->getMorphClass(),
            'remarkable_id' => $incident->id,
            'body' => 'Saved by agent',
            'user_id' => $agent->id,
        ]);
    }

    private function agent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    public function test_inbox_partial_request_returns_thread_pane_without_layout(): void
    {
        $user = $this->agent();
        $this->seedInbound(self::WA_ID, 'wamid.partial-pane', 'Partial pane hello', now());

        $response = $this->actingAs($user)
            ->withHeaders(['X-Inbox-Partial' => '1'])
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]));

        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringNotContainsString('<!DOCTYPE', $html);
        $this->assertStringContainsString('wa-inbox-chat', $html);
        $this->assertStringContainsString('Partial pane hello', $html);
    }

    private function seedInbound(
        string $waId,
        string $wamid,
        string $body,
        Carbon $at,
        ?string $contactName = 'Ravi Test',
        string $customerPhone = '9876543210',
    ): WhatsAppCloudMessage {
        Carbon::setTestNow($at);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => $customerPhone,
            'contact_name' => $contactName,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        Carbon::setTestNow();

        return $message;
    }
}