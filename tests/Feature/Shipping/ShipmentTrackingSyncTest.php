<?php

namespace Tests\Feature\Shipping;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Jobs\Shipping\RefreshShipmentProviderTrackJob;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Shipment;
use App\Services\Shipping\ShipmentTrackingBatchSelector;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShipmentTrackingSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_selector_orders_never_tracked_first_and_respects_limit(): void
    {
        config(['hardware_shipment_tracking.batch_size' => 2]);

        $never = $this->shipment($this->commerce(), '100001', null);
        $stale = $this->shipment($this->commerce(), '100002', Carbon::now()->subDays(3));
        $fresh = $this->shipment($this->commerce(), '100003', Carbon::now()->subHour());

        $ids = app(ShipmentTrackingBatchSelector::class)->staleShipmentIds();

        $this->assertCount(2, $ids);
        $this->assertSame($never->id, $ids[0]);
        $this->assertContains($stale->id, $ids);
        $this->assertNotContains($fresh->id, $ids);
    }

    public function test_command_dispatches_jobs_and_releases_lock(): void
    {
        Queue::fake();
        config(['hardware_shipment_tracking.batch_size' => 5]);
        $commerce = $this->commerce();
        $this->shipment($commerce, '200001', null);

        $exit = Artisan::call('desk:sync-shipment-tracking');
        $this->assertSame(0, $exit);
        Queue::assertPushed(RefreshShipmentProviderTrackJob::class);

        $lock = Cache::lock((string) config('hardware_shipment_tracking.batch_lock_key'));
        $this->assertTrue($lock->get(), 'Batch lock should be released after command');
        $lock->release();
    }

    public function test_delivered_and_cancelled_rows_are_excluded(): void
    {
        $cancelledCommerce = $this->commerce();
        $hf = HardwareFulfilment::query()->create([
            'source_id' => 'RBP-EXCL',
            'commerce_order_id' => $cancelledCommerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'idempotency_key' => $cancelledCommerce->idempotency_key,
            'state' => HardwareFulfilmentState::CancelledPreShipment,
            'ingested_at' => now(),
        ]);

        $this->shipment($cancelledCommerce, '300001', null, [
            'hardware_fulfilment_id' => $hf->id,
        ]);

        $delivered = $this->shipment($this->commerce(), '300002', null, [
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
        ]);

        $ids = app(ShipmentTrackingBatchSelector::class)->staleShipmentIds(10);
        $this->assertNotContains($delivered->id, $ids);
    }

    public function test_rto_rows_are_skipped_so_active_shipments_use_the_batch(): void
    {
        $rto = $this->shipment($this->commerce(), '400001', Carbon::now()->subDays(20), [
            'provider_track_normalized' => ShiprocketTrackNormalized::Rto->value,
        ]);
        $active = $this->shipment($this->commerce(), '400002', Carbon::now()->subDays(2), [
            'provider_track_normalized' => ShiprocketTrackNormalized::InTransit->value,
        ]);

        $ids = app(ShipmentTrackingBatchSelector::class)->staleShipmentIds(10);

        $this->assertNotContains($rto->id, $ids);
        $this->assertContains($active->id, $ids);
    }

    public function test_tracking_defaults_poll_every_two_hours_and_keep_the_six_hour_cooldown(): void
    {
        $this->assertSame(2, (int) config('hardware_shipment_tracking.schedule_interval_hours'));
        $this->assertSame(6, (int) config('hardware_shipment_tracking.awb_cooldown_hours'));
        $this->assertSame(50, (int) config('hardware_shipment_tracking.batch_size'));
    }

    private function commerce(): CommerceOrder
    {
        $sourceId = 'RBP'.Str::random(6);

        return CommerceOrder::query()->create([
            'order_no' => 'CO-'.$sourceId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'idempotency_key' => 'statutory:test:'.$sourceId,
            'payload_hash' => hash('sha256', $sourceId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function shipment(CommerceOrder $commerce, string $awb, ?Carbon $trackedAt, array $overrides = []): Shipment
    {
        return Shipment::query()->create(array_merge([
            'shipment_no' => 'HW-'.$awb,
            'commerce_order_id' => $commerce->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'order-'.$awb,
            'external_shipment_id' => 'ship-'.$awb,
            'awb' => $awb,
            'provider_tracked_at' => $trackedAt,
            'idempotency_key' => 'test:track:'.$awb,
            'correlation_id' => (string) Str::uuid(),
        ], $overrides));
    }
}
