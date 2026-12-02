<?php

namespace Tests\Unit\Shipping;

use App\Services\Shipping\ShiprocketTrackPayloadParser;
use Carbon\Carbon;
use Tests\TestCase;

class ShiprocketTrackPayloadParserTest extends TestCase
{
    public function test_extracts_latest_scan_edd_and_https_tracking_url(): void
    {
        $parsed = ShiprocketTrackPayloadParser::parse([
            'shipment_status' => 'In Transit',
            'edd' => '2026-12-05',
            'track_url' => 'https://track.example.test/awb/123',
            'shipment_track' => [
                [
                    'current_status' => 'In Transit',
                    'location' => 'Mumbai',
                    'date' => '2026-12-01 08:40:00',
                ],
                [
                    'current_status' => 'Picked Up',
                    'location' => 'Delhi',
                    'date' => '2026-11-30 12:00:00',
                ],
            ],
        ]);

        $this->assertSame('In Transit', $parsed->lastScanActivity);
        $this->assertSame('Mumbai', $parsed->lastScanLocation);
        $this->assertInstanceOf(Carbon::class, $parsed->lastScanAt);
        $this->assertSame('2026-12-05', $parsed->providerEddAt?->toDateString());
        $this->assertSame('https://track.example.test/awb/123', $parsed->trackingUrl);
    }

    public function test_rejects_non_https_tracking_url(): void
    {
        $parsed = ShiprocketTrackPayloadParser::parse([
            'track_url' => 'http://insecure.example/track',
        ]);

        $this->assertNull($parsed->trackingUrl);
    }

    public function test_partial_payload_preserves_nulls_without_error(): void
    {
        $parsed = ShiprocketTrackPayloadParser::parse(['status' => 'unknown']);

        $this->assertNull($parsed->lastScanActivity);
        $this->assertNull($parsed->trackingUrl);
    }
}
