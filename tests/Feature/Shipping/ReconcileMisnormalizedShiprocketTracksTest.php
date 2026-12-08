<?php

namespace Tests\Feature\Shipping;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\Shipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReconcileMisnormalizedShiprocketTracksTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_reports_misnormalized_rows_without_writing(): void
    {
        $hub = $this->shipment('RBP2152', 'Undelivered-AT DESTINATION HUB');
        $enRoute = $this->shipment('RBP2825', 'Undelivered-EN-ROUTE');
        $rto = $this->shipment('RBP3001', 'RTO Delivered');
        $genuine = $this->shipment('RBP4001', 'Delivered');

        $this->artisan('shipping:reconcile-misnormalized-tracks', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('DRY-RUN')
            ->expectsOutputToContain('RBP2152')
            ->expectsOutputToContain('RBP2825')
            ->expectsOutputToContain('RBP3001')
            ->expectsOutputToContain('matched=3 updated=0')
            ->doesntExpectOutputToContain('RBP4001');

        $this->assertSame(ShiprocketTrackNormalized::Delivered->value, $hub->fresh()->provider_track_normalized);
        $this->assertSame(ShiprocketTrackNormalized::Delivered->value, $enRoute->fresh()->provider_track_normalized);
        $this->assertSame(ShiprocketTrackNormalized::Delivered->value, $rto->fresh()->provider_track_normalized);
        $this->assertNotNull($hub->fresh()->provider_delivered_at);
        $this->assertSame(ShiprocketTrackNormalized::Delivered->value, $genuine->fresh()->provider_track_normalized);
        $this->assertNotNull($genuine->fresh()->provider_delivered_at);
    }

    public function test_apply_fixes_undelivered_and_rto_rows_and_is_idempotent(): void
    {
        $hub = $this->shipment('RBP2152', 'Undelivered-AT DESTINATION HUB');
        $enRoute = $this->shipment('RBP2825', 'Undelivered-EN-ROUTE');
        $rto = $this->shipment('RBP3001', 'RTO Delivered');
        $genuine = $this->shipment('RBP4001', 'Delivered');
        $genuineDeliveredAt = $genuine->provider_delivered_at?->toIso8601String();

        $this->artisan('shipping:reconcile-misnormalized-tracks', ['--apply' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('matched=3 updated=3');

        $this->assertSame(ShiprocketTrackNormalized::Ndr->value, $hub->fresh()->provider_track_normalized);
        $this->assertSame('Undelivered-AT DESTINATION HUB', $hub->fresh()->provider_track_status);
        $this->assertNull($hub->fresh()->provider_delivered_at);

        $this->assertSame(ShiprocketTrackNormalized::Ndr->value, $enRoute->fresh()->provider_track_normalized);
        $this->assertSame('Undelivered-EN-ROUTE', $enRoute->fresh()->provider_track_status);
        $this->assertNull($enRoute->fresh()->provider_delivered_at);

        $this->assertSame(ShiprocketTrackNormalized::Rto->value, $rto->fresh()->provider_track_normalized);
        $this->assertSame('RTO Delivered', $rto->fresh()->provider_track_status);
        $this->assertNull($rto->fresh()->provider_delivered_at);

        $genuine->refresh();
        $this->assertSame(ShiprocketTrackNormalized::Delivered->value, $genuine->provider_track_normalized);
        $this->assertSame('Delivered', $genuine->provider_track_status);
        $this->assertSame($genuineDeliveredAt, $genuine->provider_delivered_at?->toIso8601String());

        $this->artisan('shipping:reconcile-misnormalized-tracks', ['--apply' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('matched=0 updated=0');

        $this->assertSame(ShiprocketTrackNormalized::Ndr->value, $hub->fresh()->provider_track_normalized);
        $this->assertSame(ShiprocketTrackNormalized::Rto->value, $rto->fresh()->provider_track_normalized);
    }

    private function shipment(string $awb, string $rawStatus): Shipment
    {
        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$awb,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $awb,
            'idempotency_key' => 'statutory:test:'.$awb,
            'payload_hash' => hash('sha256', $awb),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
        ]);

        return Shipment::query()->create([
            'shipment_no' => 'HW-'.$awb,
            'commerce_order_id' => $commerce->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => 'order-'.$awb,
            'external_shipment_id' => 'ship-'.$awb,
            'awb' => $awb,
            'idempotency_key' => 'test:track:'.$awb.':'.Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'provider_track_status' => $rawStatus,
            'provider_track_normalized' => ShiprocketTrackNormalized::Delivered->value,
            'last_scan_activity' => $rawStatus,
            'provider_delivered_at' => now(),
        ]);
    }
}
