<?php

namespace Tests\Unit\Shipping;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\Shipment;
use App\Services\Shipping\Data\ParsedShipmentTrackFields;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\ShipmentProviderTrackPersister;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShipmentProviderTrackPersisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_persists_fields_and_does_not_erase_existing_optional_fields_when_absent(): void
    {
        $shipment = $this->createShipment('77190001');
        $shipment->forceFill([
            'provider_track_normalized' => 'in_transit',
            'provider_track_status' => 'In Transit',
            'provider_edd_at' => Carbon::parse('2026-12-04'),
            'last_scan_activity' => 'Older scan',
        ])->save();

        $track = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'in_transit',
            activities: [[
                'current_status' => 'In Transit',
            ]],
            awb: (string) $shipment->awb,
            parsedFields: new ParsedShipmentTrackFields(
                lastScanActivity: 'In Transit',
                lastScanLocation: 'Pune',
                lastScanAt: Carbon::parse('2026-12-02 10:00:00'),
            ),
        );

        app(ShipmentProviderTrackPersister::class)->persist($shipment, $track, [
            'provider_track_status' => 'In Transit',
            'normalized' => ShiprocketTrackNormalized::InTransit,
        ]);

        $shipment->refresh();

        $this->assertSame('In Transit', $shipment->last_scan_activity);
        $this->assertSame('Pune', $shipment->last_scan_location);
        $this->assertSame('2026-12-04', $shipment->provider_edd_at?->toDateString());
    }

    public function test_delivered_sets_provider_delivered_at(): void
    {
        $shipment = $this->createShipment('77190002');

        $deliveredAt = Carbon::parse('2026-12-02 14:30:00');
        $track = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'delivered',
            activities: [[
                'current_status' => 'Delivered',
                'date' => $deliveredAt->toDateTimeString(),
            ]],
            awb: (string) $shipment->awb,
            parsedFields: new ParsedShipmentTrackFields(
                lastScanActivity: 'Delivered',
                lastScanAt: $deliveredAt,
                providerDeliveredAt: $deliveredAt,
            ),
        );

        app(ShipmentProviderTrackPersister::class)->persist($shipment, $track, [
            'provider_track_status' => 'Delivered',
            'normalized' => ShiprocketTrackNormalized::Delivered,
        ]);

        $shipment->refresh();
        $this->assertSame('delivered', $shipment->provider_track_normalized);
        $this->assertSame('2026-12-02 14:30:00', $shipment->provider_delivered_at?->toDateTimeString());
    }

    private function createShipment(string $awb): Shipment
    {
        $sourceId = 'RBP'.substr($awb, -4);
        $commerce = CommerceOrder::query()->create([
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

        return Shipment::query()->create([
            'shipment_no' => 'HW-'.$awb,
            'commerce_order_id' => $commerce->id,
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
