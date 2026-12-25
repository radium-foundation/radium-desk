<?php

namespace Tests\Feature\Upi;

use Tests\TestCase;

class UpiQrSenderModalMarkupTest extends TestCase
{
    public function test_send_upi_qr_modal_uses_compact_grid_and_balanced_footer_actions(): void
    {
        $html = view('partials.upi-qr-sender-modal')->render();

        $this->assertStringContainsString('id="upiQrSenderModal"', $html);
        $this->assertStringContainsString('row g-2 mb-3', $html);
        $this->assertStringContainsString('col-sm-6', $html);
        $this->assertStringContainsString('for="upiQrAmount">Amount (₹)', $html);
        $this->assertStringContainsString('id="upiQrSendWhatsAppBtn"', $html);
        $this->assertStringContainsString('Send on WhatsApp', $html);
        $this->assertStringContainsString('id="upiQrDownloadBtn"', $html);
        $this->assertStringContainsString('>Download QR<', $html);
        $this->assertStringContainsString('id="upiQrCopyDetailsBtn"', $html);
        $this->assertStringContainsString('>Copy Message<', $html);
        $this->assertStringContainsString('btn btn-success w-100', $html);
    }
}