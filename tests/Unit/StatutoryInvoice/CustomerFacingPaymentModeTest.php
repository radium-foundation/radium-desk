<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Support\StatutoryInvoice\CustomerFacingPaymentMode;
use PHPUnit\Framework\TestCase;

class CustomerFacingPaymentModeTest extends TestCase
{
    public function test_known_payment_methods_use_customer_facing_labels(): void
    {
        $this->assertSame('Online CF', CustomerFacingPaymentMode::label('cashfree'));
        $this->assertSame('Online CF', CustomerFacingPaymentMode::label('Cashfree'));
        $this->assertSame('Online CF', CustomerFacingPaymentMode::label('CASHFREE'));
        $this->assertSame('UPI', CustomerFacingPaymentMode::label('upi'));
        $this->assertSame('UPI', CustomerFacingPaymentMode::label('UPI'));
        $this->assertSame('Radium Money', CustomerFacingPaymentMode::label('radium_money'));
        $this->assertSame('Radium Money', CustomerFacingPaymentMode::label('wallet'));
        $this->assertSame('Radium Money', CustomerFacingPaymentMode::label('central_wallet'));
        $this->assertSame('Bank Transfer', CustomerFacingPaymentMode::label('bank_transfer'));
        $this->assertSame('NEFT', CustomerFacingPaymentMode::label('neft'));
        $this->assertSame('IMPS', CustomerFacingPaymentMode::label('imps'));
        $this->assertSame('RTGS', CustomerFacingPaymentMode::label('rtgs'));
        $this->assertSame('Cash', CustomerFacingPaymentMode::label('cash'));
        $this->assertSame('Cash on Delivery', CustomerFacingPaymentMode::label('cod'));
    }

    public function test_unknown_non_empty_values_use_clean_title_case(): void
    {
        $this->assertSame('Credit Card', CustomerFacingPaymentMode::label('credit_card'));
        $this->assertSame('Net Banking', CustomerFacingPaymentMode::label('net-banking'));
        $this->assertSame('', CustomerFacingPaymentMode::label(''));
        $this->assertSame('', CustomerFacingPaymentMode::label(null));
    }
}
