<?php

namespace Tests\Feature\Customer360;

use Tests\TestCase;

class Customer360OrderHistoryPartialTest extends TestCase
{
    public function test_order_history_partial_formats_iso8601_order_dates_without_error(): void
    {
        $html = view('customer-360.partials.customer-order-history', [
            'customerOrderHistory' => [
                'resolved' => true,
                'orders' => [
                    [
                        'kind' => 'pos',
                        'order_id' => 'POS-6952',
                        'order_date' => '2026-12-22T10:30:00+05:30',
                        'product_service' => 'Hyper Track',
                        'serial_number' => 'SN1',
                        'pos_sale_url' => 'https://desk.test/pos/sales/1',
                        'payment_summary' => 'Cash',
                        'shipping_status' => 'Counter / Not shipped',
                        'is_highlighted' => false,
                    ],
                    [
                        'order_id' => 'RD6001',
                        'order_date' => '2026-06-01T12:00:00+05:30',
                        'product_service' => 'MFS 110',
                        'serial_number' => '1010101',
                        'spoke_label' => 'RD Service (rdservice.in)',
                        'validity_label' => 'Active',
                        'is_highlighted' => true,
                    ],
                ],
            ],
        ])->render();

        $this->assertStringContainsString('POS-6952', $html);
        $this->assertStringContainsString('RD6001', $html);
        $this->assertStringContainsString('01 Jun 2026', $html);
        $this->assertStringContainsString('22 Dec 2026', $html);
    }
}