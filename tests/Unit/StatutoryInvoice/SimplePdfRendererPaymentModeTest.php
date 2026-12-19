<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Services\StatutoryInvoice\Data\StatutoryInvoicePdfPayload;
use App\Services\StatutoryInvoice\SimplePdfRenderer;
use Tests\TestCase;

class SimplePdfRendererPaymentModeTest extends TestCase
{
    public function test_cashfree_renders_as_online_cf(): void
    {
        $text = $this->pdfText($this->renderWithPaymentMethod('cashfree'));

        $this->assertStringContainsString('Mode of Payment', $text);
        $this->assertStringContainsString('Online CF', $text);
        $this->assertStringNotContainsString('cashfree', strtolower($text));
    }

    public function test_common_payment_methods_render_customer_facing_labels(): void
    {
        $this->assertStringContainsString('UPI', $this->pdfText($this->renderWithPaymentMethod('upi')));
        $this->assertStringContainsString('Radium Money', $this->pdfText($this->renderWithPaymentMethod('radium_money')));
        $this->assertStringContainsString('Bank Transfer', $this->pdfText($this->renderWithPaymentMethod('bank_transfer')));
        $this->assertStringContainsString('NEFT', $this->pdfText($this->renderWithPaymentMethod('neft')));
        $this->assertStringContainsString('Cash', $this->pdfText($this->renderWithPaymentMethod('cash')));
        $this->assertStringContainsString('Cash on Delivery', $this->pdfText($this->renderWithPaymentMethod('cod')));
    }

    private function renderWithPaymentMethod(string $paymentMethod): string
    {
        return (new SimplePdfRenderer)->render(new StatutoryInvoicePdfPayload(
            invoiceNumber: 'INV-6729311',
            issuedAt: '2026-12-19 12:00:00',
            sellerLegalName: 'Phil Technologies (P) Limited',
            sellerGstin: '07AAICP1128M1Z9',
            sellerAddress: '1312, Hemkunt Chambers, Nehru Place, New Delhi 110019',
            sellerState: 'Delhi',
            buyerName: 'Invoice Buyer',
            buyerGstin: null,
            billingAddress: 'New Delhi',
            placeOfSupply: 'Delhi',
            lines: [[
                'description' => 'Mantra MFS 110 L1 Fingerprint Scanner (3 Years RD Service, 3 Years Warranty, USB+Type-C OTG)',
                'hsnSac' => '84716050',
                'qty' => 1,
                'unitPrice' => '2499.00',
                'taxableValue' => '2117.80',
                'gstPercentage' => '18.00%',
                'cgst' => '190.60',
                'sgst' => '190.60',
                'igst' => '0.00',
                'taxTotal' => '381.20',
                'lineTotal' => '2499.00',
            ]],
            taxableValue: '2117.80',
            gstRate: '18.00%',
            taxTotal: '381.20',
            cgst: '190.60',
            sgst: '190.60',
            igst: '0.00',
            invoiceValue: '2499.00',
            paymentMethod: $paymentMethod,
            paymentStatus: 'PAID',
        ));
    }

    private function pdfText(string $pdf): string
    {
        return str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $pdf);
    }
}
