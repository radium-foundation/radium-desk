<?php

namespace Tests\Feature\PreShipmentCancellation;

use App\CentralWallet\Domain\Enums\LedgerEntryStatus;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Enums\ApprovedRefundMethod;
use App\Enums\CommerceOrderStatus;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\HardwareFulfilmentState;
use App\Enums\PreShipmentCancellationOrderFamily;
use App\Enums\PreShipmentCancellationServiceCaseSyncStatus;
use App\Enums\PreShipmentCancellationStatus;
use App\Enums\RefundStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\InventoryBranch;
use App\Models\Order;
use App\Models\PreShipmentCancellationRequest;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Orders\OrderPaymentBreakdownResolver;
use App\Services\PreShipmentCancellation\PreShipmentCancellationRefundLinkService;
use App\Services\RefundCalculationService;
use App\Services\RefundRequestService;
use App\Support\PreShipmentCancellation\PreShipmentCancellationOperatorMetadata;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SplitTenderWalletRefundCapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        config(['pre_shipment_cancellation.enabled' => true]);
    }

    public function test_breakdown_infers_split_tender_from_central_wallet_debit_when_wallet_column_is_null(): void
    {
        [, $order] = $this->splitTenderFixtures(withWalletDebit: true);

        $breakdown = app(OrderPaymentBreakdownResolver::class)->resolve($order);

        $this->assertSame(599.0, $breakdown->orderTotal);
        $this->assertSame(100.0, $breakdown->externalTender);
        $this->assertSame(499.0, $breakdown->walletTender);
        $this->assertTrue($breakdown->splitTender);
        $this->assertSame(599.0, $breakdown->maximumRefundable);
    }

    public function test_breakdown_infers_split_tender_from_partial_cashfree_leg_when_wallet_column_is_null(): void
    {
        [, $order] = $this->splitTenderFixtures(withWalletDebit: false);

        $breakdown = app(OrderPaymentBreakdownResolver::class)->resolve($order);

        $this->assertSame(599.0, $breakdown->orderTotal);
        $this->assertSame(100.0, $breakdown->externalTender);
        $this->assertSame(499.0, $breakdown->walletTender);
        $this->assertTrue($breakdown->splitTender);
        $this->assertSame(599.0, $breakdown->maximumRefundable);
    }

    public function test_refund_calculation_allows_full_combined_wallet_amount_and_rejects_over_cap(): void
    {
        [, $order] = $this->splitTenderFixtures(withWalletDebit: false);
        $calculator = app(RefundCalculationService::class);

        $allowed = $calculator->calculate($order, [
            'deduction_profile_key' => 'full_refund',
            'refund_amount' => 599,
        ]);
        $calculator->assertValid($allowed);
        $this->assertSame(599.0, $allowed->totalPaidAmount);
        $this->assertSame(599.0, $allowed->maximumRefundable);

        $overCap = $calculator->calculate($order, [
            'deduction_profile_key' => 'full_refund',
            'refund_amount' => 600,
        ]);

        try {
            $calculator->assertValid($overCap);
            $this->fail('Refunds above the combined paid total must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Refund amount cannot exceed the maximum refundable amount.',
                $exception->errors()['refund_amount'][0] ?? null,
            );
        }
    }

    public function test_pre_shipment_wallet_link_creates_599_wallet_refund_request(): void
    {
        [$actor, $order, $commerce] = $this->splitTenderFixtures(withWalletDebit: true);
        $case = $this->stuckWalletCancellation($actor, $order, $commerce);

        $refund = app(PreShipmentCancellationRefundLinkService::class)->approveAndLink(
            $actor,
            $case,
            Request::create('/', 'POST'),
        );

        $this->assertSame(599.0, (float) $refund->refund_amount);
        $this->assertSame(CustomerPreferredRefundMethod::Wallet, $refund->customer_preferred_method);
        $this->assertSame(RefundStatus::Pending, $refund->status);
        $this->assertSame($refund->id, $case->fresh()->refund_request_id);
        $this->assertSame(PreShipmentCancellationStatus::Completed, $case->fresh()->status);
    }

    public function test_opm_cashfree_refund_cannot_exceed_the_cashfree_leg(): void
    {
        [$actor, $order] = $this->splitTenderFixtures(withWalletDebit: false);
        $refunds = app(RefundRequestService::class);
        $http = Request::create('/', 'POST');

        try {
            $refunds->create($actor, [
                'order_id' => $order->id,
                'reason' => 'Split tender OPM over-refund.',
                'remarks' => 'Attempt to send the combined amount to Cashfree.',
                'amount' => 599,
                'deduction_profile_key' => 'full_refund',
                'customer_preferred_method' => CustomerPreferredRefundMethod::Opm->value,
                'communication_channels' => [],
                'hardware_refund_gate_bypass' => 'pre_shipment_cancellation',
            ], $http);
            $this->fail('OPM refund create must not exceed the Cashfree leg.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Cashfree/OPM refund cannot exceed the external payment leg.',
                $exception->errors()['refund_amount'][0] ?? null,
            );
        }

        $walletRefund = $refunds->create($actor, [
            'order_id' => $order->id,
            'reason' => 'Split tender wallet credit.',
            'remarks' => 'Credit the combined paid amount to wallet.',
            'amount' => 599,
            'deduction_profile_key' => 'full_refund',
            'customer_preferred_method' => CustomerPreferredRefundMethod::Wallet->value,
            'communication_channels' => [],
            'hardware_refund_gate_bypass' => 'pre_shipment_cancellation',
        ], $http);

        try {
            $refunds->approve($walletRefund, $actor, [
                'approved_refund_method' => ApprovedRefundMethod::Cashfree->value,
                'deduction_profile_key' => 'full_refund',
                'refund_amount' => 599,
            ], $http);
            $this->fail('Cashfree approval must not exceed the Cashfree leg.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Cashfree/OPM refund cannot exceed the external payment leg.',
                $exception->errors()['refund_amount'][0] ?? null,
            );
        }

        $this->assertSame(0, RefundRequest::query()->where('approved_refund_method', ApprovedRefundMethod::Cashfree)->count());
        $this->assertSame(RefundStatus::Pending, $walletRefund->fresh()->status);
    }

    /**
     * @return array{0: User, 1: Order, 2: CommerceOrder}
     */
    private function splitTenderFixtures(bool $withWalletDebit): array
    {
        $actor = User::factory()->create();
        $actor->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        $orderId = 'RBP'.random_int(920000, 929999);
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'Radium Device',
            'device_model' => 'Model X',
            'status' => 'active',
            'payment_amount' => 100,
            'payment_method' => 'UPI',
            'cashfree_payment_id' => 'cf_test_'.$orderId,
            'created_by' => $actor->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'psc-split-'.$order->id,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'order_value' => 599,
            'wallet_tender_amount' => null,
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        $branch = InventoryBranch::query()->create([
            'code' => 'BR-SPLIT-'.random_int(100, 999),
            'name' => 'Split Branch',
            'is_active' => true,
        ]);
        HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::CancelledPreShipment,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);

        if ($withWalletDebit) {
            $walletId = (string) Str::uuid();
            CentralWallet::query()->create(['id' => $walletId, 'status' => 'active']);
            CentralWalletLedgerEntry::query()->create([
                'central_wallet_id' => $walletId,
                'entry_type' => LedgerEntryType::Debit,
                'amount' => 499,
                'currency' => 'INR',
                'status' => LedgerEntryStatus::Posted,
                'source_system' => 'radiumbox',
                'source_reference' => $orderId,
                'correlation_id' => (string) Str::uuid(),
                'business_reference' => $orderId,
                'posted_at' => now(),
            ]);
        }

        return [$actor, $order, $commerce];
    }

    private function stuckWalletCancellation(User $actor, Order $order, CommerceOrder $commerce): PreShipmentCancellationRequest
    {
        return PreShipmentCancellationRequest::query()->create([
            'reference_no' => 'PSC-20261222-0001',
            'order_id' => $order->id,
            'commerce_order_id' => $commerce->id,
            'source_id' => strtoupper((string) $order->order_id),
            'order_family' => PreShipmentCancellationOrderFamily::Rbp,
            'status' => PreShipmentCancellationStatus::FinanceApproved,
            'sub_status' => 'refund_auto_link_failed',
            'blocker_reason' => PreShipmentCancellationOperatorMetadata::encode('wallet', null),
            'cancellation_reason' => 'Customer cancelled before shipment.',
            'submitted_by_user_id' => $actor->id,
            'order_total_amount' => 599,
            'wallet_tender_amount' => 0,
            'external_tender_amount' => 599,
            'already_refunded_amount' => 0,
            'maximum_refundable_amount' => 599,
            'requested_refund_amount' => 599,
            'split_tender' => false,
            'execution_hold' => false,
            'execution_hold_reason' => 'Refund amount cannot exceed the maximum refundable amount.',
            'idempotency_key' => 'psc-stuck-'.$order->id,
            'service_case_sync_status' => PreShipmentCancellationServiceCaseSyncStatus::Succeeded,
            'committed_at' => now(),
        ]);
    }
}
