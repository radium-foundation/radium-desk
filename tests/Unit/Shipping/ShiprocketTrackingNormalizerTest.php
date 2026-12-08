<?php

namespace Tests\Unit\Shipping;

use App\Enums\ShiprocketTrackNormalized;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Tests\TestCase;

class ShiprocketTrackingNormalizerTest extends TestCase
{
    public function test_status_id_19_normalizes_to_out_for_pickup(): void
    {
        $result = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: '19',
            activities: [[
                'current_status' => 'Out for Pickup',
                'current_status_id' => 19,
            ]],
            awb: '77191051976',
        );

        $normalized = ShiprocketTrackingNormalizer::normalize($result);

        $this->assertSame('Out for Pickup', $normalized['provider_track_status']);
        $this->assertSame(ShiprocketTrackNormalized::OutForPickup, $normalized['normalized']);
        $this->assertTrue(ShiprocketTrackingNormalizer::pickupAlreadyAdvanced($result));
    }

    public function test_status_id_3_and_pickup_generated_normalize_to_pickup_queued(): void
    {
        $result = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: '3',
            activities: [[
                'current_status' => 'Pickup Generated',
                'current_status_id' => 3,
            ]],
            awb: '284931180089754',
        );

        $normalized = ShiprocketTrackingNormalizer::normalize($result);

        $this->assertSame('Pickup Generated', $normalized['provider_track_status']);
        $this->assertSame(ShiprocketTrackNormalized::PickupQueued, $normalized['normalized']);
        $this->assertTrue(ShiprocketTrackingNormalizer::pickupAlreadyAdvanced($result));
    }

    public function test_pickup_advanced_on_shipment_uses_persisted_normalized_value(): void
    {
        $this->assertTrue(
            ShiprocketTrackingNormalizer::pickupAdvancedOnShipment('out_for_pickup', null)
        );
        $this->assertFalse(
            ShiprocketTrackingNormalizer::pickupAdvancedOnShipment('unknown', null)
        );
        $this->assertTrue(
            ShiprocketTrackingNormalizer::pickupAdvancedOnShipment(null, now())
        );
    }

    public function test_out_for_delivery_ndr_and_rto_normalize_distinctly(): void
    {
        $outForDelivery = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: '17',
            activities: [[
                'current_status' => 'Out for Delivery',
            ]],
            awb: '123',
        );
        $this->assertSame(ShiprocketTrackNormalized::OutForDelivery, ShiprocketTrackingNormalizer::normalize($outForDelivery)['normalized']);

        $ndr = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'ndr',
            activities: [[
                'current_status' => 'NDR Pending',
            ]],
            awb: '123',
        );
        $this->assertSame(ShiprocketTrackNormalized::Ndr, ShiprocketTrackingNormalizer::normalize($ndr)['normalized']);

        $rto = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'rto',
            activities: [[
                'current_status' => 'RTO In Transit',
            ]],
            awb: '123',
        );
        $this->assertSame(ShiprocketTrackNormalized::Rto, ShiprocketTrackingNormalizer::normalize($rto)['normalized']);

        $rtoDelivered = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'rto',
            activities: [[
                'current_status' => 'RTO Delivered',
            ]],
            awb: '123',
        );
        $this->assertSame(ShiprocketTrackNormalized::Rto, ShiprocketTrackingNormalizer::normalize($rtoDelivered)['normalized']);

        $failed = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'exception',
            activities: [[
                'current_status' => 'Failed delivery attempt',
            ]],
            awb: '123',
        );
        $this->assertSame(ShiprocketTrackNormalized::Ndr, ShiprocketTrackingNormalizer::normalize($failed)['normalized']);

        $exception = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: 'exception',
            activities: [[
                'current_status' => 'Delivery exception',
            ]],
            awb: '123',
        );
        $this->assertSame(ShiprocketTrackNormalized::Ndr, ShiprocketTrackingNormalizer::normalize($exception)['normalized']);
    }

    public function test_undelivered_and_rto_never_normalize_to_delivered(): void
    {
        $this->assertSame(ShiprocketTrackNormalized::Ndr, $this->normalizeActivity('Undelivered-AT DESTINATION HUB'));
        $this->assertSame(ShiprocketTrackNormalized::Ndr, $this->normalizeActivity('Undelivered-EN-ROUTE'));
        $this->assertSame(ShiprocketTrackNormalized::Ndr, $this->normalizeActivity('Not delivered'));
        $this->assertSame(ShiprocketTrackNormalized::Ndr, $this->normalizeActivity('Delivery failed'));
        $this->assertSame(ShiprocketTrackNormalized::Ndr, $this->normalizeActivity('Failed attempt'));

        $this->assertSame(ShiprocketTrackNormalized::Rto, $this->normalizeActivity('RTO Delivered'));
        $this->assertSame(ShiprocketTrackNormalized::Rto, $this->normalizeActivity('RTO Initiated'));
        $this->assertSame(ShiprocketTrackNormalized::Rto, $this->normalizeActivity('RTO In Transit'));
        $this->assertSame(ShiprocketTrackNormalized::Rto, $this->normalizeActivity('RTO in intransit'));

        $this->assertSame(ShiprocketTrackNormalized::Delivered, $this->normalizeActivity('Delivered'));
        $this->assertSame(
            ShiprocketTrackNormalized::Ndr,
            ShiprocketTrackingNormalizer::freshest('delivered', 'Undelivered-AT DESTINATION HUB'),
        );
        $this->assertSame(
            ShiprocketTrackNormalized::Ndr,
            ShiprocketTrackingNormalizer::freshest('delivered', 'Undelivered-EN-ROUTE'),
        );
        $this->assertSame(
            ShiprocketTrackNormalized::Rto,
            ShiprocketTrackingNormalizer::freshest('delivered', 'RTO Delivered'),
        );
        $this->assertSame(
            ShiprocketTrackNormalized::Delivered,
            ShiprocketTrackingNormalizer::freshest('ndr', 'Delivered'),
        );
        $this->assertSame(
            ShiprocketTrackNormalized::Delivered,
            ShiprocketTrackingNormalizer::freshest('delivered', 'Delivered'),
        );
    }

    private function normalizeActivity(string $activity): ShiprocketTrackNormalized
    {
        $result = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: $activity,
            activities: [[
                'current_status' => $activity,
            ]],
            awb: 'RBP2152',
        );

        return ShiprocketTrackingNormalizer::normalize($result)['normalized'];
    }

    public function test_status_id_13_and_pickup_error_label_are_detected(): void
    {
        $result = new ShiprocketTrackResult(
            provider: 'shiprocket',
            status: '13',
            activities: [[
                'current_status' => 'Pickup Error',
                'current_status_id' => 13,
            ]],
            awb: 'SF4531928884SPF',
        );

        $this->assertTrue(ShiprocketTrackingNormalizer::pickupErrorOnTrack($result));
        $this->assertTrue(ShiprocketTrackingNormalizer::isPickupErrorLabel('Pickup Error'));
        $this->assertFalse(ShiprocketTrackingNormalizer::pickupAlreadyAdvanced($result));

        $normalized = ShiprocketTrackingNormalizer::normalize($result);

        $this->assertSame('Pickup Error', $normalized['provider_track_status']);
        $this->assertSame(ShiprocketTrackNormalized::Unknown, $normalized['normalized']);
    }
}
