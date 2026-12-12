<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\IncidentStatus;
use App\Enums\OnlineReturnRefundAllocationStatus;
use App\Enums\RefundStatus;
use App\Enums\ReturnExchangeCaseStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\OnlineReturnRefundAllocation;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\ReturnExchangeCase;
use App\Models\Shipment;
use App\Services\AuditLogService;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Silent internal close when a hardware shipment is delivered.
 * Does not email or WhatsApp the customer.
 */
final class DeliveredHardwareIncidentAutoCloseService
{
    public const AUDIT_EVENT = 'incident.auto_closed_on_delivery';

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function closeEligibleForShipment(Shipment $shipment): int
    {
        $eligible = $this->eligibleIncidents($shipment);
        if ($eligible->isEmpty()) {
            return 0;
        }

        $order = $this->resolveOrder($shipment);
        if ($order === null) {
            return 0;
        }

        $closed = 0;
        foreach ($eligible as $incident) {
            $closed += (int) DB::transaction(function () use ($incident, $shipment, $order): int {
                $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->first();
                if ($locked === null || $this->isFinished($locked)) {
                    return 0;
                }

                $previous = $locked->status instanceof IncidentStatus
                    ? $locked->status->value
                    : (string) $locked->status;

                $updates = ['status' => IncidentStatus::Closed];
                if (Schema::hasColumn($locked->getTable(), 'closed_at')) {
                    $updates['closed_at'] = now();
                }

                $locked->forceFill($updates)->save();

                $this->auditLogService->log(
                    userId: null,
                    event: self::AUDIT_EVENT,
                    auditable: $locked,
                    oldValues: ['status' => $previous],
                    newValues: [
                        'status' => IncidentStatus::Closed->value,
                        'shipment_id' => $shipment->id,
                        'order_id' => $order->id,
                        'awb' => $shipment->awb,
                    ],
                );

                return 1;
            });
        }

        return $closed;
    }

    /**
     * @return Collection<int, Incident>
     */
    public function eligibleIncidents(Shipment $shipment): Collection
    {
        if (! $this->isDelivered($shipment)) {
            return new Collection;
        }

        $order = $this->resolveOrder($shipment);
        if ($order === null) {
            return new Collection;
        }

        $fulfilment = $this->fulfilment($shipment);
        if ($this->hasOpenRefund($order) || $this->hasActiveReturnOrRto($order, $shipment)) {
            return new Collection;
        }

        if ($this->requiresPendingRdActivation($order, $fulfilment)) {
            return new Collection;
        }

        return Incident::query()
            ->where(function ($query) use ($order): void {
                $query->where('order_id', $order->id)
                    ->orWhere('order_record_id', $order->id);
            })
            ->whereNotIn('status', [
                IncidentStatus::Closed->value,
                IncidentStatus::Resolved->value,
            ])
            ->orderBy('id')
            ->get();
    }

    private function isDelivered(Shipment $shipment): bool
    {
        return strtolower(trim((string) $shipment->provider_track_normalized)) === ShiprocketTrackNormalized::Delivered->value;
    }

    private function resolveOrder(Shipment $shipment): ?Order
    {
        $shipment->loadMissing([
            'hardwareFulfilment.supportOrder',
            'hardwareFulfilment.commerceOrder',
            'commerceOrder',
        ]);

        $fulfilment = $shipment->hardwareFulfilment;
        if ($fulfilment?->supportOrder instanceof Order) {
            return $fulfilment->supportOrder;
        }

        if ($fulfilment?->support_order_id !== null) {
            $order = Order::query()->find($fulfilment->support_order_id);
            if ($order instanceof Order) {
                return $order;
            }
        }

        $commerce = $fulfilment?->commerceOrder ?? $shipment->commerceOrder;
        if ($commerce?->support_order_id !== null) {
            return Order::query()->find($commerce->support_order_id);
        }

        return null;
    }

    private function fulfilment(Shipment $shipment): ?HardwareFulfilment
    {
        $shipment->loadMissing('hardwareFulfilment');

        return $shipment->hardwareFulfilment;
    }

    private function hasOpenRefund(Order $order): bool
    {
        return RefundRequest::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [
                RefundStatus::Pending->value,
                RefundStatus::PendingExecution->value,
                RefundStatus::Approved->value,
            ])
            ->exists();
    }

    private function hasActiveReturnOrRto(Order $order, Shipment $shipment): bool
    {
        if (ShiprocketTrackingNormalizer::indicatesRto($this->trackHaystack($shipment))
            || ShiprocketTrackingNormalizer::indicatesMisnormalizedDeliveredRaw(
                $shipment->provider_track_status,
                $shipment->last_scan_activity,
            )) {
            return true;
        }

        if (ReturnExchangeCase::query()
            ->where('order_id', $order->id)
            ->where('status', '!=', ReturnExchangeCaseStatus::Closed->value)
            ->exists()) {
            return true;
        }

        return OnlineReturnRefundAllocation::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [
                OnlineReturnRefundAllocationStatus::PendingFinanceReview->value,
                OnlineReturnRefundAllocationStatus::Approved->value,
            ])
            ->exists();
    }

    private function trackHaystack(Shipment $shipment): string
    {
        return strtolower(trim(implode(' ', array_filter([
            (string) $shipment->provider_track_status,
            (string) $shipment->last_scan_activity,
        ], static fn (string $part): bool => trim($part) !== ''))));
    }

    /**
     * Combo / service orders wait for a service reference. Pure hardware does not.
     */
    private function requiresPendingRdActivation(Order $order, ?HardwareFulfilment $fulfilment): bool
    {
        if (filled(trim((string) ($order->transaction_id ?? '')))) {
            return false;
        }

        if ($this->hasBundledRdService($fulfilment)) {
            return true;
        }

        return ! Order::isHardwareOrderId((string) $order->order_id);
    }

    private function hasBundledRdService(?HardwareFulfilment $fulfilment): bool
    {
        if ($fulfilment === null) {
            return false;
        }

        $fulfilment->loadMissing('commerceOrder.items');
        $items = $fulfilment->commerceOrder?->items;
        if ($items === null) {
            return false;
        }

        return $items->contains(function (CommerceOrderItem $item): bool {
            return (int) ($item->rdserviceid ?? 0) > 0;
        });
    }

    private function isFinished(Incident $incident): bool
    {
        $status = $incident->status;

        return $status === IncidentStatus::Closed || $status === IncidentStatus::Resolved;
    }
}
