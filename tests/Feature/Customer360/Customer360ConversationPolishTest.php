<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\ExternalCustomerCommunication;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\Customer360\Customer360RecentCommunicationService;
use App\Services\IncidentReferenceService;
use App\Services\IncomingEmail\IncomingEmailConversationService;
use App\Support\AppDateFormatter;
use App\Support\Customer360\Customer360ConversationFeedPresenter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class Customer360ConversationPolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_storefront_email_appears_in_recent_conversations_health_and_email_popup(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00:00', 'Asia/Kolkata'));
        [$agent, $order, $incident] = $this->createCase('RDS8165');
        $sentAt = Carbon::parse('2026-12-09 08:09:00', 'Asia/Kolkata');
        $deskAt = Carbon::parse('2026-12-09 07:00:00', 'Asia/Kolkata');

        OutgoingEmailMessage::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'mailbox' => 'support@radiumbox.com',
            'to_email' => 'buyer@example.com',
            'subject' => 'Desk serial follow-up',
            'preview' => 'Please share the device serial.',
            'provider' => 'gmail',
            'status' => OutgoingEmailMessageStatus::Sent,
            'sent_at' => $deskAt,
            'sent_by_user_id' => $agent->id,
        ]);

        ExternalCustomerCommunication::query()->create([
            'idempotency_key' => 'rds8165-desk-replay',
            'source_site' => 'rdservice.in',
            'order_reference' => 'RDS8165',
            'customer_phone' => '9876543210',
            'customer_email' => 'buyer@example.com',
            'channel' => 'email',
            'event_type' => 'order_confirmation',
            'subject_or_template' => 'Desk serial follow-up',
            'recipient' => 'buyer@example.com',
            'status' => 'sent',
            'preview' => 'Duplicate of the Desk email',
            'sent_at' => $deskAt,
        ]);

        ExternalCustomerCommunication::query()->create([
            'idempotency_key' => 'rds8165-order-confirmation',
            'source_site' => 'rdservice.in',
            'order_reference' => 'RDS8165',
            'customer_phone' => '9876543210',
            'customer_email' => 'buyer@example.com',
            'channel' => 'email',
            'event_type' => 'order_confirmation',
            'subject_or_template' => 'Order Confirmation',
            'recipient' => 'buyer@example.com',
            'status' => 'sent',
            'preview' => 'Your order RDS8165 is confirmed.',
            'sent_at' => $sentAt,
        ]);

        $history = app(Customer360RecentCommunicationService::class)->includingExternalForOrder(
            $order,
            app(Customer360RecentCommunicationService::class)->forCustomerPhone($order->customer_phone),
        );
        $this->assertSame('sent', $history['email']['status']);
        $this->assertSame(
            AppDateFormatter::format($sentAt, Customer360RecentCommunicationService::LAST_SENT_DISPLAY_FORMAT),
            $history['email']['last_sent_label'],
        );

        $feed = app(Customer360ConversationFeedPresenter::class)->forIncident($incident->fresh(['order']), $agent);
        $deskRows = collect($feed['entries'])->filter(
            fn (array $entry): bool => str_contains((string) ($entry['preview'] ?? ''), 'Desk serial follow-up')
                || str_contains((string) ($entry['purpose'] ?? ''), 'Desk serial follow-up'),
        );
        $storefront = collect($feed['entries'])->first(
            fn (array $entry): bool => ($entry['purpose'] ?? null) === 'Order Confirmation',
        );

        $orderConfirmationRows = collect($feed['entries'])->filter(
            fn (array $entry): bool => ($entry['channel'] ?? null) === 'Email'
                && (
                    ($entry['purpose'] ?? null) === 'Order Confirmation'
                    || str_contains((string) ($entry['preview'] ?? ''), 'Order Confirmation')
                ),
        );

        $this->assertCount(1, $deskRows);
        $this->assertCount(1, $orderConfirmationRows);
        $this->assertNotNull($storefront);
        $this->assertSame('rdservice.in', $storefront['source']);
        $this->assertSame('sent', $storefront['status']);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $feedStart = strpos($html, 'data-c360-stitch-card="conversations"');
        $this->assertNotFalse($feedStart);
        $feedEnd = strpos($html, 'data-c360-stitch-card=', $feedStart + 40);
        $feedHtml = $feedEnd === false ? substr($html, $feedStart) : substr($html, $feedStart, $feedEnd - $feedStart);

        $this->assertStringContainsString('Order Confirmation', $feedHtml);
        $this->assertStringContainsString('rdservice.in', $feedHtml);
        $this->assertStringContainsString('Sent', $feedHtml);
        $this->assertStringContainsString('08:09 AM', $feedHtml);
        $this->assertStringContainsString('data-c360-feed-comm', $feedHtml);
        $this->assertStringContainsString('data-c360-feed-status="email"', $feedHtml);
        $this->assertStringNotContainsString('data-c360-feed-status="whatsapp"', $feedHtml);
        $this->assertDoesNotMatchRegularExpression('/<details class="c360-feed-comm"[^>]*\bopen\b/', $feedHtml);
        $this->assertStringNotContainsString('Never sent', $feedHtml);
        $this->assertStringNotContainsString('No WhatsApp, email, or notes yet.', $feedHtml);
        $this->assertStringNotContainsString('No conversations yet.', $feedHtml);
        $this->assertStringContainsString('Recipient', $feedHtml);

        $thread = app(IncomingEmailConversationService::class)->threadForIncident($incident->fresh(['order']), $agent);
        $automated = collect($thread['messages'])->where('direction', 'automated')->values();
        $this->assertCount(1, $automated);
        $this->assertSame('Order Confirmation', $automated[0]['subject']);
        $this->assertSame('Automated · rdservice.in', $automated[0]['source_label']);

        $timeline = (string) $this->actingAs($agent)
            ->getJson(route('dashboard.service-cases.customer-360.timeline', $incident).'?tab=1&offset=0')
            ->assertOk()
            ->json('html');

        $this->assertStringContainsString('data-timeline-raw-details', $timeline);
        $this->assertStringContainsString('Order Confirmation', $timeline);
        $this->assertStringContainsString('aria-label="Search timeline"', $timeline);
        $this->assertStringContainsString('bi-search', $timeline);
        $this->assertMatchesRegularExpression('/id="c360-timeline-search"[^>]*hidden/', $timeline);
        $this->assertStringNotContainsString('data-c360-comm-collapse', $timeline);
        $this->assertDoesNotMatchRegularExpression('/<details class="c360-timeline-line__details[^"]*"[^>]*\bopen\b/', $timeline);
    }

    public function test_empty_recent_conversations_use_one_muted_line(): void
    {
        $html = view('customer-360.partials.conversation-feed', [
            'conversationFeed' => ['entries' => [], 'preview_limit' => 4],
            'healthCard' => [
                'last_whatsapp' => ['status' => 'not_sent'],
                'last_email' => ['status' => 'not_sent'],
            ],
        ])->render();

        $this->assertStringContainsString('No conversations yet.', $html);
        $this->assertStringContainsString('data-c360-feed-empty', $html);
        $this->assertStringNotContainsString('Never sent', $html);
        $this->assertStringNotContainsString('No WhatsApp, email, or notes yet.', $html);
        $this->assertStringNotContainsString('data-c360-feed-status', $html);
    }

    public function test_active_channel_status_hides_never_sent_and_whatsapp_popup_omits_empty_metadata(): void
    {
        $html = view('customer-360.partials.conversation-feed', [
            'conversationFeed' => ['entries' => [], 'preview_limit' => 4],
            'healthCard' => [
                'last_whatsapp' => ['status' => 'not_sent'],
                'last_email' => ['status' => 'sent', 'last_sent_label' => '09 Dec, 08:09 AM'],
            ],
        ])->render();

        $this->assertStringContainsString('data-c360-feed-status="email"', $html);
        $this->assertStringContainsString('09 Dec, 08:09 AM', $html);
        $this->assertStringNotContainsString('data-c360-feed-status="whatsapp"', $html);
        $this->assertStringNotContainsString('Never sent', $html);
        $this->assertStringNotContainsString('No conversations yet.', $html);

        $panel = view('customer-360.partials.whatsapp-channel-panel')->render();
        $this->assertStringContainsString('data-c360-whatsapp-meta-activity', $panel);
        $this->assertStringContainsString('Customer', $panel);
        $this->assertStringContainsString('Owner', $panel);
        $this->assertDoesNotMatchRegularExpression(
            '/data-c360-whatsapp-meta-activity(?![^>]*hidden)/',
            $panel,
        );
        $this->assertStringNotContainsString('source of truth', $panel);
        $this->assertStringNotContainsString('WhatsApp conversations continue in Interakt', $panel);
    }

    public function test_recent_conversation_rows_keep_the_icon_and_drop_the_channel_prefix(): void
    {
        $html = view('customer-360.partials.conversation-feed', [
            'conversationFeed' => [
                'entries' => [
                    [
                        'channel' => 'Email',
                        'purpose' => 'Invoice attached',
                        'preview' => 'Invoice attached',
                        'time_short' => '12:01 PM',
                        'status' => 'delivered',
                        'attribution' => null,
                    ],
                    [
                        'channel' => 'Note',
                        'preview' => 'Called the customer back',
                        'time_short' => '11:40 AM',
                        'attribution' => 'Gaurav',
                    ],
                    [
                        'channel' => 'WhatsApp',
                        'purpose' => 'Driver Installation Guide Sent',
                        'preview' => 'Driver Installation Guide Sent',
                        'time_short' => '12:00 PM',
                        'status' => 'sent',
                        'attribution' => null,
                    ],
                ],
                'preview_limit' => 4,
            ],
            'healthCard' => [
                'last_whatsapp' => ['status' => 'not_sent'],
                'last_email' => ['status' => 'not_sent'],
            ],
        ])->render();

        $this->assertStringNotContainsString('Email ·', $html);
        $this->assertStringNotContainsString('Note ·', $html);
        $this->assertStringNotContainsString('WhatsApp ·', $html);
        $this->assertStringContainsString('aria-label="Email"', $html);
        $this->assertStringContainsString('title="Email"', $html);
        $this->assertStringContainsString('aria-label="Note"', $html);
        $this->assertStringContainsString('aria-label="WhatsApp"', $html);
        $this->assertStringContainsString('Invoice attached', $html);
        $this->assertStringContainsString('Delivered', $html);
        $this->assertStringContainsString('Driver Installation Guide Sent', $html);
        $this->assertStringContainsString('Called the customer back', $html);
    }

    public function test_recent_whatsapp_template_send_appears_beside_emails_and_notes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:05:00', 'Asia/Kolkata'));
        [$agent, $order, $incident] = $this->createCase('RDS-WA-GUIDE');

        WhatsAppTemplateDispatch::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'template_key' => 'driver_installation_guide',
            'template_name' => 'driver_installation_guide',
            'template_display_name' => 'Driver Installation Guide Sent',
            'template_purpose' => 'Driver installation',
            'trigger_source' => WhatsAppTemplateTriggerSource::Manual,
            'status' => WhatsAppTemplateDispatchStatus::Sent,
            'customer_phone' => '9876543210',
            'dispatched_at' => Carbon::parse('2026-12-16 12:00:00', 'Asia/Kolkata'),
        ]);

        $feed = app(Customer360ConversationFeedPresenter::class)->forIncident($incident->fresh(['order']), $agent);
        $whatsapp = collect($feed['entries'])->first(
            fn (array $entry): bool => ($entry['channel'] ?? '') === 'WhatsApp'
                && str_contains((string) ($entry['preview'] ?? ''), 'Driver Installation Guide Sent'),
        );

        $this->assertNotNull($whatsapp);
        $this->assertSame('sent', $whatsapp['status']);
        $this->assertSame('12:00 PM', $whatsapp['time_short']);

        $html = view('customer-360.partials.conversation-feed', [
            'conversationFeed' => $feed,
            'healthCard' => [
                'last_whatsapp' => [
                    'status' => 'sent',
                    'last_sent_label' => '16 Dec, 12:00 PM',
                ],
                'last_email' => ['status' => 'not_sent'],
            ],
        ])->render();

        $this->assertStringContainsString('data-c360-feed-status="whatsapp"', $html);
        $this->assertStringContainsString('16 Dec, 12:00 PM', $html);
        $this->assertStringContainsString('Driver Installation Guide Sent', $html);
        $this->assertStringContainsString('aria-label="WhatsApp"', $html);
        $this->assertStringNotContainsString('WhatsApp · Driver Installation Guide Sent', $html);
    }

    /**
     * @return array{0: User, 1: Order, 2: Incident}
     */
    private function createCase(string $orderId): array
    {
        $agent = User::factory()->create(['name' => 'Gaurav Kumar', 'first_name' => 'Gaurav']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'FM220',
            'device_model' => 'FM220',
            'customer_name' => 'Storefront Customer',
            'customer_phone' => '9876543210',
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Storefront communication case',
            'description' => 'Storefront communication case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        return [$agent, $order, $incident];
    }
}
