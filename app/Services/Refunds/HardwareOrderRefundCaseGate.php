<?php

namespace App\Services\Refunds;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use App\Services\HardwareFulfilment\HardwarePostRtoActionEligibility;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Blocks direct {@see RefundRequestService::create()} for hardware product orders unless an
 * authorized workflow supplies an internal bypass token (pre-shipment Finance, return-case online submit, etc.).
 */
final class HardwareOrderRefundCaseGate
{
    public const BYPASS_RETURN_EXCHANGE_CASE_ONLINE = 'return_exchange_case_online';

    public const BYPASS_PRE_SHIPMENT_CANCELLATION = 'pre_shipment_cancellation';

    public const BYPASS_PRE_SHIPMENT_ALLOCATION = 'pre_shipment_allocation';

    public const BYPASS_PRE_SHIPMENT_WALLET_CREDIT = 'pre_shipment_wallet_credit';

    /** @var list<string> */
    private const ALLOWED_BYPASSES = [
        self::BYPASS_RETURN_EXCHANGE_CASE_ONLINE,
        self::BYPASS_PRE_SHIPMENT_CANCELLATION,
        self::BYPASS_PRE_SHIPMENT_ALLOCATION,
        self::BYPASS_PRE_SHIPMENT_WALLET_CREDIT,
    ];

    public function isHardwareRefundOrder(Order $order): bool
    {
        if (Order::isHardwareOrderId($order->order_id)) {
            return true;
        }

        return HardwareFulfilment::query()
            ->where('support_order_id', $order->id)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function assertMayCreateRefund(Order $order, array $data): void
    {
        if (! $this->isHardwareRefundOrder($order)) {
            return;
        }

        $bypass = isset($data['hardware_refund_gate_bypass'])
            ? (string) $data['hardware_refund_gate_bypass']
            : '';

        if ($bypass !== '' && in_array($bypass, self::ALLOWED_BYPASSES, true)) {
            return;
        }

        if ($this->hasShippedFulfilment($order)) {
            return;
        }

        if ($this->cancelledPreShipmentWithReleasedSerials($order)) {
            return;
        }

        if (! $this->alreadyStoppedBeforeShipment($order)) {
            throw ValidationException::withMessages([
                'order_id' => 'This unshipped hardware order cannot take a standalone refund. '
                    .'Use Pre-Shipment Cancellation so the hardware fulfilment is cancelled and blocked together with the refund.',
            ]);
        }

        throw ValidationException::withMessages([
            'order_id' => 'Hardware product refunds cannot be created from the general refund form. '
                .'Use agent pre-shipment cancellation, a return/exchange case (receive → inspect → case refund submit), '
                .'or Finance-approved pre-shipment allocation. Agent request and Finance approval remain separate from execution.',
        ]);
    }

    /**
     * @return Collection<int, HardwareFulfilment>
     */
    private function linkedFulfilments(Order $order): Collection
    {
        $sourceId = strtoupper(trim((string) $order->order_id));

        return HardwareFulfilment::query()
            ->with(['commerceOrder', 'shipment', 'serials', 'events'])
            ->where(function ($query) use ($order, $sourceId): void {
                $query->where('support_order_id', $order->id);
                if ($sourceId !== '') {
                    $query->orWhereRaw('UPPER(source_id) = ?', [$sourceId]);
                }
            })
            ->get();
    }

    private function hasShippedFulfilment(Order $order): bool
    {
        $postRto = app(HardwarePostRtoActionEligibility::class);

        return $this->linkedFulfilments($order)->contains(
            fn (HardwareFulfilment $fulfilment): bool => $this->fulfilmentAllowsStandaloneRefund($fulfilment, $postRto),
        );
    }

    private function fulfilmentAllowsStandaloneRefund(
        HardwareFulfilment $fulfilment,
        HardwarePostRtoActionEligibility $postRto,
    ): bool {
        if (in_array($fulfilment->state, [
            HardwareFulfilmentState::Shipped,
            HardwareFulfilmentState::Synced,
            HardwareFulfilmentState::RtoClosedNoReship,
        ], true)) {
            return true;
        }

        return $postRto->qualifiesReturnedRtoForStandaloneRefund($fulfilment);
    }

    private function cancelledPreShipmentWithReleasedSerials(Order $order): bool
    {
        $fulfilments = $this->linkedFulfilments($order);
        if ($fulfilments->isEmpty()) {
            return false;
        }

        foreach ($fulfilments as $fulfilment) {
            if ($fulfilment->state !== HardwareFulfilmentState::CancelledPreShipment) {
                return false;
            }

            $fulfilment->loadMissing('serials');
            $hasAllocatedSerial = $fulfilment->serials->contains(
                static fn ($row): bool => $row->status === HardwareFulfilmentSerialStatus::Allocated,
            );
            if ($hasAllocatedSerial) {
                return false;
            }
        }

        return true;
    }

    private function alreadyStoppedBeforeShipment(Order $order): bool
    {
        $fulfilments = $this->linkedFulfilments($order);
        $blockedCommerce = CommerceOrder::query()
            ->where('support_order_id', $order->id)
            ->whereNotNull('hardware_fulfilment_blocked_at')
            ->exists();

        if ($fulfilments->isEmpty()) {
            return $blockedCommerce;
        }

        foreach ($fulfilments as $fulfilment) {
            $cancelled = $fulfilment->state === HardwareFulfilmentState::CancelledPreShipment;
            $blocked = $fulfilment->commerceOrder?->hardware_fulfilment_blocked_at !== null;
            if (! $cancelled && ! $blocked) {
                return false;
            }
        }

        return true;
    }
}
