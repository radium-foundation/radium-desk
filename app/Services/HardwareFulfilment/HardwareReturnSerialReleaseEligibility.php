<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\RefundStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\RefundRequest;
use App\Models\Shipment;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Illuminate\Support\Collection;

/**
 * A fulfilment can receive a return when it still holds an allocated serial
 * and the unit is not in a live customer delivery.
 */
final class HardwareReturnSerialReleaseEligibility
{
    public const UNSHIPPED = 'unshipped';

    public const RTO = 'rto';

    public const UNDELIVERED = 'undelivered';

    public const REFUNDED = 'refunded';

    public const CANCELED_AWB = 'canceled_awb';

    public function isEligible(HardwareFulfilment $fulfilment): bool
    {
        return $this->code($fulfilment) !== null;
    }

    public function code(HardwareFulfilment $fulfilment): ?string
    {
        if ($this->allocatedSerials($fulfilment)->isEmpty()) {
            return null;
        }

        if ($this->isRefunded($fulfilment)) {
            return self::REFUNDED;
        }

        $shipment = $this->shipment($fulfilment);
        $haystack = $this->trackHaystack($shipment);
        $normalized = strtolower(trim((string) ($shipment?->provider_track_normalized ?? '')));

        if ($normalized === ShiprocketTrackNormalized::Rto->value || ShiprocketTrackingNormalizer::indicatesRto($haystack)) {
            return self::RTO;
        }

        if ($normalized === ShiprocketTrackNormalized::Ndr->value || ShiprocketTrackingNormalizer::indicatesNonDelivery($haystack)) {
            return self::UNDELIVERED;
        }

        if ($this->isCanceledAwb($fulfilment, $shipment, $haystack)) {
            return self::CANCELED_AWB;
        }

        if ($this->hasNoAwb($fulfilment, $shipment)) {
            return self::UNSHIPPED;
        }

        return null;
    }

    /**
     * @return Collection<int, HardwareFulfilmentSerial>
     */
    public function allocatedSerials(HardwareFulfilment $fulfilment): Collection
    {
        $serials = $fulfilment->relationLoaded('serials')
            ? $fulfilment->serials
            : $fulfilment->serials()->get();

        return $serials
            ->filter(function (HardwareFulfilmentSerial $row): bool {
                return $row->status === HardwareFulfilmentSerialStatus::Allocated
                    && $row->inventory_serial_id !== null;
            })
            ->values();
    }

    private function isRefunded(HardwareFulfilment $fulfilment): bool
    {
        $fulfilment->loadMissing('commerceOrder');
        $payment = strtolower(trim((string) ($fulfilment->commerceOrder?->payment_status ?? '')));
        if (in_array($payment, ['refunded', 'partially_refunded', 'partial_refund', 'refund'], true)) {
            return true;
        }

        if ($fulfilment->support_order_id === null) {
            return false;
        }

        return RefundRequest::query()
            ->where('order_id', $fulfilment->support_order_id)
            ->whereIn('status', [
                RefundStatus::Completed->value,
                RefundStatus::Closed->value,
                RefundStatus::Approved->value,
            ])
            ->exists();
    }

    private function isCanceledAwb(HardwareFulfilment $fulfilment, ?Shipment $shipment, string $haystack): bool
    {
        if (str_contains($haystack, 'cancel')) {
            return true;
        }

        $hadAwb = $fulfilment->awb_assigned_at !== null || $shipment?->awb_assigned_at !== null;

        return $hadAwb && $this->hasNoAwb($fulfilment, $shipment);
    }

    private function hasNoAwb(HardwareFulfilment $fulfilment, ?Shipment $shipment): bool
    {
        foreach ([$fulfilment->awb, $fulfilment->provider_awb, $shipment?->awb] as $awb) {
            if (trim((string) $awb) !== '') {
                return false;
            }
        }

        return true;
    }

    private function shipment(HardwareFulfilment $fulfilment): ?Shipment
    {
        $fulfilment->loadMissing('shipment');
        if ($fulfilment->shipment !== null) {
            return $fulfilment->shipment;
        }

        if ($fulfilment->shipment_id === null) {
            return null;
        }

        return Shipment::query()->find($fulfilment->shipment_id);
    }

    private function trackHaystack(?Shipment $shipment): string
    {
        if ($shipment === null) {
            return '';
        }

        return strtolower(trim(implode(' ', array_filter([
            (string) $shipment->provider_track_status,
            (string) $shipment->last_scan_activity,
            (string) $shipment->provider_track_normalized,
        ], static fn (string $part): bool => trim($part) !== ''))));
    }
}
