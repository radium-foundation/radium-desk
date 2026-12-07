<?php

namespace App\Support\HardwareFulfilment;

use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareReviewFollowupStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\HardwareFulfilment;
use App\Models\HardwareReviewFollowup;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentOperationalRow;
use App\Services\HardwareFulfilment\Data\HardwareShipmentReadiness;
use App\Support\AppDateFormatter;

/**
 * Five-step shipment strip for Customer 360. Uses stored fulfilment data only.
 */
final class HardwareShipmentJourneyPresenter
{
    /**
     * @return array{steps: list<array<string, mixed>>}
     */
    public function fromOrder(Order $order): array
    {
        return $this->compose(
            orderedDetail: AppDateFormatter::datetime($order->created_at) ?? 'Pending',
            serials: [],
            shipped: false,
            courier: '',
            awb: '',
            trackingUrl: null,
            outForDelivery: false,
            delivered: false,
            deliveredDetail: 'Pending',
            reviewOwner: 'Unclaimed',
        );
    }

    /**
     * @return array{steps: list<array<string, mixed>>}
     */
    public function fromFulfilment(
        Order $order,
        HardwareFulfilmentOperationalRow $row,
        ?HardwareShipmentReadiness $ready,
        ?Shipment $shipment,
        ?HardwareFulfilment $fulfilment,
    ): array {
        $serials = $row->allocatedSerials();
        if ($serials === [] && is_array($ready?->serials ?? null)) {
            $serials = array_values(array_filter(array_map(
                static fn (mixed $serial): string => trim((string) $serial),
                $ready->serials,
            )));
        }

        $normalized = ShiprocketTrackNormalized::tryFrom(trim((string) (
            $shipment?->provider_track_normalized
            ?? $ready?->providerTrackNormalized
            ?? ''
        )));
        $awb = trim((string) ($shipment?->awb ?: $ready?->awb ?: $fulfilment?->awb ?: ''));
        $courier = trim((string) ($shipment?->courier_name ?: $ready?->courier ?: ''));
        $deliveredAt = $shipment?->provider_delivered_at;
        $isDelivered = $normalized === ShiprocketTrackNormalized::Delivered || $deliveredAt !== null;
        $isOutForDelivery = $normalized === ShiprocketTrackNormalized::OutForDelivery && ! $isDelivered;
        $state = $fulfilment?->state;
        $isShipped = $awb !== ''
            || $shipment?->dispatched_at !== null
            || $fulfilment?->shipped_at !== null
            || in_array($state, [HardwareFulfilmentState::Shipped, HardwareFulfilmentState::Synced], true)
            || in_array($normalized, [
                ShiprocketTrackNormalized::PickedUp,
                ShiprocketTrackNormalized::InTransit,
                ShiprocketTrackNormalized::OutForDelivery,
                ShiprocketTrackNormalized::Delivered,
            ], true);

        $orderedDetail = AppDateFormatter::datetime($order->created_at)
            ?? ($row->orderDateDisplay() !== '' ? $row->orderDateDisplay() : 'Pending');

        return $this->compose(
            orderedDetail: $orderedDetail,
            serials: $serials,
            shipped: $isShipped,
            courier: $courier,
            awb: $awb,
            trackingUrl: $this->trackingUrl($shipment, $awb),
            outForDelivery: $isOutForDelivery,
            delivered: $isDelivered,
            deliveredDetail: $isDelivered
                ? (AppDateFormatter::datetime($deliveredAt) ?? 'Delivered')
                : 'Pending',
            reviewOwner: $this->reviewOwnerLabel($fulfilment),
        );
    }

    /**
     * @param  list<string>  $serials
     * @return array{steps: list<array<string, mixed>>, review_owner: string}
     */
    private function compose(
        string $orderedDetail,
        array $serials,
        bool $shipped,
        string $courier,
        string $awb,
        ?string $trackingUrl,
        bool $outForDelivery,
        bool $delivered,
        string $deliveredDetail,
        string $reviewOwner = 'Unclaimed',
    ): array {
        $serialDone = $serials !== [];
        $reached = 0;
        if ($serialDone) {
            $reached = 1;
        }
        if ($shipped) {
            $reached = 2;
        }
        if ($outForDelivery) {
            $reached = 3;
        }
        if ($delivered) {
            $reached = 4;
        }
        $currentIndex = $reached === 0 ? 1 : $reached;

        $shippedDetail = 'Pending';
        if ($shipped) {
            $parts = array_values(array_filter([
                $courier !== '' ? $courier : null,
                $awb !== '' ? 'AWB '.$awb : null,
            ]));
            $shippedDetail = $parts === [] ? 'Shipped' : implode(' · ', $parts);
        }

        $steps = [
            [
                'key' => 'ordered',
                'label' => 'Ordered',
                'detail' => $orderedDetail !== '' ? $orderedDetail : 'Pending',
                'tracking_url' => null,
            ],
            [
                'key' => 'serial',
                'label' => 'Serial Allocated',
                'detail' => $serialDone ? implode(', ', $serials) : 'Pending',
                'tracking_url' => null,
            ],
            [
                'key' => 'shipped',
                'label' => 'Shipped',
                'detail' => $shippedDetail,
                'tracking_url' => $shipped ? $trackingUrl : null,
                'courier' => $courier !== '' ? $courier : null,
                'awb' => $awb !== '' ? $awb : null,
            ],
            [
                'key' => 'out_for_delivery',
                'label' => 'Out for Delivery',
                'detail' => match (true) {
                    $delivered => 'Completed',
                    $outForDelivery => 'Out for delivery',
                    default => 'Pending',
                },
                'tracking_url' => null,
            ],
            [
                'key' => 'delivered',
                'label' => 'Delivered',
                'detail' => $deliveredDetail,
                'tracking_url' => null,
            ],
        ];

        foreach (array_keys($steps) as $index) {
            $steps[$index]['state'] = match (true) {
                $index < $currentIndex => 'completed',
                $index === $currentIndex => 'current',
                default => 'upcoming',
            };
        }

        return [
            'steps' => $steps,
            'review_owner' => $reviewOwner,
        ];
    }

    private function reviewOwnerLabel(?HardwareFulfilment $fulfilment): string
    {
        if ($fulfilment === null) {
            return 'Unclaimed';
        }

        $followup = HardwareReviewFollowup::query()
            ->with('claimer:id,name')
            ->where('hardware_fulfilment_id', $fulfilment->id)
            ->where('status', HardwareReviewFollowupStatus::Claimed)
            ->first();

        $name = trim((string) ($followup?->claimer?->name ?? ''));

        return $name !== '' ? 'Claimed by '.$name : 'Unclaimed';
    }

    private function trackingUrl(?Shipment $shipment, string $awb): ?string
    {
        $explicit = trim((string) ($shipment?->tracking_url ?? ''));
        if ($explicit !== '' && str_starts_with(strtolower($explicit), 'https://')) {
            return $explicit;
        }

        $awb = trim($awb);
        if ($awb === '' || $shipment === null || $shipment->isExternal()) {
            return null;
        }

        if (strtolower(trim((string) $shipment->provider)) !== 'shiprocket') {
            return null;
        }

        return 'https://shiprocket.co/tracking/'.rawurlencode($awb);
    }
}
