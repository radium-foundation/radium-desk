<?php

namespace Tests\Feature\Inbox;

use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\EmailInboxThreadState;
use App\Services\IncomingEmail\EmailInboxService;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InboxP14GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    private const WA_CUSTOMER = '919876543210';

    private const WA_AUTO = '919911223344';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'inbound_email.enabled' => true,
            'inbound_email.inbox.not_before' => '2026-12-11 00:00:00',
        ]);
    }

    public function test_whatsapp_search_finds_replied_thread_while_needs_reply_filter_is_on(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_CUSTOMER, 'wamid.P14-REPLIED-IN', 'Archived inbound', now()->subHours(2));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P14-REPLIED-OUT',
            'phone_number_id' => '100',
            'wa_id' => self::WA_CUSTOMER,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'We replied already',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now()->subHour(),
        ]);

        $filtered = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
        ]));
        $filtered->assertOk();
        $filtered->assertDontSee('We replied already', false);

        $search = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
            'q' => '9876543210',
        ]));
        $search->assertOk();
        $search->assertSee('We replied already', false);
        $search->assertSee('wa-inbox-needs-reply', false);
        $search->assertDontSee('wa-inbox-needs-reply is-active', false);
    }

    public function test_whatsapp_search_finds_auto_tab_thread_from_customers_tab(): void
    {
        $agent = $this->supportAgent();

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P14-AUTO',
            'phone_number_id' => '100',
            'wa_id' => self::WA_AUTO,
            'customer_phone' => '9911223344',
            'contact_name' => 'Auto Blast',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Template blast only',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $tabOnly = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
        ]));
        $tabOnly->assertOk();
        $tabOnly->assertDontSee('Template blast only', false);

        $search = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
            'q' => 'Auto Blast',
        ]));
        $search->assertOk();
        $search->assertSee('Template blast only', false);
    }

    public function test_whatsapp_ten_digit_search_matches_indian_wa_id(): void
    {
        $agent = $this->supportAgent();
        $waId = '919852525656';

        $this->seedInbound($waId, 'wamid.P14-PHONE', 'Lookup me', now()->subMinutes(10), null, '9852525656');

        $search = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
            'q' => '9852525656',
        ]));

        $search->assertOk();
        $search->assertSee('Lookup me', false);
    }

    public function test_whatsapp_search_bypasses_owner_filter(): void
    {
        $viewer = $this->supportAgent('Viewer Agent');
        $owner = $this->supportAgent('Owner Agent');

        $order = Order::query()->create([
            'order_id' => 'RD-P14-OWNER',
            'serial_number' => 'SN-P14',
            'product_name' => 'MFS',
            'device_model' => 'MFS',
            'transaction_id' => 'TX-P14',
            'customer_name' => 'Owner Cust',
            'customer_email' => 'owner-p14@example.com',
            'customer_phone' => '9876501234',
            'status' => 'active',
            'created_by' => $owner->id,
        ]);

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC-P14-OWNER',
            'category' => 'General',
            'source' => IncidentSource::WhatsApp,
            'title' => 'Owner case',
            'description' => 'Owner case',
            'status' => IncidentStatus::Open,
            'assigned_to_user_id' => $owner->id,
            'created_by' => $owner->id,
            'updated_by' => $owner->id,
        ]);

        $otherWa = '919876501234';
        $this->seedInbound($otherWa, 'wamid.P14-OWNER-IN', 'Owned thread', now()->subMinutes(5), 'Owner Cust', '9876501234');

        $ownerScoped = $this->actingAs($viewer)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
            'owner' => 'mine',
        ]));
        $ownerScoped->assertOk();
        $ownerScoped->assertDontSee('Owned thread', false);

        $search = $this->actingAs($viewer)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
            'owner' => 'mine',
            'q' => '9876501234',
        ]));
        $search->assertOk();
        $search->assertSee('Owned thread', false);
    }

    public function test_whatsapp_clearing_search_restores_needs_reply_default(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_CUSTOMER, 'wamid.P14-CLEAR-IN', 'Open now', now()->subMinutes(4));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P14-CLEAR-OUT',
            'phone_number_id' => '100',
            'wa_id' => self::WA_CUSTOMER,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Closed thread',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $cleared = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
        ]));
        $cleared->assertOk();
        $cleared->assertDontSee('Closed thread', false);

        $this->assertStringContainsString('needs_reply=1', (string) $cleared->getContent());
    }

    public function test_whatsapp_empty_global_search_message_and_auto_tab_svg(): void
    {
        $agent = $this->supportAgent();

        $response = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'q' => 'no-such-thread-xyz',
        ]));
        $response->assertOk();
        $response->assertSee('No conversations match your search.', false);
        $response->assertSee('fill="none" stroke="currentColor" stroke-width="1.5"', false);
    }

    public function test_email_search_finds_replied_thread_across_tabs_and_shows_empty_copy(): void
    {
        $agent = $this->supportAgent();

        $this->createIncoming([
            'thread_id' => 'thr-p14-auto',
            'from_email' => 'notify@amazon.com',
            'from_name' => 'Amazon Auto',
            'subject' => 'Shipment update',
            'preview' => 'Shipment update',
            'received_at' => '2026-12-11 11:00:00',
        ]);

        $this->createIncoming([
            'thread_id' => 'thr-p14-replied',
            'from_email' => 'buyer@example.com',
            'from_name' => 'Buyer Replied',
            'subject' => 'Warranty question',
            'preview' => 'Still open body',
            'received_at' => '2026-12-11 10:00:00',
            'order_id' => $this->seedOrder('buyer@example.com')->id,
        ]);

        EmailInboxThreadState::query()->updateOrCreate(
            ['thread_id' => 'thr-p14-replied'],
            ['needs_reply_dismissed_at' => '2026-12-11 10:30:00'],
        );

        $service = app(EmailInboxService::class);
        $needsReplyOnly = collect($service->threads(tab: 'customers', needsReplyOnly: true)['threads']);
        $this->assertNull($needsReplyOnly->firstWhere('thread_id', 'thr-p14-replied'));
        $this->assertNull($needsReplyOnly->firstWhere('thread_id', 'thr-p14-auto'));

        $searchReplied = collect($service->threads(
            search: 'buyer@example.com',
            tab: 'customers',
            needsReplyOnly: true,
        )['threads']);
        $this->assertSame('thr-p14-replied', $searchReplied->firstWhere('thread_id', 'thr-p14-replied')['thread_id'] ?? null);

        $searchAuto = collect($service->threads(
            search: 'notify@amazon.com',
            tab: 'customers',
            needsReplyOnly: true,
        )['threads']);
        $this->assertSame('thr-p14-auto', $searchAuto->firstWhere('thread_id', 'thr-p14-auto')['thread_id'] ?? null);

        $htmlSearch = $this->actingAs($agent)->get(route('email-inbox.index', [
            'tab' => 'customers',
            'needs_reply' => 1,
            'q' => 'buyer@example.com',
        ]));
        $htmlSearch->assertOk();
        $htmlSearch->assertSee('buyer@example.com', false);

        $empty = $this->actingAs($agent)->get(route('email-inbox.index', [
            'tab' => 'customers',
            'q' => 'zzz-not-found',
        ]));
        $empty->assertOk();
        $empty->assertSee('No conversations match your search.', false);

        $clearedNeedsReply = collect($service->threads(tab: 'customers', needsReplyOnly: true)['threads']);
        $this->assertNull($clearedNeedsReply->firstWhere('thread_id', 'thr-p14-replied'));
    }

    private function supportAgent(string $name = 'Support Agent'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function seedInbound(
        string $waId,
        string $wamid,
        string $body,
        Carbon $at,
        ?string $contactName = null,
        ?string $customerPhone = null,
    ): void {
        WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => $customerPhone ?? '9876543210',
            'contact_name' => $contactName,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => $at,
        ]);
    }

    private function createIncoming(array $overrides = []): IncomingEmailMessage
    {
        return IncomingEmailMessage::query()->create(array_merge([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'channel' => 'support',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-'.($overrides['thread_id'] ?? uniqid('thr-', true)),
            'thread_id' => $overrides['thread_id'] ?? 'thr-'.uniqid(),
            'from_email' => 'human@example.com',
            'from_name' => 'Human',
            'to_emails' => ['support@radiumbox.com'],
            'subject' => 'Help',
            'preview' => 'Help',
            'received_at' => now()->subHour(),
            'attachment_count' => 0,
            'status' => IncomingEmailMessageStatus::Received,
        ], $overrides));
    }

    private function seedOrder(string $email): Order
    {
        $creator = User::factory()->create();

        return Order::query()->create([
            'order_id' => 'RD-P14-'.substr(md5($email), 0, 6),
            'serial_number' => 'SN-P14',
            'product_name' => 'MFS',
            'device_model' => 'MFS',
            'transaction_id' => 'TX-P14',
            'customer_name' => 'Buyer',
            'customer_email' => $email,
            'customer_phone' => '9999999999',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);
    }
}