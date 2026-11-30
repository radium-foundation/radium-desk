<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Enums\HardwareFulfilmentOperationalStage;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use PHPUnit\Framework\TestCase;

class HardwareFulfilmentOperationalRowWorkspaceSerialTest extends TestCase
{
    public function test_workspace_serial_grid_display_compacts_single_serial(): void
    {
        $row = new HardwareFulfilmentOperationalRow(
            sourceId: 'RBP',
            orderDateIst: '2026-11-06 10:02',
            lastActionDateIst: '2026-11-28 16:54',
            customer: 'Buyer',
            product: 'MFS',
            sku: '',
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: '0000A82574080814',
            invoiceStatus: 'INV',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: 'Allocate Serial',
            nextUrl: null,
            blocker: null,
            fulfilmentId: 1,
            supportOrderId: null,
            hasFulfilment: true,
            allocatedSerialNumbers: ['0000A82574080814'],
            expectedSerialQuantity: 1,
        );

        $this->assertSame('…74080814', $row->workspaceSerialGridDisplay());
    }
}
