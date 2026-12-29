<?php

namespace Tests\Feature\Upi;

use Tests\TestCase;

class UpiQrSenderModalMarkupTest extends TestCase
{
    public function test_send_upi_qr_modal_uses_compact_layout_without_order_id_field(): void
    {
        $html = view('partials.upi-qr-sender-modal')->render();

        $this->assertStringContainsString('id="upiQrSenderModal"', $html);
        $this->assertStringContainsString('upi-qr-bank-toggle', $html);
        $this->assertStringContainsString('id="upiQrBankAccountToggle"', $html);
        $this->assertStringContainsString('for="upiQrAmount">Amount (₹)', $html);
        $this->assertStringNotContainsString('upiQrOrderId', $html);
        $this->assertStringNotContainsString('Order ID (optional)', $html);
        $this->assertStringNotContainsString('form-select', $html);
        $this->assertStringContainsString('id="upiQrSendWhatsAppBtn"', $html);
        $this->assertStringContainsString('Send on WhatsApp', $html);
        $this->assertStringContainsString('form-control-sm', $html);
    }
}
