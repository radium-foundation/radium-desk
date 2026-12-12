<?php

namespace Tests\Feature\Refunds;

use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Enums\ApprovedRefundMethod;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\RefundDifferenceReason;
use App\Enums\RefundStatus;
use App\Events\Finance\RefundCompleted;
use App\Jobs\Refunds\RefundCompletionFollowUpJob;
use App\Models\AuditLog;
use App\Services\RefundRequestService;
use App\Services\Refunds\RefundExecutorResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Refunds\Support\WalletAutoApprovalTestCase;

class RefundWalletAutoApprovalAutoExecuteTest extends WalletAutoApprovalTestCase
{
    protected function enableAutoExecutePilotConfig(): void
    {
        $this->enablePilotConfig();
        config(['refunds.wallet_auto_approval.auto_execute' => true]);
        config([
            'rdservice_in.wallet_refund_credit_enabled' => true,
            'order_lookup.spokes.rdservice_in.enabled' => true,
            'order_lookup.spokes.rdservice_in.base_url' => 'https://rdservice.in.test',
            'order_lookup.spokes.rdservice_in.token' => 'desk-rdservice-wallet-token',
            'order_lookup.spokes.rdservice_in.connect_timeout_seconds' => 3,
            'order_lookup.spokes.rdservice_in.timeout_seconds' => 8,
        ]);
    }

    private function fakeRdServiceInWalletCredit(): void
    {
        Http::fake([
            'https://rdservice.in.test/api/integrations/v1/wallet-refunds' => Http::response([
                'status' => 201,
                'message' => 'Central Wallet audit recorded',
                'data' => [
                    'wallet_transaction_id' => 92001,
                    'wallet_reference' => 'CW:92001',
                    'credit' => '1500.00',
                    'currency' => 'INR',
                    'balance' => '1500.00',
                    'destination' => 'central_wallet',
                ],
            ], 201),
        ]);
    }

    public function test_auto_execute_false_leaves_eligible_wallet_refund_at_pending_execution(): void
    {
        $this->enablePilotConfig();
        config(['refunds.wallet_auto_approval.auto_execute' => false]);

        [$agent, $order] = $this->bindOrder('RD3439101', '1500.00');

        $refund = app(RefundRequestService::class)->create(
            $agent,
            $this->fullRefundPayload($order),
            Request::create('/'),
        );

        $this->assertSame(RefundStatus::PendingExecution, $refund->status);
        $this->assertSame(0, CentralWalletLedgerEntry::query()->count());
        $this->assertNull($refund->executed_at);
    }

    public function test_auto_execute_completes_eligible_wallet_refund_and_credits_central_wallet(): void
    {
        $this->enableAutoExecutePilotConfig();
        $this->fakeRdServiceInWalletCredit();
        Event::fake([RefundCompleted::class]);
        Bus::fake([RefundCompletionFollowUpJob::class]);

        [$agent, $order] = $this->bindOrder('RD3439102', '1500.00');

        $refund = app(RefundRequestService::class)->create(
            $agent,
            $this->fullRefundPayload($order),
            Request::create('/'),
        );

        $refund->refresh();
        $this->assertSame(RefundStatus::Completed, $refund->status);
        $this->assertSame(ApprovedRefundMethod::Wallet, $refund->approved_refund_method);
        $this->assertSame($agent->id, $refund->executed_by);
        $this->assertNotNull($refund->executed_at);
        $this->assertSame(1, CentralWalletLedgerEntry::query()->count());

        $completedAudit = AuditLog::query()
            ->where('auditable_id', $refund->id)
            ->where('event', 'refund.completed')
            ->first();
        $this->assertNotNull($completedAudit);
        $this->assertSame('auto', $completedAudit->new_values['execution_source'] ?? null);

        Event::assertDispatched(RefundCompleted::class);
        Bus::assertDispatched(RefundCompletionFollowUpJob::class, function (RefundCompletionFollowUpJob $job) use ($refund, $agent): bool {
            return $job->refundId === $refund->id && $job->actorUserId === $agent->id;
        });
    }

    public function test_auto_execute_failure_leaves_refund_pending_execution_and_audits_failure(): void
    {
        $this->enableAutoExecutePilotConfig();

        $this->mock(RefundExecutorResolver::class, function ($mock): void {
            $mock->shouldReceive('execute')
                ->once()
                ->andThrow(ValidationException::withMessages([
                    'refund' => 'Simulated wallet credit failure.',
                ]));
        });

        [$agent, $order] = $this->bindOrder('RD3439103', '1400.00');

        $refund = app(RefundRequestService::class)->create(
            $agent,
            $this->fullRefundPayload($order),
            Request::create('/'),
        );

        $refund->refresh();
        $this->assertSame(RefundStatus::PendingExecution, $refund->status);
        $this->assertNull($refund->executed_at);

        $failureAudit = AuditLog::query()
            ->where('auditable_id', $refund->id)
            ->where('event', 'refund.auto_execute_failed')
            ->first();
        $this->assertNotNull($failureAudit);
        $this->assertStringContainsString('Simulated wallet credit failure', (string) ($failureAudit->new_values['error'] ?? ''));
    }

    public function test_opm_preference_is_never_auto_executed_even_when_auto_execute_enabled(): void
    {
        $this->enableAutoExecutePilotConfig();

        [$agent, $order] = $this->bindOrder('RD3439104', '900.00');
        $payload = $this->fullRefundPayload($order);
        $payload['customer_preferred_method'] = CustomerPreferredRefundMethod::Opm->value;

        $refund = app(RefundRequestService::class)->create($agent, $payload, Request::create('/'));

        $this->assertSame(RefundStatus::Pending, $refund->status);
        $this->assertSame(0, CentralWalletLedgerEntry::query()->count());
    }

    public function test_partial_refund_is_not_auto_executed_when_auto_execute_enabled(): void
    {
        $this->enableAutoExecutePilotConfig();

        [$agent, $order] = $this->bindOrder('RD3439105', '2000.00');
        $payload = $this->fullRefundPayload($order);
        $payload['amount'] = 1500;
        $payload['partial_difference_reason'] = RefundDifferenceReason::PartialRefund->value;

        $refund = app(RefundRequestService::class)->create($agent, $payload, Request::create('/'));

        $this->assertSame(RefundStatus::Pending, $refund->status);
    }

    public function test_amount_above_cap_is_not_auto_executed_when_auto_execute_enabled(): void
    {
        $this->enableAutoExecutePilotConfig();

        [$agent, $order] = $this->bindOrder('RD3439106', '2500.00');

        $refund = app(RefundRequestService::class)->create(
            $agent,
            $this->fullRefundPayload($order),
            Request::create('/'),
        );

        $this->assertSame(RefundStatus::Pending, $refund->status);
    }
}