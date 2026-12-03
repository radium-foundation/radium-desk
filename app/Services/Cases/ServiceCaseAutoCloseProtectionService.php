<?php

namespace App\Services\Cases;

use App\Enums\HardwareFulfilmentState;
use App\Enums\OnlineReturnRefundAllocationStatus;
use App\Enums\OutboxEventStatus;
use App\Enums\PosReturnRefundRequestStatus;
use App\Enums\RefundStatus;
use App\Enums\ReturnExchangeCaseStatus;
use App\Enums\StatutoryInvoiceStatus;
use App\Enums\WaitingReason;
use App\Models\Incident;
use App\Services\SerialValidation\SerialPlaceholderService;
use App\Services\StatutoryInvoice\ServiceStatutoryInvoiceMintOutboxWriter;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reproduces the P-30-110 protected-exception checks.
 *
 * A missing related row is not a blocker. An unknown status, a missing order,
 * or a failed read is unreliable and must fail closed.
 */
class ServiceCaseAutoCloseProtectionService
{
    public const BLOCK_REFUND = 'pending_refund_wallet_or_return';

    public const BLOCK_MINT = 'unresolved_statutory_invoice_mint';

    public const BLOCK_HARDWARE = 'non_terminal_hardware_fulfilment';

    public const BLOCK_SERIAL = 'pending_serial';

    public const BLOCK_HOLD = 'active_business_hold';

    /**
     * Wallet-refund migrations in these states are finished. Reconciled rows
     * are not pending blockers. Every other known state still is.
     *
     * @var list<string>
     */
    private const SETTLED_WALLET_MIGRATION_STATUSES = [
        'reconciled',
        'compensated',
        'reversed',
    ];

    public function __construct(
        private readonly SerialPlaceholderService $serialPlaceholderService,
    ) {}

    public function evaluate(Incident $incident, bool $lock = false): ServiceCaseProtectionDecision
    {
        try {
            $orderId = $incident->order_record_id ?? $incident->order_id;

            if ($orderId === null) {
                return ServiceCaseProtectionDecision::unreliable('missing_order_link');
            }

            $order = $this->applyLock(
                DB::table('orders')->where('id', $orderId),
                $lock,
            )->first(['id', 'order_id', 'serial_number']);

            if ($order === null) {
                return ServiceCaseProtectionDecision::unreliable('missing_order_row');
            }

            $blockers = [];

            $refund = $this->refundBlocker((int) $incident->id, (int) $order->id, $order->order_id, $lock);

            if ($refund === null) {
                return ServiceCaseProtectionDecision::unreliable('ambiguous_refund_or_wallet');
            }

            if ($refund) {
                $blockers[] = self::BLOCK_REFUND;
            }

            if ($this->mintBlocked((int) $order->id, $lock)) {
                $blockers[] = self::BLOCK_MINT;
            }

            $hardware = $this->hardwareBlocker((int) $order->id, $lock);

            if ($hardware === null) {
                return ServiceCaseProtectionDecision::unreliable('ambiguous_hardware_fulfilment');
            }

            if ($hardware) {
                $blockers[] = self::BLOCK_HARDWARE;
            }

            if ($this->serialBlocked((int) $incident->id, $order->serial_number, $lock)) {
                $blockers[] = self::BLOCK_SERIAL;
            }

            if ($this->holdBlocked((int) $incident->id, $lock)) {
                $blockers[] = self::BLOCK_HOLD;
            }

            return $blockers === []
                ? ServiceCaseProtectionDecision::clear()
                : ServiceCaseProtectionDecision::blocked($blockers);
        } catch (Throwable $exception) {
            return ServiceCaseProtectionDecision::unreliable($exception::class);
        }
    }

    private function refundBlocker(int $incidentId, int $orderId, mixed $businessOrderId, bool $lock): ?bool
    {
        $refundStatuses = $this->applyLock(
            DB::table('refund_requests')
                ->whereNull('deleted_at')
                ->where(function (Builder $query) use ($incidentId, $orderId): void {
                    $query->where('incident_id', $incidentId)
                        ->orWhere('order_id', $orderId);
                }),
            $lock,
        )->pluck('status');

        foreach ($refundStatuses as $status) {
            $decision = $this->classifyRefundStatus($status);

            if ($decision === null) {
                return null;
            }

            if ($decision) {
                return true;
            }
        }

        $allocationStatuses = $this->applyLock(
            DB::table('online_return_refund_allocations')->where('order_id', $orderId),
            $lock,
        )->pluck('status');

        foreach ($allocationStatuses as $status) {
            if (! is_string($status) || OnlineReturnRefundAllocationStatus::tryFrom($status) === null) {
                return null;
            }

            if ($status === OnlineReturnRefundAllocationStatus::PendingFinanceReview->value) {
                return true;
            }
        }

        $returnStatuses = $this->applyLock(
            DB::table('return_exchange_cases')->where('order_id', $orderId),
            $lock,
        )->pluck('status');

        foreach ($returnStatuses as $status) {
            if (! is_string($status) || ReturnExchangeCaseStatus::tryFrom($status) === null) {
                return null;
            }

            if ($status !== ReturnExchangeCaseStatus::Closed->value) {
                return true;
            }
        }

        $posPending = $this->applyLock(
            DB::table('pos_return_refund_requests as pos_refunds')
                ->leftJoin('return_exchange_cases as return_cases', 'return_cases.id', '=', 'pos_refunds.return_exchange_case_id')
                ->leftJoin('inventory_sales as sales', 'sales.id', '=', 'pos_refunds.inventory_sale_id')
                ->where(function (Builder $query) use ($orderId): void {
                    $query->where('return_cases.order_id', $orderId)
                        ->orWhere('sales.support_order_id', $orderId);
                }),
            $lock,
        )->pluck('pos_refunds.status');

        foreach ($posPending as $status) {
            if (! is_string($status) || PosReturnRefundRequestStatus::tryFrom($status) === null) {
                return null;
            }

            if ($status === PosReturnRefundRequestStatus::PendingFinanceReview->value) {
                return true;
            }
        }

        if (is_string($businessOrderId) && $businessOrderId !== '') {
            $migrationStatuses = $this->applyLock(
                DB::table('central_wallet_refund_migrations')->where('order_number', $businessOrderId),
                $lock,
            )->pluck('status');

            foreach ($migrationStatuses as $status) {
                if (! is_string($status)) {
                    return null;
                }

                if (in_array($status, self::SETTLED_WALLET_MIGRATION_STATUSES, true)) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    private function classifyRefundStatus(mixed $status): ?bool
    {
        if (! is_string($status) || RefundStatus::tryFrom($status) === null) {
            return null;
        }

        return in_array($status, [
            RefundStatus::Pending->value,
            RefundStatus::PendingExecution->value,
        ], true);
    }

    private function mintBlocked(int $orderId, bool $lock): bool
    {
        $unresolved = $this->applyLock(
            DB::table('outbox_events')
                ->where('event_type', ServiceStatutoryInvoiceMintOutboxWriter::EVENT_TYPE)
                ->where('aggregate_type', ServiceStatutoryInvoiceMintOutboxWriter::AGGREGATE_TYPE)
                ->where('aggregate_id', $orderId)
                ->whereIn('status', [
                    OutboxEventStatus::Failed->value,
                    OutboxEventStatus::Pending->value,
                    OutboxEventStatus::Processing->value,
                ]),
            $lock,
        )->exists();

        if (! $unresolved) {
            return false;
        }

        $issued = $this->applyLock(
            DB::table('statutory_invoices')
                ->where('support_order_id', $orderId)
                ->where('status', StatutoryInvoiceStatus::Issued->value),
            $lock,
        )->exists();

        return ! $issued;
    }

    private function hardwareBlocker(int $orderId, bool $lock): ?bool
    {
        $states = $this->applyLock(
            DB::table('hardware_fulfilments')->where('support_order_id', $orderId),
            $lock,
        )->pluck('state');

        $blocked = false;

        foreach ($states as $state) {
            if (! is_string($state)) {
                return null;
            }

            $known = HardwareFulfilmentState::tryFrom($state);

            if ($known === null) {
                return null;
            }

            if (! $known->isTerminal()) {
                $blocked = true;
            }
        }

        return $blocked;
    }

    private function serialBlocked(int $incidentId, mixed $serial, bool $lock): bool
    {
        if ($this->serialPlaceholderService->isPlaceholder(is_string($serial) ? $serial : null)) {
            return true;
        }

        return $this->applyLock(
            DB::table('incident_waiting_states')
                ->where('incident_id', $incidentId)
                ->whereNull('cleared_at')
                ->where('waiting_reason', WaitingReason::SerialNumber->value),
            $lock,
        )->exists();
    }

    private function holdBlocked(int $incidentId, bool $lock): bool
    {
        return $this->applyLock(
            DB::table('business_holds')
                ->where('incident_id', $incidentId)
                ->whereNull('cleared_at'),
            $lock,
        )->exists();
    }

    private function applyLock(Builder $query, bool $lock): Builder
    {
        if (! $lock) {
            return $query;
        }

        return $query->lockForUpdate();
    }
}
