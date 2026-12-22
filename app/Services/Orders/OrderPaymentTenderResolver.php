<?php

namespace App\Services\Orders;

use App\CentralWallet\Domain\Enums\LedgerEntryStatus;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Models\CommerceOrder;
use App\Models\Order;

/**
 * Resolves wallet vs external tender for commerce-correlated orders.
 * Stored commerce wallet amounts win; otherwise a posted Central Wallet debit
 * or a partial Cashfree/external leg is used to infer the missing wallet tender.
 */
final class OrderPaymentTenderResolver
{
    /**
     * @return array{
     *     commerce: CommerceOrder,
     *     orderTotal: float,
     *     walletTender: float,
     *     externalTender: float,
     *     splitTender: bool
     * }|null
     */
    public function resolve(Order $order, ?CommerceOrder $commerce = null): ?array
    {
        $commerce ??= $this->resolveCommerceOrder($order);
        if ($commerce === null) {
            return null;
        }

        $orderTotal = round((float) ($commerce->order_value ?? 0), 2);
        if ($orderTotal < 0.01) {
            return null;
        }

        $walletTender = round(max(0, (float) ($commerce->wallet_tender_amount ?? 0)), 2);
        $externalTender = round(max(0, $orderTotal - $walletTender), 2);

        if ($walletTender < 0.01) {
            $inferred = $this->inferMissingWalletTender($order, $commerce, $orderTotal);
            if ($inferred !== null) {
                $walletTender = $inferred['walletTender'];
                $externalTender = $inferred['externalTender'];
            }
        }

        if ($externalTender < 0.01 && $order->isCashfreeVerified()) {
            $deskCashfree = round((float) ($order->payment_amount ?? 0), 2);
            if ($deskCashfree >= 0.01) {
                $externalTender = $deskCashfree;
            }
        }

        return [
            'commerce' => $commerce,
            'orderTotal' => $orderTotal,
            'walletTender' => $walletTender,
            'externalTender' => $externalTender,
            'splitTender' => $walletTender >= 0.01 && $externalTender >= 0.01,
        ];
    }

    public function resolveCommerceOrder(Order $order): ?CommerceOrder
    {
        return CommerceOrder::query()
            ->where('support_order_id', $order->id)
            ->orWhereRaw('UPPER(source_id) = ?', [strtoupper((string) $order->order_id)])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{walletTender: float, externalTender: float}|null
     */
    private function inferMissingWalletTender(Order $order, CommerceOrder $commerce, float $orderTotal): ?array
    {
        $deskExternal = round((float) ($order->payment_amount ?? 0), 2);
        $walletDebit = $this->postedCentralWalletDebit($order);

        if ($walletDebit >= 0.01 && $walletDebit < $orderTotal - 0.009) {
            $walletTender = round(min($walletDebit, $orderTotal), 2);
            $externalTender = round(max(0, $orderTotal - $walletTender), 2);
            if ($deskExternal >= 0.01 && abs(($deskExternal + $walletTender) - $orderTotal) < 0.02) {
                $externalTender = $deskExternal;
            }

            return [
                'walletTender' => $walletTender,
                'externalTender' => $externalTender,
            ];
        }

        $paidExternal = $order->isCashfreeVerified() || $deskExternal >= 0.01;
        $commercePaid = strtolower(trim((string) ($commerce->payment_status ?? ''))) === 'paid';
        if ($paidExternal
            && $commercePaid
            && $deskExternal >= 0.01
            && $deskExternal < $orderTotal - 0.009) {
            return [
                'externalTender' => $deskExternal,
                'walletTender' => round($orderTotal - $deskExternal, 2),
            ];
        }

        return null;
    }

    private function postedCentralWalletDebit(Order $order): float
    {
        $reference = strtoupper(trim((string) $order->order_id));
        if ($reference === '') {
            return 0.0;
        }

        return round((float) CentralWalletLedgerEntry::query()
            ->whereRaw('UPPER(business_reference) = ?', [$reference])
            ->where('entry_type', LedgerEntryType::Debit->value)
            ->where('status', LedgerEntryStatus::Posted->value)
            ->sum('amount'), 2);
    }
}
