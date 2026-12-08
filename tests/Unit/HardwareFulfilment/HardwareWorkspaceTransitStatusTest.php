<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Support\HardwareFulfilment\HardwareWorkspaceTransitStatus;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HardwareWorkspaceTransitStatusTest extends TestCase
{
    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = Carbon::parse('2026-12-08 12:00:00', 'Asia/Kolkata');
    }

    public function test_precedence_is_delivered_then_rto_ndr_out_for_delivery_delayed_then_in_transit(): void
    {
        $this->assertSame('Delivered', $this->label('delivered', 'Delivered', 'Delivered'));
        $this->assertSame('Delivered', $this->label('delivered', 'Delivered', 'Out for Delivery', '2026-12-01'));

        $this->assertSame('RTO', $this->label('rto', 'RTO Initiated', 'RTO Initiated'));
        $this->assertSame('RTO', $this->label('in_transit', 'In Transit', 'RTO In Transit'));
        $this->assertSame('RTO', $this->label('delivered', 'Delivered', 'RTO Delivered'));
        $this->assertSame('RTO', $this->label('rto', 'RTO Delivered', 'RTO Delivered', '2026-12-01'));

        $this->assertSame('NDR / Failed', $this->label('delivered', 'Undelivered-AT DESTINATION HUB', 'Undelivered-AT DESTINATION HUB'));
        $this->assertSame('NDR / Failed', $this->label('delivered', 'Undelivered-EN-ROUTE', 'Undelivered-EN-ROUTE'));
        $this->assertSame('NDR / Failed', $this->label('ndr', 'NDR', 'NDR Pending'));
        $this->assertSame('NDR / Failed', $this->label('in_transit', 'In Transit', 'Failed delivery attempt'));
        $this->assertSame('NDR / Failed', $this->label('out_for_delivery', 'Out for Delivery', 'Delivery exception'));
        $this->assertSame('NDR / Failed', $this->label('in_transit', 'In Transit', 'Shipment exception', '2026-12-01'));

        $this->assertSame('Out for Delivery', $this->label('out_for_delivery', 'Out for Delivery', 'Out for Delivery', '2026-12-01'));
        $this->assertSame('Out for Delivery', $this->label('in_transit', 'In Transit', 'Out for Delivery', '2026-12-01'));

        $this->assertSame('Delayed', $this->label('in_transit', 'In Transit', 'In Transit at Mumbai Hub', '2026-12-07'));
        $this->assertSame('In Transit', $this->label('in_transit', 'In Transit', 'In Transit at Mumbai Hub', '2026-12-08'));
        $this->assertSame('In Transit', $this->label('in_transit', 'In Transit', 'In Transit at Mumbai Hub', '2026-12-10'));
        $this->assertSame('In Transit', $this->label('in_transit', 'In Transit', 'In Transit at Mumbai Hub'));

        $this->assertSame('Picked Up', $this->label('picked_up', 'Picked Up', 'Picked Up', '2026-12-01'));
        $this->assertSame('Ready for Pickup', HardwareWorkspaceTransitStatus::resolve(
            currentLabel: 'Ready for Pickup',
            now: $this->today,
        ));
    }

    public function test_in_transit_pill_does_not_use_courier_city_text(): void
    {
        $label = $this->label('in_transit', 'In Transit', 'In Transit at Mumbai Hub', '2026-12-10');

        $this->assertSame('In Transit', $label);
        $this->assertStringNotContainsString('Mumbai', $label);
    }

    public function test_edd_is_compared_as_a_kolkata_calendar_date(): void
    {
        $this->assertTrue(HardwareWorkspaceTransitStatus::eddIsStrictlyBeforeToday(
            Carbon::parse('2026-12-07 18:00:00', 'UTC'),
            $this->today,
        ));
        $this->assertFalse(HardwareWorkspaceTransitStatus::eddIsStrictlyBeforeToday(
            Carbon::parse('2026-12-07 19:00:00', 'UTC'),
            $this->today,
        ));
        $this->assertFalse(HardwareWorkspaceTransitStatus::eddIsStrictlyBeforeToday(null, $this->today));
    }

    public function test_operational_labels_are_left_unchanged(): void
    {
        $this->assertSame('Awaiting Serial', HardwareWorkspaceTransitStatus::resolve(
            currentLabel: 'Awaiting Serial',
            normalized: 'in_transit',
            lastScanActivity: 'Failed delivery attempt',
            edd: '2026-12-01',
            now: $this->today,
        ));
        $this->assertSame('Blocked', HardwareWorkspaceTransitStatus::resolve(
            currentLabel: 'Blocked',
            now: $this->today,
        ));
    }

    public function test_tones_match_the_exception_pills(): void
    {
        $this->assertSame('delivered', HardwareWorkspaceTransitStatus::tone('Delivered'));
        $this->assertSame('rto', HardwareWorkspaceTransitStatus::tone('RTO'));
        $this->assertSame('ndr', HardwareWorkspaceTransitStatus::tone('NDR / Failed'));
        $this->assertSame('delivery', HardwareWorkspaceTransitStatus::tone('Out for Delivery'));
        $this->assertSame('delayed', HardwareWorkspaceTransitStatus::tone('Delayed'));
        $this->assertSame('transit', HardwareWorkspaceTransitStatus::tone('In Transit'));
        $this->assertSame('picked', HardwareWorkspaceTransitStatus::tone('Picked Up'));
        $this->assertSame('pickup', HardwareWorkspaceTransitStatus::tone('Ready for Pickup'));
        $this->assertNull(HardwareWorkspaceTransitStatus::tone('Awaiting Serial'));
    }

    private function label(
        string $normalized,
        string $providerStatus,
        string $scan,
        ?string $edd = null,
    ): string {
        return HardwareWorkspaceTransitStatus::resolve(
            currentLabel: 'In Transit',
            normalized: $normalized,
            providerStatus: $providerStatus,
            lastScanActivity: $scan,
            edd: $edd,
            now: $this->today,
        );
    }
}
