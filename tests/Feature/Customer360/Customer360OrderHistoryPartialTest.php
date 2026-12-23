<?php

namespace Tests\Feature\Customer360;

use Tests\TestCase;

class Customer360OrderHistoryPartialTest extends TestCase
{
    public function test_order_history_partial_formats_iso8601_order_dates_without_error(): void
    {
        $html = view('customer-360.partials.other-orders-strip', [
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
                        'channel_pill' => 'POS',
                        'shows_shipping' => true,
                        'is_highlighted' => true,
                    ],
                    [
                        'kind' => 'service',
                        'order_id' => 'RD6001',
                        'order_date' => '2026-06-01T12:00:00+05:30',
                        'product_service' => 'MFS 110',
                        'serial_number' => '1010101',
                        'channel_pill' => 'RD Service',
                        'service_status_badge' => 'Active',
                        'validity_label' => 'Unknown',
                        'shows_shipping' => false,
                        'is_highlighted' => false,
                        'type_badge' => 'S',
                    ],
                ],
            ],
        ])->render();

        $this->assertStringNotContainsString('POS-6952', $html);
        $this->assertStringContainsString('RD6001', $html);
        $this->assertStringContainsString('01 Jun 2026', $html);
        $this->assertStringNotContainsString('22 Dec 2026', $html);
        $this->assertStringContainsString('data-c360-other-orders-strip', $html);
        $this->assertStringContainsString('title="RD Service"', $html);
        $this->assertStringContainsString('Active', $html);
        $this->assertStringNotContainsString('>Unknown<', $html);
    }

    public function test_service_row_with_unknown_validity_renders_pending_status_not_shipping_unknown(): void
    {
        $html = view('customer-360.partials.other-orders-strip', [
            'customerOrderHistory' => [
                'resolved' => true,
                'orders' => [
                    [
                        'kind' => 'service',
                        'order_id' => 'RDS17623',
                        'order_date' => '2026-01-15T09:00:00+05:30',
                        'product_service' => 'DSC Signer',
                        'serial_number' => null,
                        'channel_pill' => 'RD Service',
                        'type_badge' => 'S',
                        'service_status_badge' => 'Pending',
                        'validity_label' => 'Unknown',
                        'shows_shipping' => false,
                        'is_highlighted' => false,
                    ],
                ],
            ],
        ])->render();

        $this->assertStringContainsString('RDS17623', $html);
        $this->assertStringContainsString('Pending', $html);
        $this->assertStringNotContainsString('Shipping', $html);
        $this->assertStringNotContainsString('Unknown', $html);
    }
}