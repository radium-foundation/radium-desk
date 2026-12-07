<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareReviewFollowupStatus;
use App\Models\HardwareFulfilment;
use App\Models\HardwareReviewFollowup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Paid hardware orders created on or after 7 Dec 2026 00:00 IST, still open for review.
 */
final class HardwareReviewCohort
{
    public const START_IST = '2026-12-07 00:00:00';

    public static function startsAt(): Carbon
    {
        return Carbon::parse(self::START_IST, HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
    }

    public static function sqlBound(): string
    {
        return HardwareFulfilmentEligibility::createdAtSqlBound(self::startsAt());
    }

    /**
     * @param  Builder<HardwareFulfilment>  $query
     * @return Builder<HardwareFulfilment>
     */
    public static function apply(Builder $query): Builder
    {
        return $query
            ->join('commerce_orders', 'commerce_orders.id', '=', 'hardware_fulfilments.commerce_order_id')
            ->where('hardware_fulfilments.created_at', '>=', self::sqlBound())
            ->whereNotIn('hardware_fulfilments.state', [
                HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
                HardwareFulfilmentState::CancelledPreShipment->value,
            ])
            ->whereRaw('UPPER(commerce_orders.payment_status) = ?', ['PAID'])
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('hardware_review_followups')
                    ->whereColumn('hardware_review_followups.hardware_fulfilment_id', 'hardware_fulfilments.id')
                    ->where('hardware_review_followups.status', HardwareReviewFollowupStatus::Dismissed->value);
            });
    }

    public static function contains(HardwareFulfilment $fulfilment): bool
    {
        if ($fulfilment->created_at === null) {
            return false;
        }

        $created = $fulfilment->created_at->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        if ($created->lt(self::startsAt())) {
            return false;
        }

        $state = $fulfilment->state instanceof HardwareFulfilmentState
            ? $fulfilment->state
            : HardwareFulfilmentState::tryFrom((string) $fulfilment->state);

        if (in_array($state, [
            HardwareFulfilmentState::CancelledHistoricalDuplicate,
            HardwareFulfilmentState::CancelledPreShipment,
        ], true)) {
            return false;
        }

        $order = $fulfilment->relationLoaded('commerceOrder')
            ? $fulfilment->commerceOrder
            : $fulfilment->commerceOrder()->first();

        if ($order === null || ! HardwareFulfilmentEligibility::isPaidCommerceOrder($order)) {
            return false;
        }

        return ! HardwareReviewFollowup::query()
            ->where('hardware_fulfilment_id', $fulfilment->id)
            ->where('status', HardwareReviewFollowupStatus::Dismissed)
            ->exists();
    }
}
