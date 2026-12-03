<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentOperationalStage;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use Illuminate\Support\Collection;
use Tests\TestCase;

class HardwareWorkspaceEmptyStateTest extends TestCase
{
    public function test_zero_visible_rows_shows_the_queue_empty_state(): void
    {
        $html = $this->tbody(collect());

        $this->assertStringContainsString('No hardware orders in this queue.', $html);
        $this->assertStringContainsString('data-hardware-empty-state', $html);
        $this->assertStringNotContainsString('data-hardware-order', $html);
    }

    public function test_one_visible_row_hides_the_queue_empty_state(): void
    {
        $html = $this->tbody(collect([$this->row('RDE-ONE')]));

        $this->assertStringContainsString('data-hardware-order="RDE-ONE"', $html);
        $this->assertStringNotContainsString('No hardware orders in this queue.', $html);
        $this->assertStringNotContainsString('data-hardware-empty-state', $html);
    }

    public function test_multiple_visible_rows_hide_the_queue_empty_state(): void
    {
        $html = $this->tbody(collect([
            $this->row('RDE-ONE'),
            $this->row('RDE-TWO'),
        ]));

        $this->assertSame(2, substr_count($html, 'data-hardware-order='));
        $this->assertStringNotContainsString('No hardware orders in this queue.', $html);
    }

    public function test_continuation_chunk_with_no_rows_does_not_render_the_empty_state(): void
    {
        $html = $this->tbody(collect(), suppressEmptyState: true);

        $this->assertSame('', trim($html));
        $this->assertStringNotContainsString('No hardware orders in this queue.', $html);
    }

    public function test_search_and_shipped_empty_states_stay_distinct(): void
    {
        $search = $this->tbody(collect(), search: 'RDE');
        $shipped = $this->tbody(collect(), shipped: true);

        $this->assertStringContainsString('No hardware orders match this search.', $search);
        $this->assertStringNotContainsString('No hardware orders in this queue.', $search);
        $this->assertStringContainsString('No shipped hardware orders in this view.', $shipped);
        $this->assertStringNotContainsString('No hardware orders in this queue.', $shipped);
    }

    private function tbody(
        Collection $rows,
        bool $suppressEmptyState = false,
        string $search = '',
        bool $shipped = false,
    ): string {
        return view('dashboard.partials.hardware-workspace-tbody', [
            'rows' => $rows,
            'incidentIds' => [],
            'operableFulfilmentIds' => [],
            'canOperateHardware' => false,
            'isShippedScope' => $shipped,
            'search' => $search,
            'suppressEmptyState' => $suppressEmptyState,
        ])->render();
    }

    private function row(string $sourceId): HardwareFulfilmentOperationalRow
    {
        return new HardwareFulfilmentOperationalRow(
            sourceId: $sourceId,
            orderDateIst: '2026-09-07 10:00',
            lastActionDateIst: '2026-09-07 10:00',
            customer: 'Buyer',
            product: 'MFS110',
            sku: 'RBMFS110L1',
            quantity: '1',
            payment: 'Paid',
            fulfilmentStatus: 'READY',
            serialStatus: 'Not allocated',
            invoiceStatus: 'None',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::AwaitingSerial,
            nextAction: 'Allocate Serial',
            nextUrl: null,
            blocker: null,
            fulfilmentId: 1,
            supportOrderId: 1,
            hasFulfilment: true,
            productLines: [[
                'label' => 'MFS110',
                'short_label' => 'MFS110',
                'sku' => 'RBMFS110L1',
                'sku_title' => 'SKU RBMFS110L1 · Model 946',
                'qty' => 1,
            ]],
        );
    }
}
