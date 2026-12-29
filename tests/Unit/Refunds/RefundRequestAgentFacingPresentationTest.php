<?php

namespace Tests\Unit\Refunds;

use App\Enums\ApprovedRefundMethod;
use App\Enums\CustomerPreferredRefundMethod;
use App\Models\RefundRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefundRequestAgentFacingPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashfree_opm_refund_method_and_sanitized_verification_reference(): void
    {
        $refund = $this->makeRefund([
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm,
            'approved_refund_method' => ApprovedRefundMethod::Cashfree,
            'total_paid_amount' => 699.00,
            'refund_amount' => 581.00,
            'total_deduction' => 0.00,
            'execution_transaction_id' => "Refund ID REF_87a23c02-d6c0-41de-8f69-81bfe5553088\t26/12/2026",
        ]);

        $this->assertSame('OPM (Cashfree)', $refund->agentFacingRefundMethodLabel());
        $this->assertSame(
            'Refund ID REF_87a23c02-d6c0-41de-8f69-81bfe5553088 26/12/2026',
            $refund->sanitizedVerificationReference(),
        );
        $this->assertSame('Payout / Ref ID', $refund->agentFacingVerificationReferenceDetailLabel());
        $this->assertSame('₹581.00 (₹118.00 deducted)', $refund->agentFacingRefundAmountLabel());
    }

    public function test_wallet_refund_method_label_and_wallet_ref_detail_key(): void
    {
        $refund = $this->makeRefund([
            'customer_preferred_method' => CustomerPreferredRefundMethod::Wallet,
            'approved_refund_method' => ApprovedRefundMethod::Wallet,
            'execution_transaction_id' => 'WL-12345',
        ]);

        $this->assertSame('Radium Money (Wallet)', $refund->agentFacingRefundMethodLabel());
        $this->assertSame('Wallet Ref', $refund->agentFacingVerificationReferenceDetailLabel());
        $this->assertSame('WL-12345', $refund->sanitizedVerificationReference());
    }

    public function test_fallback_opm_when_only_customer_prefers_opm(): void
    {
        $refund = $this->makeRefund([
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm,
            'approved_refund_method' => null,
        ]);

        $this->assertSame('OPM', $refund->agentFacingRefundMethodLabel());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeRefund(array $attributes): RefundRequest
    {
        return RefundRequest::query()->make(array_merge([
            'reference_no' => 'REF-TEST',
            'amount' => 500,
            'reason' => 'Fixture',
        ], $attributes));
    }
}
