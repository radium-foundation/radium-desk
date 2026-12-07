<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\CommerceOrder;
use App\Models\ExternalCustomerCommunication;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\AI\AIService;
use App\Services\Customer360\Intelligence\Builders\CaseIntelligenceFactCollector;
use App\Services\Customer360\Intelligence\Builders\CommunicationSummaryBuilder;
use App\Services\IncidentReferenceService;
use App\Services\Timeline\Customer360TimelineService;
use App\Support\Timeline\ExternalCustomerCommunicationPresenter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ExternalCustomerCommunicationTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['spoke_integration.tokens' => ['test-spoke-integration-token']]);
    }

    public function test_customer_360_shows_cross_site_email_and_whatsapp_beside_desk_events_without_duplication(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00', 'Asia/Kolkata'));

        [$order, $incident] = $this->createCase('RB-P42-100');
        $deskSentAt = Carbon::parse('2026-12-07 10:00:00', 'Asia/Kolkata');
        $deskWhatsAppAt = Carbon::parse('2026-12-07 10:05:00', 'Asia/Kolkata');

        OutgoingEmailMessage::query()->create([
            'order_id' => $order->id,
            'incident_id' => $incident->id,
            'mailbox' => 'support@radiumdesk.test',
            'to_email' => 'buyer@example.com',
            'subject' => 'Desk serial follow-up',
            'preview' => 'Please share the device serial.',
            'provider' => 'gmail',
            'status' => OutgoingEmailMessageStatus::Sent,
            'sent_at' => $deskSentAt,
        ]);

        WhatsAppTemplateDispatch::query()->create([
            'incident_id' => $incident->id,
            'order_id' => $order->id,
            'template_key' => 'desk_appointment_reminder',
            'template_name' => 'desk_appointment_reminder',
            'template_display_name' => 'Desk appointment reminder',
            'template_purpose' => 'appointment',
            'trigger_source' => WhatsAppTemplateTriggerSource::Ira,
            'status' => WhatsAppTemplateDispatchStatus::Sent,
            'customer_phone' => '9876543210',
            'dispatched_at' => $deskWhatsAppAt,
        ]);

        $events = [
            $this->event('radiumbox.com', 'email', 'sent', 'order_confirmation', 'Order confirmation', '2026-12-07T11:00:00+05:30'),
            $this->event('radiumbox.com', 'whatsapp', 'failed', 'dispatch_update', 'Dispatch update', '2026-12-07T11:01:00+05:30', 'RadiumBox WhatsApp gateway timeout'),
            $this->event('rdservice.in', 'email', 'failed', 'invoice_sent', 'Invoice sent', '2026-12-07T11:02:00+05:30', 'RD Service IN SMTP rejected'),
            $this->event('rdservice.in', 'whatsapp', 'sent', 'rd_service_confirmation', 'RD service confirmation', '2026-12-07T11:03:00+05:30'),
            $this->event('rdservice.net', 'email', 'sent', 'order_confirmation', 'Order received', '2026-12-07T11:04:00+05:30'),
            $this->event('rdservice.net', 'whatsapp', 'failed', 'dispatch_update', 'Shipment update', '2026-12-07T11:05:00+05:30', 'RD Service NET WhatsApp template missing'),
            $this->event('radiumbox.com', 'email', 'sent', 'order_confirmation', 'Desk serial follow-up', '2026-12-07T10:00:00+05:30', null, 'buyer@example.com', 'desk-email-replay'),
            $this->event('rdservice.in', 'whatsapp', 'sent', 'rd_service_confirmation', 'Desk appointment reminder', '2026-12-07T10:05:00+05:30', null, '9876543210', 'desk-whatsapp-replay'),
            $this->event('rdservice.net', 'email', 'sent', 'order_confirmation', 'Unrelated site email', '2026-12-07T11:06:00+05:30', null, 'other@example.com', 'other-order', 'OTHER-ORDER'),
        ];

        foreach ($events as $event) {
            $this->postJson('/api/integrations/v1/customer-communications', $event, [
                'Authorization' => 'Bearer test-spoke-integration-token',
            ])->assertCreated();
        }

        $visible = app(Customer360TimelineService::class)
            ->operatorVisibleEventsForIncident($incident->fresh(['order']));

        $external = $visible->filter(
            fn ($event): bool => str_starts_with($event->dedupeKey, ExternalCustomerCommunicationPresenter::DEDUPE_PREFIX),
        );

        $this->assertCount(6, $external);
        $this->assertSame(
            1,
            $visible->filter(fn ($event): bool => $event->title === 'Outgoing Email')->count(),
        );
        $this->assertFalse($visible->contains(
            fn ($event): bool => str_contains((string) $event->summary, 'Unrelated site email')
                || str_contains((string) $event->contextLine, 'Email · radiumbox.com — "Desk serial follow-up"'),
        ));

        $viewModel = app(Customer360TimelineService::class)->businessForIncident($incident->fresh(['order']), 0, 50);
        $html = view('customer-360.partials.timeline-section', [
            'viewModel' => $viewModel,
            'businessTimeline' => true,
            'timelineQuery' => null,
            'loadMoreUrl' => null,
            'timelineRefreshUrl' => null,
        ])->render();

        foreach ([
            'Email · radiumbox.com',
            'WhatsApp · radiumbox.com',
            'Email · rdservice.in',
            'WhatsApp · rdservice.in',
            'Email · rdservice.net',
            'WhatsApp · rdservice.net',
            'Order confirmation',
            'Dispatch update',
            'Invoice sent',
            'RD service confirmation',
            'Order received',
            'Shipment update',
            'SENT',
            'FAILED',
            'RadiumBox WhatsApp gateway timeout',
            'RD Service IN SMTP rejected',
            'RD Service NET WhatsApp template missing',
            'IST',
            'Desk serial follow-up',
            'Desk appointment reminder',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }

        $this->assertStringNotContainsString('Email · radiumbox.com — "Desk serial follow-up"', $html);
        $this->assertStringNotContainsString('WhatsApp · rdservice.in — "Desk appointment reminder"', $html);
        $this->assertStringNotContainsString('Unrelated site email', $html);

        $facts = app(CaseIntelligenceFactCollector::class)->collect($incident->fresh(['order']));
        $this->assertNotNull($facts);
        $summary = app(CommunicationSummaryBuilder::class)->build(
            $facts,
            app(AIService::class)->buildBundle($incident, $facts->buildSnapshot, $facts->scopeCache),
        );
        $briefing = implode(' ', $summary->briefingLines);

        foreach ([
            'Email · radiumbox.com',
            'WhatsApp · radiumbox.com',
            'Email · rdservice.in',
            'WhatsApp · rdservice.in',
            'Email · rdservice.net',
            'WhatsApp · rdservice.net',
            'SENT',
            'FAILED',
            'RadiumBox WhatsApp gateway timeout',
            'RD Service IN SMTP rejected',
            'RD Service NET WhatsApp template missing',
            'IST',
            'Desk appointment reminder',
        ] as $needle) {
            $this->assertStringContainsString($needle, $briefing);
        }

        $this->assertSame(1, substr_count($briefing, 'Desk appointment reminder'));
        $this->assertStringNotContainsString('Unrelated site email', $briefing);
        $this->assertStringNotContainsString('Desk serial follow-up', $briefing);
    }

    public function test_timeline_matches_commerce_and_hardware_references_for_the_open_order(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00', 'Asia/Kolkata'));
        [$order, $incident] = $this->createCase('RD-P42-SUPPORT');

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-P42-1',
            'channel' => 'radiumbox_com',
            'source_type' => 'storefront_order',
            'source_id' => 'RB-P42-SOURCE',
            'source_order_id' => 'RB-P42-CHANNEL',
            'idempotency_key' => 'p42-commerce-1',
            'payload_hash' => str_repeat('a', 64),
            'status' => 'received',
            'invoice_eligible' => false,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => 'radiumbox_com',
            'source_type' => 'storefront_order',
            'source_id' => 'RDE-P42-HW',
            'idempotency_key' => 'p42-hw-1',
            'state' => 'ingested',
            'support_order_id' => $order->id,
        ]);

        foreach ([
            $this->event('radiumbox.com', 'email', 'sent', 'order_confirmation', 'Channel order email', '2026-12-07T12:00:00+05:30', null, 'buyer@example.com', 'channel-email', 'RB-P42-CHANNEL'),
            $this->event('rdservice.net', 'whatsapp', 'failed', 'dispatch_update', 'Hardware dispatch', '2026-12-07T12:05:00+05:30', 'Courier API down', '9876543210', 'hardware-wa', 'RDE-P42-HW'),
        ] as $event) {
            $this->postJson('/api/integrations/v1/customer-communications', $event, [
                'Authorization' => 'Bearer test-spoke-integration-token',
            ])->assertCreated();
        }

        $visible = app(Customer360TimelineService::class)
            ->operatorVisibleEventsForIncident($incident->fresh(['order']));
        $summaries = $visible->map(fn ($event): string => (string) $event->summary)->implode("\n");

        $this->assertStringContainsString('Email · radiumbox.com', $summaries);
        $this->assertStringContainsString('Channel order email', $summaries);
        $this->assertStringContainsString('WhatsApp · rdservice.net', $summaries);
        $this->assertStringContainsString('Hardware dispatch', $summaries);
        $this->assertStringContainsString('FAILED (Courier API down)', $summaries);
        $this->assertStringContainsString('IST', $summaries);
        $this->assertSame(2, ExternalCustomerCommunication::query()->count());
    }

    /**
     * @return array{0: Order, 1: Incident}
     */
    private function createCase(string $orderId): array
    {
        $agent = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-P42',
            'product_name' => 'FM220',
            'device_model' => 'FM220',
            'customer_name' => 'P42 Customer',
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
            'title' => 'P42 communication case',
            'description' => 'Cross-site communication visibility.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        return [$order, $incident];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(
        string $sourceSite,
        string $channel,
        string $status,
        string $eventType,
        string $subject,
        string $sentAt,
        ?string $failureReason = null,
        string $recipient = 'buyer@example.com',
        ?string $key = null,
        ?string $orderReference = null,
    ): array {
        return [
            'idempotency_key' => $key ?? $sourceSite.'-'.$channel.'-'.$status.'-'.$eventType,
            'source_site' => $sourceSite,
            'order_reference' => $orderReference ?? 'RB-P42-100',
            'customer_phone' => '9876543210',
            'customer_email' => 'buyer@example.com',
            'channel' => $channel,
            'event_type' => $eventType,
            'subject_or_template' => $subject,
            'recipient' => $recipient,
            'status' => $status,
            'failure_reason' => $failureReason,
            'preview' => $subject.' preview',
            'sent_at' => $sentAt,
            'metadata' => ['source' => $sourceSite],
        ];
    }
}
