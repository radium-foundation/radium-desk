<?php

namespace Tests\Unit\Refunds;

use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\RefundDeductionProfile;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\RefundCalculationService;
use App\Services\Refunds\RefundWalletAutoApprovalEvaluator;
use App\Support\BusinessOrderId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RefundWalletAutoApprovalRdServiceNetSpokeGatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_config_default_spokes_exclude_rdservice_net(): void
    {
        $this->assertSame(
            'rdservice.in,radiumbox.com',
            config('refunds.wallet_auto_approval.spokes'),
        );
    }

    public function test_default_pilot_config_rejects_rn_order_not_in_allowlist(): void
    {
        $evaluation = $this->evaluateForBusinessOrderId('RN9331', $this->baselinePilotConfig());

        $this->assertFalse($evaluation['eligible']);
        $this->assertContains(
            'Order owner is not in the effective wallet auto-approval pilot allowlist.',
            $evaluation['reasons'],
        );
        $this->assertNotContains(
            'rdservice.net orders are excluded from Phase 1 wallet auto-approval.',
            $evaluation['reasons'],
        );
    }

    public function test_explicit_opt_in_approves_rn_order_when_fully_configured(): void
    {
        $config = array_merge($this->baselinePilotConfig(), [
            'refunds.wallet_auto_approval.spokes' => 'rdservice.in,radiumbox.com,rdservice.net',
            'central_wallet.wallet_refund.desk_first_spoke_allowlist' => 'rdservice.in,radiumbox.com,rdservice.net',
            'rdservice_net.wallet_refund_credit_enabled' => true,
            'order_lookup.spokes.rdservice_net.enabled' => true,
            'order_lookup.spokes.rdservice_net.token' => 'pilot-test-token',
            'order_lookup.spokes.rdservice_net.base_url' => 'https://rdservice.net.test',
        ]);

        $evaluation = $this->evaluateForBusinessOrderId('RN9332', $config);

        $this->assertSame('rdservice.net', BusinessOrderId::owner('RN9332'));
        $this->assertTrue($evaluation['eligible'], implode('; ', $evaluation['reasons']));
    }

    public function test_explicit_opt_in_approves_rnp_order_when_fully_configured(): void
    {
        $config = array_merge($this->baselinePilotConfig(), [
            'refunds.wallet_auto_approval.spokes' => 'rdservice.in,radiumbox.com,rdservice.net',
            'central_wallet.wallet_refund.desk_first_spoke_allowlist' => 'rdservice.in,radiumbox.com,rdservice.net',
            'rdservice_net.wallet_refund_credit_enabled' => true,
            'order_lookup.spokes.rdservice_net.enabled' => true,
            'order_lookup.spokes.rdservice_net.token' => 'pilot-test-token',
            'order_lookup.spokes.rdservice_net.base_url' => 'https://rdservice.net.test',
        ]);

        $evaluation = $this->evaluateForBusinessOrderId('RNP9333', $config);

        $this->assertSame('rdservice.net', BusinessOrderId::owner('RNP9333'));
        $this->assertTrue($evaluation['eligible'], implode('; ', $evaluation['reasons']));
    }

    public function test_intersection_guard_rejects_net_when_desk_first_allowlist_omits_net(): void
    {
        $config = array_merge($this->baselinePilotConfig(), [
            'refunds.wallet_auto_approval.spokes' => 'rdservice.in,radiumbox.com,rdservice.net',
            'central_wallet.wallet_refund.desk_first_spoke_allowlist' => 'rdservice.in,radiumbox.com',
            'rdservice_net.wallet_refund_credit_enabled' => true,
            'order_lookup.spokes.rdservice_net.enabled' => true,
            'order_lookup.spokes.rdservice_net.token' => 'pilot-test-token',
            'order_lookup.spokes.rdservice_net.base_url' => 'https://rdservice.net.test',
        ]);

        $evaluation = $this->evaluateForBusinessOrderId('RN9334', $config);

        $this->assertFalse($evaluation['eligible']);
        $this->assertContains(
            'Order owner is not in the effective wallet auto-approval pilot allowlist.',
            $evaluation['reasons'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function baselinePilotConfig(): array
    {
        return [
            'refunds.wallet_auto_approval.enabled' => true,
            'refunds.wallet_auto_approval.spokes' => 'rdservice.in,radiumbox.com',
            'refunds.wallet_auto_approval.max_amount' => '2000',
            'central_wallet.wallet_refund.desk_first_enabled' => true,
            'central_wallet.wallet_refund.desk_first_spoke_allowlist' => 'rdservice.in,radiumbox.com,rdservice.net',
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{eligible: bool, reasons: list<string>}
     */
    private function evaluateForBusinessOrderId(string $businessOrderId, array $config): array
    {
        config($config);

        $agent = User::factory()->create();
        $customerId = (string) Str::uuid();
        $cwid = (string) Str::uuid();
        CentralWallet::query()->create(['id' => $cwid, 'status' => 'active']);
        CentralCustomer::query()->create([
            'id' => $customerId,
            'central_wallet_id' => $cwid,
            'status' => 'active',
        ]);

        $order = Order::query()->create([
            'order_id' => $businessOrderId,
            'customer_id' => $customerId,
            'serial_number' => 'SN-'.$businessOrderId,
            'product_name' => 'Device',
            'device_model' => 'Model',
            'status' => 'active',
            'payment_amount' => '599.00',
            'customer_email' => 'net-auto@example.com',
            'created_by' => $agent->id,
        ]);

        $calculation = app(RefundCalculationService::class)->calculate($order, [
            'deduction_profile_key' => RefundDeductionProfile::FullRefund->value,
        ]);

        $refund = RefundRequest::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'REF-'.$businessOrderId,
            'amount' => $calculation->refundAmount,
            'refund_amount' => $calculation->refundAmount,
            'reason' => 'RdService.net auto-approval gate regression.',
            'status' => RefundStatus::Pending,
            'customer_preferred_method' => CustomerPreferredRefundMethod::Wallet,
            'requested_by' => $agent->id,
        ]);

        return app(RefundWalletAutoApprovalEvaluator::class)->evaluate($refund, $order, $calculation);
    }
}
