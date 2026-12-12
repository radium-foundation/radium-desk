<?php

namespace Tests\Feature\Inbox;

use App\Models\BonvoiceCallEvent;
use App\Models\EmailInboxThreadState;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\CustomerLastInteractedAgentResolver;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\IntakeChannel;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InboxP13PolishTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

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
            'inbound_email.enabled' => true,
        ]);
    }

    public function test_whatsapp_inbox_defaults_to_needs_reply_with_wa_id_present(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_ID, 'wamid.P13-1', 'Need help', now()->subMinutes(3));

        $response = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'wa_id' => self::WA_ID,
        ]));

        $response->assertOk();
        $response->assertSee('wa-inbox-needs-reply is-active', false);
    }

    public function test_whatsapp_explicit_needs_reply_zero_shows_all_messages(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_ID, 'wamid.P13-2', 'Open', now()->subMinutes(4));
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P13-2-out',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Handled',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 0,
        ]));

        $response->assertOk();
        $response->assertDontSee('wa-inbox-needs-reply is-active', false);
    }

    public function test_whatsapp_archive_dismisses_needs_reply_until_new_inbound(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_ID, 'wamid.P13-ARCH-1', 'Queue me', now()->subMinutes(8));

        $this->actingAs($agent)->post(route('whatsapp-cloud.threads.archive', self::WA_ID), [
            'needs_reply' => '1',
        ])->assertRedirect();

        $inbox = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
        ]));
        $inbox->assertOk();
        $inbox->assertDontSee('Queue me', false);

        $this->seedInbound(self::WA_ID, 'wamid.P13-ARCH-2', 'Back again', now()->subMinute());
        app(WhatsAppCloudInboxService::class)->clearNeedsReplyDismissOnInbound(self::WA_ID);

        $reopened = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox', [
            'tab' => 'customers',
            'needs_reply' => 1,
        ]));
        $reopened->assertOk();
        $reopened->assertSee('Back again', false);
    }

    public function test_whatsapp_reply_redirect_preserves_needs_reply_filter(): void
    {
        $agent = $this->supportAgent();
        $this->seedInbound(self::WA_ID, 'wamid.P13-REDIRECT', 'Help', now()->subMinutes(2));

        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response(['messages' => [['id' => 'm-out']]], 200),
        ]);

        $response = $this->actingAs($agent)->post(route('whatsapp-cloud.threads.reply', self::WA_ID), [
            'body' => 'On it',
            'needs_reply' => '1',
            'tab' => 'customers',
        ]);

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('needs_reply=1', $location);
        $this->assertStringContainsString('wa_id='.self::WA_ID, $location);
    }

    public function test_customer_last_interacted_agent_resolver_prefers_latest_eligible_agent(): void
    {
        $admin = User::factory()->create(['bonvoice_extension' => '9001']);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $agentA = $this->supportAgent('Agent A', '9100000001');
        $agentB = $this->supportAgent('Agent B', '9100000002');

        $order = Order::query()->create([
            'order_id' => 'RD-P13',
            'serial_number' => 'SN-P13',
            'product_name' => 'MFS',
            'device_model' => 'MFS',
            'transaction_id' => 'TX-P13',
            'customer_name' => 'Cust',
            'customer_email' => 'p13@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $agentA->id,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC-P13',
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Case',
            'description' => 'Case',
            'status' => IncidentStatus::Open,
            'assigned_to_user_id' => $agentB->id,
            'created_by' => $agentA->id,
            'updated_by' => $agentB->id,
        ]);
        $incident->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();

        BonvoiceCallEvent::query()->create([
            'call_id' => 'call-p13',
            'leg' => 'call',
            'customer_phone' => '9876543210',
            'source_number' => '9876543210',
            'destination_number' => '9100000001',
            'direction' => 'inbound',
            'status' => 'ANSWERED',
            'call_type' => '1',
            'started_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P13-OUT',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Latest WA',
            'media_status' => 'none',
            'delivery_status' => 'sent',
            'sent_by_user_id' => $agentA->id,
            'created_at' => now()->subMinutes(30),
        ]);

        $resolver = app(CustomerLastInteractedAgentResolver::class);
        $inbox = app(WhatsAppCloudInboxService::class);

        $picked = $resolver->resolve(
            '9876543210',
            'p13@example.com',
            fn (User $user): bool => $inbox->isInboxSupportOwner($user),
        );

        $this->assertNotNull($picked);
        $this->assertSame($agentA->id, $picked->id);
        $this->assertFalse($inbox->isInboxSupportOwner($admin));
    }

    public function test_whatsapp_auto_assign_on_reply_not_on_admin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $agent = $this->supportAgent();
        $order = $this->seedOrderForWa($agent);
        $service = app(WhatsAppCloudInboxService::class);

        $incident = Incident::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($incident);

        $service->assignOnReply($admin, self::WA_ID);
        $incident->refresh();
        $this->assertNull($incident->assigned_to_user_id);

        $service->assignOnReply($agent, self::WA_ID);
        $incident->refresh();
        $this->assertSame($agent->id, (int) $incident->assigned_to_user_id);
    }

    public function test_whatsapp_reply_by_another_agent_transfers_ownership(): void
    {
        $agentA = $this->supportAgent('Agent A', '9100000001');
        $agentB = $this->supportAgent('Agent B', '9100000002');
        $order = $this->seedOrderForWa($agentA);
        $service = app(WhatsAppCloudInboxService::class);

        $incident = Incident::query()->where('order_id', $order->id)->firstOrFail();

        $service->assignOnReply($agentA, self::WA_ID);
        $incident->refresh();
        $this->assertSame($agentA->id, (int) $incident->assigned_to_user_id);

        $service->assignOnReply($agentB, self::WA_ID);
        $incident->refresh();
        $this->assertSame($agentB->id, (int) $incident->assigned_to_user_id);
    }

    public function test_answered_bonvoice_call_assigns_unassigned_whatsapp_owner(): void
    {
        $kanchan = $this->supportAgent('Kanchan', '9100000099');
        $order = $this->seedOrderForWa($kanchan);

        $incident = Incident::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertNull($incident->assigned_to_user_id);

        $call = BonvoiceCallEvent::query()->create([
            'call_id' => 'call-p13-assign',
            'leg' => 'call',
            'customer_phone' => '9876543210',
            'source_number' => '9876543210',
            'destination_number' => '9100000099',
            'direction' => 'inbound',
            'status' => 'ANSWERED',
            'call_type' => '1',
            'started_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
            'payload' => ['CallDuration' => '45'],
        ]);

        app(WhatsAppCloudInboxService::class)->assignOnAnsweredBonvoiceCallIfUnassigned($call);

        $incident->refresh();
        $this->assertSame($kanchan->id, (int) $incident->assigned_to_user_id);
    }

    public function test_call_handled_marker_renders_icon_explicit_date_and_duration(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 15:00:00', 'Asia/Kolkata'));

        $kanchan = $this->supportAgent('Kanchan', '9100000099');
        $order = $this->seedOrderForWa($kanchan);

        $incident = Incident::query()->where('order_id', $order->id)->firstOrFail();
        $incident->update(['assigned_to_user_id' => $kanchan->id]);

        BonvoiceCallEvent::query()->create([
            'call_id' => 'call-p13-marker',
            'leg' => 'call',
            'customer_phone' => '9876543210',
            'source_number' => '9876543210',
            'destination_number' => '9100000099',
            'direction' => 'inbound',
            'status' => 'ANSWERED',
            'call_type' => '1',
            'started_at' => Carbon::parse('2026-12-12 13:40:00', 'Asia/Kolkata'),
            'updated_at' => Carbon::parse('2026-12-12 13:40:00', 'Asia/Kolkata'),
            'payload' => ['CallDuration' => '300'],
        ]);

        $markers = app(WhatsAppCloudInboxService::class)->threadMessages(self::WA_ID)['cross_channel_markers'];
        $callMarker = collect($markers)->first(
            static fn (array $marker): bool => str_contains((string) ($marker['label'] ?? ''), 'Call handled'),
        );

        $this->assertIsArray($callMarker);
        $this->assertSame('Call handled by Kanchan · Today, 1:40 PM · 5m', $callMarker['label']);
        $this->assertStringContainsString('bi-telephone-fill', (string) ($callMarker['label_html'] ?? ''));
        $this->assertSame('Call handled by Kanchan · Today, 1:40 PM · 5m', $callMarker['aria_label']);

        Carbon::setTestNow();
    }

    public function test_inbox_pages_hide_redundant_title_row(): void
    {
        $agent = $this->supportAgent();

        $whatsapp = $this->actingAs($agent)->get(route('whatsapp-cloud.inbox'));
        $whatsapp->assertOk();
        $whatsapp->assertSee('<h1 class="visually-hidden">WhatsApp Inbox</h1>', false);
        $whatsapp->assertDontSee('app-navigation-breadcrumb', false);

        $email = $this->actingAs($agent)->get(route('email-inbox.index'));
        $email->assertOk();
        $email->assertSee('<h1 class="visually-hidden">Email Inbox</h1>', false);
        $email->assertDontSee('app-navigation-breadcrumb', false);
    }

    public function test_email_archive_dismisses_from_needs_reply(): void
    {
        $agent = $this->supportAgent();
        $this->createIncomingEmail('thr-p13-archive', 'archive@example.com');

        $this->actingAs($agent)->postJson(route('email-inbox.threads.archive', ['threadId' => 'thr-p13-archive']))
            ->assertOk();

        $state = EmailInboxThreadState::query()->where('thread_id', 'thr-p13-archive')->first();
        $this->assertNotNull($state?->needs_reply_dismissed_at);
    }

    private function supportAgent(string $name = 'Support Agent', ?string $extension = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'bonvoice_extension' => $extension,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function seedInbound(string $waId, string $wamid, string $body, Carbon $at): void
    {
        WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => $at,
        ]);
    }

    private function seedOrderForWa(User $creator): Order
    {
        $order = Order::query()->create([
            'order_id' => 'RD-P13-WA',
            'serial_number' => 'SN-P13-WA',
            'product_name' => 'MFS',
            'device_model' => 'MFS',
            'transaction_id' => 'TX-P13-WA',
            'customer_name' => 'Cust',
            'customer_email' => 'wa-p13@example.com',
            'customer_phone' => '9876543210',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC-P13-WA',
            'category' => 'General',
            'source' => IncidentSource::WhatsApp,
            'title' => 'WA',
            'description' => 'WA',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        $this->seedInbound(self::WA_ID, 'wamid.P13-WA-IN', 'Need case link', now()->subMinutes(15));

        return $order;
    }

    private function createIncomingEmail(string $threadId, string $fromEmail): IncomingEmailMessage
    {
        return IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'channel' => 'support',
            'provider' => 'gmail',
            'provider_message_id' => 'gmail-'.$threadId,
            'thread_id' => $threadId,
            'from_email' => $fromEmail,
            'from_name' => 'Cust',
            'to_emails' => ['support@radiumbox.com'],
            'subject' => 'Help',
            'preview' => 'Help',
            'received_at' => now()->subHour(),
            'attachment_count' => 0,
            'status' => IncomingEmailMessageStatus::Received,
        ]);
    }
}