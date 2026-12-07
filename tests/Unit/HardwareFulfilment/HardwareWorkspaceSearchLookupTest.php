<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Services\HardwareFulfilment\HardwareWorkspaceSearchLookup;
use PHPUnit\Framework\TestCase;

class HardwareWorkspaceSearchLookupTest extends TestCase
{
    public function test_order_id_serial_and_phone_use_prefix_lookups(): void
    {
        $order = HardwareWorkspaceSearchLookup::classify('RDP151');
        $this->assertSame('order_id', $order['kind']);
        $this->assertSame('RDP151%', $order['prefix']);
        $this->assertFalse(HardwareWorkspaceSearchLookup::includesHardwareSourceOrders($order));
        $this->assertFalse(HardwareWorkspaceSearchLookup::includesRinOrders($order));

        $serial = HardwareWorkspaceSearchLookup::classify('ZX9RDP151');
        $this->assertSame('serial', $serial['kind']);
        $this->assertSame('ZX9RDP151%', $serial['prefix']);

        $phone = HardwareWorkspaceSearchLookup::classify('98111 11111');
        $this->assertSame('phone', $phone['kind']);
        $this->assertSame('9811111111%', $phone['prefix']);

        $name = HardwareWorkspaceSearchLookup::classify('Sharma');
        $this->assertSame('text', $name['kind']);
        $this->assertSame('%Sharma%', $name['prefix']);
        $this->assertTrue(HardwareWorkspaceSearchLookup::includesHardwareSourceOrders($name));
    }

    public function test_hardware_source_prefix_still_includes_work_candidate_orders(): void
    {
        $lookup = HardwareWorkspaceSearchLookup::classify('RDE984');

        $this->assertSame('order_id', $lookup['kind']);
        $this->assertTrue(HardwareWorkspaceSearchLookup::includesHardwareSourceOrders($lookup));
        $this->assertFalse(HardwareWorkspaceSearchLookup::includesRinOrders($lookup));
    }
}
