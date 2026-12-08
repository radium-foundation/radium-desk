<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareReviewFollowupStatus;
use App\Models\HardwareFulfilment;
use App\Models\HardwareReviewFollowup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Paid hardware orders placed and ingested on or after 7 Dec 2026 00:00 IST, still open for review.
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
        // Drive from hardware_fulfilments.created_at (indexed) and probe
        // commerce_orders by primary key. ordered_at stays inside that probe
        // so filterCounts() and reviewPage() do not start from commerce_orders.
        // A join on UPPER(payment_status) let MariaDB start from the whole table.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->getQuery()->from(DB::raw('`hardware_fulfilments` USE INDEX (`hw_fulfilments_created_at_idx`)'));
        }

        $cohortBound = self::sqlBound();

        return $query
            ->where('hardware_fulfilments.created_at', '>=', $cohortBound)
            ->whereNotIn('hardware_fulfilments.state', [
                HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
                HardwareFulfilmentState::CancelledPreShipment->value,
            ])
            ->whereExists(function ($paid) use ($cohortBound): void {
                $paid->selectRaw('1')
                    ->from('commerce_orders')
                    ->whereColumn('commerce_orders.id', 'hardware_fulfilments.commerce_order_id')
                    ->where('commerce_orders.ordered_at', '>=', $cohortBound)
                    ->whereRaw('UPPER(commerce_orders.payment_status) = ?', ['PAID']);
            })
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

        if ($order->ordered_at === null) {
            return false;
        }

        $ordered = $order->ordered_at->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        if ($ordered->lt(self::startsAt())) {
            return false;
        }

        return ! HardwareReviewFollowup::query()
            ->where('hardware_fulfilment_id', $fulfilment->id)
            ->where('status', HardwareReviewFollowupStatus::Dismissed)
            ->exists();
    }
}
