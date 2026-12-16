<?php

namespace Tests\Feature\Customer360;

use App\Data\Timeline\BusinessTimelineDayGroup;
use App\Data\Timeline\BusinessTimelineItem;
use App\Data\Timeline\BusinessTimelineViewModel;
use App\Data\TimelineActor;
use App\Data\TimelineDayGroup;
use App\Data\TimelineEvent;
use App\Data\TimelineViewModel;
use App\Enums\BusinessMilestoneType;
use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\RefundStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\TimelineDayBucket;
use App\Enums\TimelineEventType;
use App\Models\AuditLog;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\RefundRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\HardwareFulfilment\DeliveredHardwareIncidentAutoCloseService;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\IncidentReferenceService;
use App\Services\Shipping\Data\ParsedShipmentTrackFields;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\ShipmentProviderTrackPersister;
use App\Support\AppDateFormatter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveredHardwarePostDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->seed(RolePermissionSeeder::class);
        config(['mail.enabled' => true]);
    }

    public function test_delivered_shipment_hides_pre_delivery_actions_and_keeps_review_plus_overflow(): void
    {
        [$operator, $delivered] = $this->pageFixture('RBP-DEL-01', ShiprocketTrackNormalized::Delivered);
        [$sameOperator, $transit] = $this->pageFixture('RBP-TRN-01', ShiprocketTrackNormalized::InTransit, $operator);

        $deliveredHtml = $this->actingAs($operator)
            ->get(route('dashboard.service-cases.customer-360', $delivered))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('aria-label="Refresh tracking"', $deliveredHtml);
        $this->assertStringNotContainsString('aria-label="Email tracking update"', $deliveredHtml);
        $this->assertStringNotContainsString('aria-label="WhatsApp tracking update"', $deliveredHtml);
        $this->assertStringNotContainsString('aria-label="Copy tracking update"', $deliveredHtml);
        $this->assertStringNotContainsString('btn btn-sm btn-outline-secondary c360-compact-action c360-shipment-action"', $deliveredHtml);
        $this->assertStringContainsString('data-c360-send-review', $deliveredHtml);
        $this->assertStringContainsString('aria-label="More shipment actions"', $deliveredHtml);
        $this->assertStringContainsString('data-c360-shipment-overflow', $deliveredHtml);
        $this->assertStringContainsString('>Fulfilment<', $deliveredHtml);
        $this->assertStringContainsString('id="c360-hardware-label-download"', $deliveredHtml);
        $this->assertStringContainsString('id="c360-hardware-manifest-download"', $deliveredHtml);
        $this->assertStringContainsString('>Track package<', $deliveredHtml);
        $this->assertStringContainsString('data-c360-timeline-collapse', $deliveredHtml);
        $this->assertStringContainsString('▾', $deliveredHtml);
        $this->assertMatchesRegularExpression('/>\s*Timeline\s*</', $deliveredHtml);

        $transitHtml = $this->actingAs($sameOperator)
            ->get(route('dashboard.service-cases.customer-360', $transit))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('aria-label="Refresh tracking"', $transitHtml);
        $this->assertStringContainsString('aria-label="Email tracking update"', $transitHtml);
        $this->assertStringContainsString('aria-label="WhatsApp tracking update"', $transitHtml);
        $this->assertStringContainsString('aria-label="Open Fulfilment"', $transitHtml);
        $this->assertStringContainsString('id="c360-hardware-label-download"', $transitHtml);
        $this->assertStringContainsString('id="c360-hardware-manifest-download"', $transitHtml);
        $this->assertStringContainsString('data-c360-send-review', $transitHtml);
        $this->assertStringNotContainsString('aria-label="More shipment actions"', $transitHtml);
    }

    public function test_persisting_delivered_closes_eligible_case_and_skips_open_refund_and_pending_rd(): void
    {
        [$shipment, $incident] = $this->linkedShipment('RBP-CLOSE-01');

        $this->persistDelivered($shipment, 'Delivered');

        $incident->refresh();
        $this->assertSame(IncidentStatus::Closed, $incident->status);

        $audit = AuditLog::query()
            ->where('event', DeliveredHardwareIncidentAutoCloseService::AUDIT_EVENT)
            ->where('auditable_id', $incident->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($shipment->id, $audit->new_values['shipment_id'] ?? null);
        $this->assertSame($incident->order_id, $audit->new_values['order_id'] ?? null);
        $this->assertSame('77190070001', $audit->new_values['awb'] ?? null);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertSame(0, OutgoingEmailMessage::query()->count());
        $this->assertSame(0, WhatsAppTemplateDispatch::query()->count());

        [$refundShipment, $refundIncident, $refundOrder] = $this->linkedShipment('RBP-REFUND-01', awb: '77190070002');
        RefundRequest::query()->create([
            'order_id' => $refundOrder->id,
            'incident_id' => $refundIncident->id,
            'reference_no' => 'REF-DEL-0001',
            'amount' => 1000,
            'reason' => 'Open refund blocks delivery auto-close',
            'status' => RefundStatus::Pending,
            'requested_by' => $refundOrder->created_by,
        ]);

        $this->persistDelivered($refundShipment, 'Delivered');
        $this->assertSame(IncidentStatus::Open, $refundIncident->fresh()->status);
        $this->assertSame(
            0,
            AuditLog::query()
                ->where('event', DeliveredHardwareIncidentAutoCloseService::AUDIT_EVENT)
                ->where('auditable_id', $refundIncident->id)
                ->count(),
        );

        [$rdShipment, $rdIncident] = $this->linkedShipment('RBP-RD-01', awb: '77190070003', bundledRd: true);
        $this->persistDelivered($rdShipment, 'Delivered');
        $this->assertSame(IncidentStatus::Open, $rdIncident->fresh()->status);

        [$rtoShipment, $rtoIncident] = $this->linkedShipment('RBP-RTO-01', awb: '77190070004');
        $this->persistDelivered($rtoShipment, 'RTO in transit');
        $this->assertSame(IncidentStatus::Open, $rtoIncident->fresh()->status);
    }

    public function test_close_command_dry_run_lists_cases_and_apply_closes_them(): void
    {
        [$shipment, $incident] = $this->linkedShipment('RBP-BACKFILL-01', awb: '77190070005');
        $shipment->forceFill([
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'provider_track_status' => 'Delivered',
            'provider_tracked_at' => now(),
            'provider_delivered_at' => now(),
            'last_scan_activity' => 'Delivered',
        ])->save();

        $reference = '#'.$incident->display_reference;

        $this->artisan('desk:close-delivered-hardware-cases')
            ->assertSuccessful()
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain($reference);

        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);

        $this->artisan('desk:close-delivered-hardware-cases', ['--apply' => true])
            ->assertSuccessful()
            ->expectsOutputToContain($reference)
            ->expectsOutputToContain('Closed 1 service case(s).');

        $this->assertSame(IncidentStatus::Closed, $incident->fresh()->status);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_timeline_renders_compact_single_line_rows_and_collapsible_header(): void
    {
        $occurredAt = Carbon::parse('2026-12-05 10:00:00', AppDateFormatter::timezone());
        $business = $this->businessTimeline($occurredAt);
        $panel = view('components.c360.activity-panel', [
            'viewModel' => $business,
            'heading' => 'Timeline',
            'showHeading' => true,
            'compactLines' => true,
            'collapsible' => true,
            'businessTimeline' => true,
            'showFilters' => true,
            'emptyMessage' => 'No customer activity recorded yet.',
        ])->render();

        $this->assertStringContainsString('data-c360-timeline-collapse', $panel);
        $this->assertStringContainsString('▾', $panel);
        $this->assertStringContainsString('6 events', $panel);
        $this->assertStringContainsString('c360-timeline-line__row', $panel);
        $this->assertStringContainsString('c360-timeline-line__date', $panel);
        $this->assertStringContainsString('05 Dec', $panel);
        $this->assertStringContainsString('— 2528I069611', $panel);
        $this->assertStringContainsString('— ₹2,998.00 · UPI', $panel);
        $this->assertStringContainsString('c360-raw-control', $panel);
        $this->assertStringContainsString('>Details<', $panel);
        $this->assertStringNotContainsString('>Raw<', $panel);
        $this->assertStringContainsString('Show all', $panel);
        $this->assertStringContainsString('c360-timeline-line--overflow', $panel);
        $this->assertStringContainsString('Messages &amp; Calls', $panel);

        $classic = view('components.timeline-renderer', [
            'viewModel' => $this->classicTimeline($occurredAt),
            'heading' => 'Timeline',
            'compact' => true,
            'showFilters' => true,
            'showLoadMore' => false,
        ])->render();

        $this->assertStringContainsString('data-c360-timeline-collapse', $classic);
        $this->assertStringContainsString('c360-timeline-line__row', $classic);
        $this->assertStringContainsString('05 Dec', $classic);
        $this->assertStringContainsString('>Details<', $classic);
        $this->assertStringNotContainsString('>Raw<', $classic);
        $this->assertStringContainsString('Show all', $classic);

        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString('font-size: 0.78rem', $css);
        $this->assertStringContainsString('padding: 3px 0', $css);
        $this->assertStringContainsString('border-bottom: 1px solid #f1f5f9', $css);
        $this->assertStringContainsString('min-width: 46px', $css);
        $this->assertStringContainsString('font-size: 11.5px', $css);
        $this->assertStringContainsString('padding: 2px 9px', $css);
    }

    private function persistDelivered(Shipment $shipment, string $scan): void
    {
        $deliveredAt = Carbon::parse('2026-12-11 15:00:00');
        app(ShipmentProviderTrackPersister::class)->persist($shipment, new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'delivered',
            awb: (string) $shipment->awb,
            parsedFields: new ParsedShipmentTrackFields(
                lastScanActivity: $scan,
                lastScanAt: $deliveredAt,
                providerDeliveredAt: $deliveredAt,
            ),
        ), [
            'provider_track_status' => $scan,
            'normalized' => ShiprocketTrackNormalized::Delivered,
        ]);
    }

    /**
     * @return array{0: Shipment, 1: Incident, 2: Order}
     */
    private function linkedShipment(string $orderCode, string $awb = '77190070001', bool $bundledRd = false): array
    {
        $operator = User::factory()->create(['is_active' => true]);

        $order = Order::query()->create([
            'order_id' => $orderCode,
            'product_name' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456700',
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $operator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware delivery '.$orderCode,
            'description' => 'Hardware delivery case.',
            'status' => IncidentStatus::Open,
            'created_by' => $operator->id,
            'updated_by' => $operator->id,
            'assigned_to_user_id' => $operator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderCode,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $order->order_id,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:'.$orderCode,
            'payload_hash' => hash('sha256', $orderCode),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        if ($bundledRd) {
            CommerceOrderItem::query()->create([
                'commerce_order_id' => $commerce->id,
                'line_no' => 1,
                'sku' => 'MFS110',
                'shipping_line_kind' => HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND,
                'requires_shipping' => true,
                'rdserviceid' => 42,
                'description' => 'Scanner with bundled RD',
                'qty' => 1,
                'unit_price' => 2998,
                'gst_percentage' => 18,
                'taxable_value' => 2540.68,
                'tax_total' => 457.32,
                'line_total' => 2998,
            ]);
        }

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $order->order_id,
            'commerce_order_id' => $commerce->id,
            'support_order_id' => $order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'ingested_at' => now(),
        ]);

        $shipment = Shipment::query()->create([
            'shipment_no' => 'HW-'.$awb,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'ext-'.$awb,
            'external_shipment_id' => 'shp-'.$awb,
            'awb' => $awb,
            'idempotency_key' => 'hw:auto:'.$awb,
            'correlation_id' => (string) Str::uuid(),
        ]);

        return [$shipment, $incident, $order];
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function pageFixture(string $orderCode, ShiprocketTrackNormalized $normalized, ?User $operator = null): array
    {
        $operator ??= User::factory()->create(['is_active' => true, 'name' => 'Hardware Ops']);
        if (! $operator->hasRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM)) {
            $operator->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        }

        $order = Order::query()->create([
            'order_id' => $orderCode,
            'product_name' => 'MFS 110 L1',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '919123456700',
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $operator->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Shipment card '.$orderCode,
            'description' => 'Shipment card.',
            'status' => IncidentStatus::Open,
            'created_by' => $operator->id,
            'updated_by' => $operator->id,
            'assigned_to_user_id' => $operator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderCode,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $order->order_id,
            'support_order_id' => $order->id,
            'idempotency_key' => 'statutory:test:'.$orderCode,
            'payload_hash' => hash('sha256', $orderCode),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $order->order_id,
            'commerce_order_id' => $commerce->id,
            'support_order_id' => $order->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'ingested_at' => now(),
        ]);

        $shipment = Shipment::query()->create([
            'shipment_no' => 'HW-'.$orderCode,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'ext-'.$orderCode,
            'external_shipment_id' => 'shp-'.$orderCode,
            'awb' => '7719'.substr(md5($orderCode), 0, 6),
            'label_url' => 'https://courier.example/labels/'.$orderCode.'.pdf',
            'manifest_url' => 'https://courier.example/manifests/'.$orderCode.'.pdf',
            'provider_track_normalized' => $normalized->value,
            'provider_track_status' => $normalized->dashboardStatusLabel(),
            'last_scan_activity' => $normalized->dashboardStatusLabel(),
            'provider_tracked_at' => now(),
            'idempotency_key' => 'hw:page:'.$orderCode,
            'correlation_id' => (string) Str::uuid(),
        ]);

        $fulfilment->forceFill([
            'shipment_id' => $shipment->id,
            'awb' => $shipment->awb,
        ])->save();

        return [$operator, $incident];
    }

    private function businessTimeline(Carbon $occurredAt): BusinessTimelineViewModel
    {
        $items = new Collection;
        foreach ([
            ['Shipment dispatched', '2528I069611'],
            ['Payment received', '₹2,998.00 · UPI'],
            ['Serial assigned', 'SN-1001'],
            ['Invoice issued', 'INV-1001'],
            ['Pickup queued', 'Blue Dart'],
            ['Out for delivery', 'Local hub'],
        ] as $index => [$title, $summary]) {
            $event = new TimelineEvent(
                type: TimelineEventType::AuditEvent,
                occurredAt: $occurredAt,
                title: $title,
                actor: new TimelineActor(displayName: 'System'),
                dedupeKey: 'audit:test:'.$index,
                summary: $summary,
            );
            $items->push(new BusinessTimelineItem(
                id: 'm:'.$index,
                type: BusinessMilestoneType::SystemUpdate,
                occurredAt: $occurredAt,
                title: $title,
                summary: $summary,
                rawCount: 1,
                rawEvents: [$event],
                searchText: [$title, $summary],
                filterTags: ['system'],
            ));
        }

        return new BusinessTimelineViewModel(
            groups: new Collection([
                new BusinessTimelineDayGroup(TimelineDayBucket::Today, $items),
            ]),
            totalCount: $items->count(),
            rawEventCount: $items->count(),
            loadedCount: $items->count(),
            offset: 0,
            limit: 50,
            hasMore: false,
        );
    }

    private function classicTimeline(Carbon $occurredAt): TimelineViewModel
    {
        $events = new Collection;
        foreach (range(1, 6) as $index) {
            $events->push(new TimelineEvent(
                type: TimelineEventType::Payment,
                occurredAt: $occurredAt,
                title: 'Payment '.$index,
                actor: new TimelineActor(displayName: 'System'),
                dedupeKey: 'payment:test:'.$index,
                summary: '₹2,998.00 · UPI',
            ));
        }

        return new TimelineViewModel(
            groups: new Collection([
                new TimelineDayGroup(TimelineDayBucket::Today, $events),
            ]),
            totalCount: $events->count(),
            loadedCount: $events->count(),
            offset: 0,
            limit: 50,
            hasMore: false,
        );
    }
}
