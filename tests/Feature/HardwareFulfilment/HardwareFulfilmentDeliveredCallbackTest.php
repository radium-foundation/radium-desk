<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Contracts\HardwareFulfilment\BoxFulfilmentCallbackGateway;
use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\OutboxEventStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\OutboxEvent;
use App\Models\Shipment;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentCallbackRequest;
use App\Services\HardwareFulfilment\HardwareFulfilmentCallbackOutboxWriter;
use App\Services\HardwareFulfilment\HardwareFulfilmentCallbackPayload;
use App\Services\HardwareFulfilment\HttpBoxFulfilmentCallbackGateway;
use App\Services\HardwareFulfilment\NullBoxFulfilmentCallbackGateway;
use App\Services\Outbox\OutboxProcessorService;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\ShipmentProviderTrackPersister;
use App\Services\Shipping\ShipmentProviderTrackRefreshService;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use App\Services\Shipping\ShiprocketTrackPayloadParser;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Shipping\Support\FakeShiprocketGateway;
use Tests\TestCase;

class HardwareFulfilmentDeliveredCallbackTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://radiumbox.test/api/desk/fulfilment-status';

    private const SECRET = 'test-desk-callback-secret';

    public function test_delivery_uses_shiprocket_row_timestamp_and_keeps_the_first_value(): void
    {
        $shipment = $this->shipment('RBP9101');
        $stale = $shipment->fresh();

        $this->persist($shipment, $this->deliveredTrack('2026-12-20 14:05:00'));
        $this->assertSame('2026-12-20 14:05:00', $shipment->fresh()->provider_delivered_at?->toDateTimeString());

        $this->persist($shipment->fresh(), $this->deliveredTrack('2026-12-22 09:00:00'));
        $this->persist($stale, $this->deliveredTrack('2026-12-23 09:00:00'));
        $this->persist($shipment->fresh(), $this->deliveredTrack(null));

        $this->assertSame('2026-12-20 14:05:00', $shipment->fresh()->provider_delivered_at?->toDateTimeString());
        $this->assertSame(1, $this->deliveredOutbox()->count());
    }

    public function test_delivery_without_courier_timestamp_falls_back_to_now(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 17:30:00'));
        $shipment = $this->shipment('RBP9102');

        $this->persist($shipment, new ShiprocketTrackResult(provider: 'shiprocket', status: 'Delivered'));
        $this->travel(2)->hours();
        $this->persist($shipment->fresh(), $this->deliveredTrack('0000-00-00 00:00:00'));

        $this->assertSame('2026-12-29 17:30:00', $shipment->fresh()->provider_delivered_at?->toDateTimeString());

        $placeholder = $this->shipment('RBP9103');
        $this->persist($placeholder, $this->deliveredTrack('0000-00-00 00:00:00'));
        $this->assertSame('2026-12-29 19:30:00', $placeholder->fresh()->provider_delivered_at?->toDateTimeString());
    }

    public function test_in_transit_track_records_no_delivery(): void
    {
        $shipment = $this->shipment('RBP9104');
        $this->persist($shipment, $this->track('In Transit', null));

        $this->assertNull($shipment->fresh()->provider_delivered_at);
        $this->assertSame(0, $this->deliveredOutbox()->count());
    }

    public function test_refresh_enqueues_one_delivered_callback_matching_the_storefront_contract(): void
    {
        $shipment = $this->shipment('RBP9105');
        $fulfilment = $shipment->hardwareFulfilment;
        $writer = app(HardwareFulfilmentCallbackOutboxWriter::class);
        $earlier = $writer->enqueue($fulfilment, $this->workflowEvent($fulfilment, HardwareFulfilmentState::AwbAssigned));

        $gateway = new FakeShiprocketGateway;
        $gateway->trackByAwbQueue = [$this->deliveredTrack('2026-12-20 14:05:00')];
        $this->app->instance(ShiprocketGateway::class, $gateway);
        $refresh = app(ShipmentProviderTrackRefreshService::class);

        $this->assertSame(ShipmentProviderTrackRefreshService::RESULT_UPDATED, $refresh->refresh($shipment, false));
        $this->assertSame(ShipmentProviderTrackRefreshService::RESULT_SKIPPED_TERMINAL, $refresh->refresh($shipment->fresh(), false));

        $event = $this->deliveredOutbox()->sole();
        $this->assertSame(HardwareFulfilmentCallbackOutboxWriter::EVENT_TYPE, $event->event_type);
        $this->assertSame('hardware:box-callback:'.$fulfilment->id.':delivered:'.$shipment->id, $event->idempotency_key);
        $this->assertSame(OutboxEventStatus::Pending, $event->status);

        $payload = $event->payload;
        $this->assertSame('v1', $payload['contract_version']);
        $this->assertSame('radiumbox_com', $payload['channel']);
        $this->assertSame('commerce_order', $payload['source_type']);
        $this->assertSame('RBP9105', $payload['source_id']);
        $this->assertSame('statutory:radiumbox_com:commerce_order:RBP9105', $payload['identity']);
        $this->assertSame('delivered', $payload['state']);
        $this->assertSame('hardware.fulfilment.delivered', $payload['event_type']);
        $this->assertSame((string) $shipment->awb, $payload['shipment']['awb']);
        $this->assertSame((string) $shipment->external_shipment_id, $payload['shipment']['provider_shipment_id']);
        $this->assertTrue(Str::isUuid($payload['event_id']));
        $this->assertTrue(Carbon::parse($payload['occurred_at'])->equalTo(Carbon::parse('2026-12-20 14:05:00')));

        $laterSynced = $this->workflowEvent($fulfilment, HardwareFulfilmentState::Synced);
        $this->assertGreaterThan($earlier->payload['sequence'], $payload['sequence']);
        $this->assertGreaterThan($laterSynced->id, $payload['sequence']);

        $this->assertSame(HardwareFulfilmentState::AwbAssigned, $fulfilment->fresh()->state);
        $this->assertSame($event->id, $writer->enqueueDelivered($shipment->fresh())?->id);
        $this->assertSame(1, $this->deliveredOutbox()->count());
    }

    public function test_completed_callbacks_and_historical_deliveries_are_not_replayed(): void
    {
        $shipment = $this->shipment('RBP9106');
        $this->persist($shipment, $this->deliveredTrack('2026-12-20 14:05:00'));
        $event = $this->deliveredOutbox()->sole();
        $event->update(['status' => OutboxEventStatus::Completed, 'attempts' => 1]);

        $shipment->fresh()->forceFill(['provider_track_normalized' => 'in_transit'])->save();
        $this->persist($shipment->fresh(), $this->deliveredTrack('2026-12-21 10:00:00'));

        $again = $this->deliveredOutbox()->sole();
        $this->assertSame(OutboxEventStatus::Completed, $again->status);
        $this->assertSame($event->payload, $again->payload);

        $historical = $this->shipment('RBP9107');
        $historical->forceFill(['provider_track_normalized' => 'delivered'])->save();
        $this->persist($historical->fresh(), $this->deliveredTrack('2026-12-01 10:00:00'));

        $this->assertSame(1, $this->deliveredOutbox()->count());
    }

    public function test_ineligible_fulfilments_do_not_enqueue(): void
    {
        $cases = [
            $this->shipment('RIN9108', StatutoryInvoiceChannel::RdServiceIn),
            $this->shipment('RBP9109', state: HardwareFulfilmentState::CancelledPreShipment),
            $this->shipment('RDE318438'),
        ];
        $noProviderId = $this->shipment('RBP9110');
        $noProviderId->forceFill(['external_shipment_id' => null])->save();
        $cases[] = $noProviderId;

        foreach ($cases as $shipment) {
            $this->persist($shipment, $this->deliveredTrack('2026-12-20 14:05:00'));
            $this->assertNotNull($shipment->fresh()->provider_delivered_at);
        }

        $this->assertSame(0, $this->deliveredOutbox()->count());
    }

    public function test_http_gateway_is_bound_only_when_fully_configured(): void
    {
        $this->assertInstanceOf(NullBoxFulfilmentCallbackGateway::class, app(BoxFulfilmentCallbackGateway::class));

        foreach (['enabled' => false, 'url' => '', 'secret' => ' '] as $key => $missing) {
            $this->enableCallbacks();
            config(['hardware_fulfilment.callback.'.$key => $missing]);
            $this->assertInstanceOf(NullBoxFulfilmentCallbackGateway::class, app(BoxFulfilmentCallbackGateway::class));
        }

        $this->enableCallbacks();
        $this->assertInstanceOf(HttpBoxFulfilmentCallbackGateway::class, app(BoxFulfilmentCallbackGateway::class));
    }

    public function test_outbox_posts_signed_delivered_callback_over_http(): void
    {
        $this->enableCallbacks();
        Http::fake([self::URL => Http::response(['status' => 'ok', 'duplicate' => false])]);
        $this->persist($this->shipment('RBP9111'), $this->deliveredTrack('2026-12-20 14:05:00'));

        $this->drain();

        $event = $this->deliveredOutbox()->sole();
        $this->assertSame(OutboxEventStatus::Completed, $event->status);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($event): bool {
            $timestamp = $request->header('X-Desk-Timestamp')[0] ?? '';

            return $request->method() === 'POST'
                && $request->url() === self::URL
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('X-Desk-Channel', 'radiumbox_com')
                && ctype_digit($timestamp)
                && abs(time() - (int) $timestamp) <= 300
                && $request->hasHeader('X-Desk-Signature', hash_hmac('sha256', $timestamp.$request->body(), self::SECRET))
                && $request->body() === HardwareFulfilmentCallbackPayload::encode($event->payload);
        });
    }

    public function test_server_error_keeps_the_callback_pending_for_retry(): void
    {
        $this->enableCallbacks();
        Http::fake([self::URL => Http::sequence()
            ->push(['message' => 'unavailable'], 503)
            ->push(['status' => 'ok', 'duplicate' => false])]);
        $this->persist($this->shipment('RBP9112'), $this->deliveredTrack('2026-12-20 14:05:00'));

        $this->drain();
        $event = $this->deliveredOutbox()->sole();
        $this->assertSame(OutboxEventStatus::Pending, $event->status);
        $this->assertStringContainsString('HTTP 503', (string) $event->last_error);

        $this->drain();
        $this->assertSame(OutboxEventStatus::Completed, $event->fresh()->status);
    }

    public function test_workflow_callbacks_for_other_channels_are_not_sent(): void
    {
        $this->enableCallbacks();
        Http::fake();
        $fulfilment = $this->shipment('RIN9113', StatutoryInvoiceChannel::RdServiceIn)->hardwareFulfilment;
        $event = app(HardwareFulfilmentCallbackOutboxWriter::class)
            ->enqueue($fulfilment, $this->workflowEvent($fulfilment, HardwareFulfilmentState::AwbAssigned));
        $event->update(['available_at' => now()->subSecond()]);

        app(OutboxProcessorService::class)->process();

        Http::assertNothingSent();
        $this->assertSame(OutboxEventStatus::Completed, $event->fresh()->status);
    }

    public function test_gateway_classifies_failures(): void
    {
        $gateway = new HttpBoxFulfilmentCallbackGateway;

        Http::fake(['https://radiumbox.test/timeout' => Http::failedConnection('cURL error 28: timed out')]);
        $timeout = $gateway->send($this->callbackRequest('https://radiumbox.test/timeout'));
        $this->assertFalse($timeout->accepted);
        $this->assertTrue($timeout->retryable);

        $expectations = [500 => true, 429 => true, 408 => true, 401 => false, 404 => false, 422 => false, 302 => false];
        foreach ($expectations as $status => $retryable) {
            $url = 'https://radiumbox.test/status-'.$status;
            Http::fake([$url => Http::response(['status' => 'invalid'], $status)]);
            $result = $gateway->send($this->callbackRequest($url));
            $this->assertFalse($result->accepted, (string) $status);
            $this->assertSame($retryable, $result->retryable, (string) $status);
            $this->assertSame($status, $result->httpStatus);
        }

        Http::fake(['https://radiumbox.test/html' => Http::response('<html></html>')]);
        $this->assertFalse($gateway->send($this->callbackRequest('https://radiumbox.test/html'))->accepted);

        Http::fake([self::URL => Http::response(['status' => 'ok'])]);
        $this->assertTrue($gateway->send($this->callbackRequest('https://radiumbox.test/'))->accepted);
    }

    private function callbackRequest(string $url): HardwareFulfilmentCallbackRequest
    {
        return new HardwareFulfilmentCallbackRequest('evt-1', $url, '{"event_id":"evt-1"}', ['event_id' => 'evt-1'], []);
    }

    private function enableCallbacks(): void
    {
        config([
            'hardware_fulfilment.callback.enabled' => true,
            'hardware_fulfilment.callback.url' => self::URL,
            'hardware_fulfilment.callback.secret' => self::SECRET,
        ]);
    }

    private function drain(): void
    {
        $this->deliveredOutbox()->where('status', OutboxEventStatus::Pending)->update(['available_at' => now()->subSecond()]);
        app(OutboxProcessorService::class)->process();
    }

    private function deliveredOutbox(): Builder
    {
        return OutboxEvent::query()
            ->where('event_type', HardwareFulfilmentCallbackOutboxWriter::EVENT_TYPE)
            ->where('idempotency_key', 'like', '%:delivered:%');
    }

    private function persist(Shipment $shipment, ShiprocketTrackResult $track): void
    {
        $normalized = ShiprocketTrackingNormalizer::normalize($track);
        if ($track->status === 'Delivered') {
            $this->assertSame(ShiprocketTrackNormalized::Delivered, $normalized['normalized']);
        }
        app(ShipmentProviderTrackPersister::class)->persist($shipment, $track, $normalized);
    }

    private function deliveredTrack(?string $deliveredDate): ShiprocketTrackResult
    {
        return $this->track('Delivered', $deliveredDate);
    }

    private function track(string $status, ?string $deliveredDate): ShiprocketTrackResult
    {
        $tracking = [
            'shipment_status' => 7,
            'shipment_track' => [[
                'current_status' => $status,
                'pickup_date' => '2026-12-18 11:00:00',
                'delivered_date' => $deliveredDate,
            ]],
        ];

        return new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: $status,
            activities: $tracking['shipment_track'],
            parsedFields: ShiprocketTrackPayloadParser::parse($tracking),
        );
    }

    private function workflowEvent(HardwareFulfilment $fulfilment, HardwareFulfilmentState $state): HardwareFulfilmentEvent
    {
        return HardwareFulfilmentEvent::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'from_state' => HardwareFulfilmentState::ShipmentCreated,
            'to_state' => $state,
            'actor_type' => 'system',
            'payload' => ['reason' => 'test'],
            'created_at' => now(),
        ]);
    }

    private function shipment(
        string $sourceId,
        StatutoryInvoiceChannel $channel = StatutoryInvoiceChannel::RadiumBoxCom,
        HardwareFulfilmentState $state = HardwareFulfilmentState::AwbAssigned,
    ): Shipment {
        $identity = 'statutory:'.$channel->value.':commerce_order:'.$sourceId;
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => $channel,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => $identity,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        $fulfilment = HardwareFulfilment::query()->create([
            'source_id' => $sourceId,
            'commerce_order_id' => $commerce->id,
            'channel' => $channel,
            'source_type' => 'commerce_order',
            'idempotency_key' => $identity,
            'state' => $state,
            'ingested_at' => now(),
        ]);

        $awb = '7719'.preg_replace('/\D/', '', $sourceId);

        return Shipment::query()->create([
            'shipment_no' => 'HW-'.$awb,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'order-'.$awb,
            'external_shipment_id' => 'ship-'.$awb,
            'awb' => $awb,
            'idempotency_key' => 'test:ship:'.$awb,
            'correlation_id' => (string) Str::uuid(),
        ]);
    }
}
