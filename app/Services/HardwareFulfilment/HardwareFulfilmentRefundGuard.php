<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentState;
use App\Enums\RefundStatus;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fail-closed stop for forward hardware fulfilment and shipping.
 * Pre-shipment cancellation and active or terminal-success refunds block the action.
 * Rejected, revoked, and cancelled refunds do not.
 */
final class HardwareFulfilmentRefundGuard
{
    /**
     * @return list<string>
     */
    public static function blockingStatusValues(): array
    {
        return array_values(array_map(
            static fn (RefundStatus $status): string => $status->value,
            array_filter(
                RefundStatus::cases(),
                static fn (RefundStatus $status): bool => $status->blocksHardwareFulfilment(),
            ),
        ));
    }

    public static function assertForwardActionAllowed(HardwareFulfilment $fulfilment): void
    {
        $fresh = $fulfilment->fresh(['commerceOrder']) ?? $fulfilment;
        $commerce = $fresh->commerceOrder;
        if ($commerce !== null) {
            $commerce = $commerce->fresh() ?? $commerce;
            $fresh->setRelation('commerceOrder', $commerce);
        }

        if ($fresh->state?->isPostRtoResolution() === true) {
            throw ValidationException::withMessages([
                'fulfilment' => 'This RTO fulfilment is closed. Forward hardware actions are blocked.',
            ]);
        }

        $preShipmentStopped = $fresh->state === HardwareFulfilmentState::CancelledPreShipment
            || ($commerce !== null && $commerce->hardware_fulfilment_blocked_at !== null);
        $refund = self::blockingRefund($fresh);

        if (! $preShipmentStopped && $refund === null) {
            return;
        }

        throw self::stopException($preShipmentStopped, $refund);
    }

    public static function assertCommerceOrderOpenForFulfilment(CommerceOrder $order): void
    {
        $fresh = $order->fresh() ?? $order;
        $refund = null;
        if ($fresh->support_order_id !== null) {
            $refund = self::blockingRefundForOrderId((int) $fresh->support_order_id);
        }

        if ($fresh->hardware_fulfilment_blocked_at === null && $refund === null) {
            return;
        }

        throw self::stopException($fresh->hardware_fulfilment_blocked_at !== null, $refund);
    }

    public static function excludeFulfilmentsWithBlockingRefund(Builder $query): void
    {
        $statuses = self::blockingStatusValues();
        if ($statuses === []) {
            return;
        }

        // Three index probes instead of one OR of correlated EXISTS. The source-id
        // arm materialises blocking order ids once; UPPER() is not re-scanned per
        // fulfilment against the orders table.
        $query->whereNotExists(function ($sub) use ($statuses): void {
            $sub->selectRaw('1')
                ->from('refund_requests as rr')
                ->whereColumn('rr.order_id', 'hardware_fulfilments.support_order_id')
                ->whereIn('rr.status', $statuses);
        });

        $query->whereNotExists(function ($sub) use ($statuses): void {
            $sub->selectRaw('1')
                ->from('commerce_orders as co_block')
                ->whereColumn('co_block.id', 'hardware_fulfilments.commerce_order_id')
                ->whereExists(function ($refund) use ($statuses): void {
                    $refund->selectRaw('1')
                        ->from('refund_requests as rr')
                        ->whereColumn('rr.order_id', 'co_block.support_order_id')
                        ->whereIn('rr.status', $statuses);
                });
        });

        $query->whereNotExists(function ($sub) use ($statuses): void {
            $blockedSources = DB::table('orders as ord_block')
                ->join('refund_requests as rr', 'rr.order_id', '=', 'ord_block.id')
                ->whereIn('rr.status', $statuses)
                ->whereNotNull('ord_block.order_id')
                ->selectRaw('DISTINCT UPPER(ord_block.order_id) as blocked_source');

            $sub->selectRaw('1')
                ->fromSub($blockedSources, 'blocked_refund_sources')
                ->whereRaw('blocked_refund_sources.blocked_source = UPPER(hardware_fulfilments.source_id)');
        });
    }

    public static function blockingRefund(HardwareFulfilment $fulfilment): ?RefundRequest
    {
        $statuses = self::blockingStatusValues();
        if ($statuses === []) {
            return null;
        }

        $orderIds = [];
        if ($fulfilment->support_order_id !== null) {
            $orderIds[] = (int) $fulfilment->support_order_id;
        }
        $commerceSupportId = $fulfilment->commerceOrder?->support_order_id;
        if ($commerceSupportId !== null) {
            $orderIds[] = (int) $commerceSupportId;
        }
        $orderIds = array_values(array_unique($orderIds));
        $sourceId = strtoupper(trim((string) $fulfilment->source_id));

        if ($orderIds === [] && $sourceId === '') {
            return null;
        }

        return RefundRequest::query()
            ->whereIn('status', $statuses)
            ->where(function ($query) use ($orderIds, $sourceId): void {
                if ($orderIds !== []) {
                    $query->whereIn('order_id', $orderIds);
                }
                if ($sourceId !== '') {
                    $method = $orderIds === [] ? 'whereExists' : 'orWhereExists';
                    $query->{$method}(function ($sub) use ($sourceId): void {
                        $sub->selectRaw('1')
                            ->from('orders')
                            ->whereColumn('orders.id', 'refund_requests.order_id')
                            ->whereRaw('UPPER(orders.order_id) = ?', [$sourceId]);
                    });
                }
            })
            ->orderByDesc('id')
            ->first();
    }

    public static function blockingRefundForOrderId(int $orderId): ?RefundRequest
    {
        $statuses = self::blockingStatusValues();
        if ($statuses === [] || $orderId < 1) {
            return null;
        }

        return RefundRequest::query()
            ->where('order_id', $orderId)
            ->whereIn('status', $statuses)
            ->orderByDesc('id')
            ->first();
    }

    private static function stopException(bool $preShipmentStopped, ?RefundRequest $refund): ValidationException
    {
        $parts = [];
        if ($preShipmentStopped) {
            $parts[] = 'a pre-shipment cancellation';
        }
        if ($refund !== null) {
            $parts[] = 'refund '.self::refundReference($refund).' ('.self::refundStatusValue($refund).')';
        }

        $message = 'Hardware fulfilment is stopped by '.implode(' and ', $parts).'. Forward fulfilment and shipping are blocked.';

        return ValidationException::withMessages([
            'fulfilment' => $message,
            'commerce_order' => $message,
            'error_code' => $refund !== null
                ? 'hardware_fulfilment_blocked_refund'
                : 'hardware_fulfilment_blocked_preship_cancel',
        ]);
    }

    private static function refundReference(RefundRequest $refund): string
    {
        $reference = trim((string) $refund->reference_no);

        return $reference !== '' ? $reference : '#'.$refund->id;
    }

    private static function refundStatusValue(RefundRequest $refund): string
    {
        $status = $refund->status;

        return $status instanceof RefundStatus ? $status->value : (string) $status;
    }
}
