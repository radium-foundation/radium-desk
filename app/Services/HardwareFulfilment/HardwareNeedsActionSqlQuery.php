<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareWorkspaceFilter;
use App\Enums\HardwareWorkspaceScope;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * SQL equivalents of verified Needs Action classifier rules.
 * Read-only. Does not inspect shipment eligibility.
 */
final class HardwareNeedsActionSqlQuery
{
    private ?bool $hasProviderTrackColumn = null;

    /** @var array<string, true>|null */
    private ?array $shipmentColumnMap = null;

    /**
     * Tab totals for the hardware workspace.
     *
     * Active buckets read the active fulfilment rows once, then resolve stock,
     * invoice, and shipment flags with indexed WHERE IN lookups. Flags are
     * folded in PHP so MariaDB does not nest-loop correlated EXISTS predicates.
     *
     * @return array<string, int>
     */
    public function filterCounts(Carbon $fromIst, Carbon $toIst, string $search = ''): array
    {
        $buckets = $this->activeFulfilmentBucketCounts($search);
        $mapping = $buckets['mapping']
            + $this->awaitingMappingOrderQuery($fromIst, $toIst, $search)->count()
            + $this->windowedRinQuery($fromIst, $toIst, $search)->count();
        $awaitingSerial = $buckets['awaiting_serial'];
        $awbPending = $buckets['awb_pending'];
        $shipping = $buckets['shipping'];
        $completed = $this->completedCount($search);
        $outForPickup = $buckets['out_for_pickup'];
        $pickedUp = $buckets['picked_up'];
        $inTransit = $buckets['in_transit'];
        $readyForPickup = $buckets['ready_for_pickup'];

        $preAwb = $buckets['pre_awb'];
        $needsAction = $mapping + $awaitingSerial + $awbPending + $preAwb;

        $counts = [];
        foreach (HardwareWorkspaceFilter::cases() as $filter) {
            $counts[$filter->value] = 0;
        }

        $counts[HardwareWorkspaceFilter::MappingRequired->value] = $mapping;
        $counts[HardwareWorkspaceFilter::AwaitingSerial->value] = $awaitingSerial;
        $counts[HardwareWorkspaceFilter::AwbPending->value] = $awbPending;
        $counts[HardwareWorkspaceFilter::NeedsAction->value] = $needsAction;
        $counts[HardwareWorkspaceFilter::Shipping->value] = $shipping;
        $counts[HardwareWorkspaceFilter::OutForPickup->value] = $outForPickup;
        $counts[HardwareWorkspaceFilter::PickedUp->value] = $pickedUp;
        $counts[HardwareWorkspaceFilter::InTransit->value] = $inTransit;
        $counts[HardwareWorkspaceFilter::ReadyForPickup->value] = $readyForPickup;
        $counts[HardwareWorkspaceFilter::Completed->value] = $completed;
        $counts[HardwareWorkspaceFilter::Delivered->value] = $completed;
        $counts[HardwareWorkspaceFilter::Review->value] = $this->fulfilmentCount($this->reviewQuery($search));

        return $counts;
    }

    /**
     * Identifier page for the selected queue. Does not load fulfilment models.
     *
     * @return array{
     *     fulfilment_ids: list<int>,
     *     order_ids: list<int>,
     *     total: int
     * }
     */
    public function page(
        HardwareWorkspaceScope $scope,
        HardwareWorkspaceFilter $filter,
        Carbon $fromIst,
        Carbon $toIst,
        string $search,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
        bool $fastSlice = false,
        ?int $knownTotal = null,
    ): array {
        if ($filter === HardwareWorkspaceFilter::Review) {
            return $this->reviewPage($search, $page, $perPage, $offsetOverride, $limitOverride, $fastSlice, $knownTotal);
        }

        if ($scope === HardwareWorkspaceScope::Shipped
            || in_array($filter, [HardwareWorkspaceFilter::Completed, HardwareWorkspaceFilter::Delivered], true)) {
            return $this->fulfilmentPage($this->completedQuery($search), $page, $perPage, $offsetOverride, $limitOverride, $fastSlice, $knownTotal);
        }

        if ($filter->isShipping()) {
            $shippingQuery = match ($filter) {
                HardwareWorkspaceFilter::OutForPickup => $this->outForPickupQuery($search),
                HardwareWorkspaceFilter::PickedUp => $this->pickedUpQuery($search),
                HardwareWorkspaceFilter::InTransit => $this->inTransitQuery($search),
                HardwareWorkspaceFilter::ReadyForPickup => $this->readyForPickupQuery($search),
                default => $this->shippingQuery($search),
            };

            return $this->fulfilmentPage($shippingQuery, $page, $perPage, $offsetOverride, $limitOverride, $fastSlice, $knownTotal);
        }

        $hfQuery = match ($filter) {
            HardwareWorkspaceFilter::MappingRequired => $this->mappingRequiredFulfilmentQuery($search),
            HardwareWorkspaceFilter::AwaitingSerial => $this->awaitingSerialQuery($search),
            HardwareWorkspaceFilter::AwbPending => $this->awbPendingQuery($search),
            HardwareWorkspaceFilter::NeedsAction => $this->activeNeedsActionFulfilmentQuery($search),
            default => $this->activeNeedsActionFulfilmentQuery($search),
        };

        $orderQueries = [];
        if (in_array($filter, [
            HardwareWorkspaceFilter::NeedsAction,
            HardwareWorkspaceFilter::MappingRequired,
        ], true)) {
            $orderQueries = $this->orderArms($fromIst, $toIst, $search, workCandidates: false, awaitingMapping: true, rin: true);
        }

        return $this->identifierPageOrFulfilment($hfQuery, $orderQueries, $page, $perPage, $offsetOverride, $limitOverride, $fastSlice, $knownTotal);
    }

    /**
     * Active-scope search: all non-ingested / non-shipped fulfilments plus
     * awaiting work-candidates and windowed RIN. Matches P-293: a non-empty
     * `q` shows Active matches, not only the selected chip.
     *
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    public function searchActivePage(
        Carbon $fromIst,
        Carbon $toIst,
        string $search,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
    ): array {
        return $this->identifierPageOrFulfilment(
            $this->activeFulfilmentQuery($search),
            $this->orderArms($fromIst, $toIst, $search, workCandidates: true, awaitingMapping: false, rin: true),
            $page,
            $perPage,
            $offsetOverride,
            $limitOverride,
        );
    }

    /**
     * Active-scope `All`: non-shipped fulfilments including ingested.
     *
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    public function allActivePage(
        Carbon $fromIst,
        Carbon $toIst,
        string $search,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
        bool $fastSlice = false,
        ?int $knownTotal = null,
    ): array {
        return $this->identifierPageOrFulfilment(
            $this->allActiveFulfilmentQuery($search),
            $this->orderArms($fromIst, $toIst, $search, workCandidates: true, awaitingMapping: false, rin: true),
            $page,
            $perPage,
            $offsetOverride,
            $limitOverride,
            $fastSlice,
            $knownTotal,
        );
    }

    /**
     * Full ordered Needs Action identifier list. One sort, no separate COUNT(*).
     * Cached by {@see HardwareDashboardCountsCache} and sliced per request.
     *
     * @return array{
     *     entries: list<array{kind: string, id: int}>,
     *     fulfilment_ids: list<int>,
     *     order_ids: list<int>,
     *     total: int
     * }
     */
    public function orderedNeedsActionIdentifiers(Carbon $fromIst, Carbon $toIst, string $search = ''): array
    {
        return $this->orderedUnionIdentifiers(
            $this->activeNeedsActionFulfilmentQuery($search),
            [
                $this->awaitingMappingOrderQuery($fromIst, $toIst, $search),
                $this->windowedRinQuery($fromIst, $toIst, $search),
            ],
        );
    }

    /**
     * Legacy Exceptions queue: SQL classifier for mapping gaps and owner blocks.
     *
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    public function exceptionsPage(
        Carbon $fromIst,
        Carbon $toIst,
        string $search,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
    ): array {
        return $this->identifierPageOrFulfilment(
            $this->exceptionsFulfilmentQuery($search),
            $this->orderArms($fromIst, $toIst, $search, workCandidates: false, awaitingMapping: false, rin: true),
            $page,
            $perPage,
            $offsetOverride,
            $limitOverride,
        );
    }

    /**
     * Legacy Scheduled queue: ingested fulfilments plus awaiting-ingest work candidates.
     *
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    public function scheduledPage(
        Carbon $fromIst,
        Carbon $toIst,
        string $search,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
    ): array {
        return $this->identifierPageOrFulfilment(
            $this->scheduledFulfilmentQuery($search),
            $this->orderArms($fromIst, $toIst, $search, workCandidates: true, awaitingMapping: false, rin: false),
            $page,
            $perPage,
            $offsetOverride,
            $limitOverride,
        );
    }

    /**
     * @return list<int>
     */
    public function shippingCandidateIds(string $search = ''): array
    {
        return $this->shippingQuery($search)
            ->orderByDesc('hardware_fulfilments.id')
            ->pluck('hardware_fulfilments.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Fulfilment-scoped needs-action classifier query (excludes awaiting-ingest orders).
     */
    public function fulfilmentReasonQuery(HardwareWorkspaceFilter $filter, string $search = ''): Builder
    {
        return match ($filter) {
            HardwareWorkspaceFilter::MappingRequired => $this->mappingRequiredFulfilmentQuery($search),
            HardwareWorkspaceFilter::AwaitingSerial => $this->awaitingSerialQuery($search),
            HardwareWorkspaceFilter::AwbPending => $this->awbPendingQuery($search),
            HardwareWorkspaceFilter::NeedsAction => $this->activeNeedsActionFulfilmentQuery($search),
            default => throw new InvalidArgumentException('Unsupported hardware waiting reason filter: '.$filter->value),
        };
    }

    private function activeNeedsActionFulfilmentQuery(string $search): Builder
    {
        return $this->activeFulfilmentQuery($search)->where(function (Builder $query): void {
            $query->where(function (Builder $mapping): void {
                $this->whereMissingAllocatedSerial($mapping);
                $this->whereMissingSkuMap($mapping);
            })->orWhere(function (Builder $serial): void {
                $this->whereMissingAllocatedSerial($serial);
                $this->whereHasSkuMap($serial);
            })->orWhere(function (Builder $awb): void {
                $this->constrainAwbPending($awb);
            })->orWhere(function (Builder $preAwb): void {
                $this->constrainPreAwbNeedsAction($preAwb);
            });
        });
    }

    private function mappingRequiredFulfilmentQuery(string $search): Builder
    {
        $query = $this->activeFulfilmentQuery($search);
        $this->whereMissingAllocatedSerial($query);
        $this->whereMissingSkuMap($query);

        return $query;
    }

    private function exceptionsFulfilmentQuery(string $search): Builder
    {
        $blocked = $this->ownerBlockedSourceIds();
        $query = HardwareFulfilment::query()
            ->whereNotIn('hardware_fulfilments.state', [
                HardwareFulfilmentState::Shipped->value,
                HardwareFulfilmentState::Synced->value,
                HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
                HardwareFulfilmentState::CancelledPreShipment->value,
                HardwareFulfilmentState::RtoReplacementClosed->value,
                HardwareFulfilmentState::RtoClosedNoReship->value,
            ]);
        $this->whereNotExcludedByBlockingRefund($query);
        $this->applyFulfilmentSearch($query, $search);
        $query->where(function (Builder $inner) use ($blocked): void {
            $inner->where(function (Builder $mapping): void {
                $mapping->whereNotIn('hardware_fulfilments.state', [
                    HardwareFulfilmentState::Ingested->value,
                ])->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());
                $this->whereMissingAllocatedSerial($mapping);
                $this->whereMissingSkuMap($mapping);
            });

            if ($blocked !== []) {
                $inner->orWhereIn('hardware_fulfilments.source_id', $blocked);
            }

            $inner->orWhere(function (Builder $provider): void {
                $this->constrainUnrecoverableProviderRejected($provider);
            });

            $inner->orWhere(function (Builder $provider): void {
                $this->constrainProviderRejectedAwbBlocked($provider);
            });
        });

        return $query;
    }

    /**
     * SQL approximation of {@see HardwareFulfilmentOperationalClassifier::providerRejectionIsUnrecoverable()}
     * for dashboard Exceptions legacy parity. Recoverable courier-option retries stay out.
     */
    private function constrainUnrecoverableProviderRejected(Builder $query): void
    {
        $query->whereNotIn('hardware_fulfilments.state', [
            HardwareFulfilmentState::Shipped->value,
            HardwareFulfilmentState::Synced->value,
            HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
            HardwareFulfilmentState::CancelledPreShipment->value,
            HardwareFulfilmentState::RtoReplacementClosed->value,
            HardwareFulfilmentState::RtoClosedNoReship->value,
        ])->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());

        $this->whereHasAllocatedSerial($query);
        $this->whereHasInvoice($query);

        $query->whereExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->where(function ($join): void {
                    $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                        ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
                })
                ->where('shipments.failure_class', 'provider_rejected')
                ->whereNotNull('shipments.last_error')
                ->where(function ($unbound): void {
                    $unbound->whereNull('shipments.external_shipment_id')
                        ->orWhere('shipments.external_shipment_id', '=', '');
                })
                ->where(function ($unbound): void {
                    $unbound->whereNull('shipments.external_order_id')
                        ->orWhere('shipments.external_order_id', '=', '');
                });
        });

        $query->whereNot(function (Builder $recoverable): void {
            $recoverable->whereNotNull('hardware_fulfilments.courier_options_snapshot')
                ->where(function (Builder $fresh): void {
                    $fresh->whereNull('hardware_fulfilments.courier_options_expires_at')
                        ->orWhere('hardware_fulfilments.courier_options_expires_at', '>', now());
                })
                ->whereNull('hardware_fulfilments.selected_courier_id');
        });
    }

    private function scheduledFulfilmentQuery(string $search): Builder
    {
        $query = HardwareFulfilment::query()
            ->where('hardware_fulfilments.state', HardwareFulfilmentState::Ingested->value)
            ->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());
        $this->whereNotExcludedByBlockingRefund($query);
        $this->applyFulfilmentSearch($query, $search);
        HardwareFulfilmentEligibility::excludePreCutoffIngested($query);

        return $query;
    }

    private function awaitingSerialQuery(string $search): Builder
    {
        $query = $this->activeFulfilmentQuery($search);
        $this->whereMissingAllocatedSerial($query);
        $this->whereHasSkuMap($query);

        return $query;
    }

    private function awbPendingQuery(string $search): Builder
    {
        $query = $this->activeFulfilmentQuery($search);
        $this->constrainAwbPending($query);

        return $query;
    }

    private function shippingQuery(string $search): Builder
    {
        $query = $this->activeFulfilmentQuery($search);
        $this->whereHasAllocatedSerial($query);
        $this->whereHasInvoice($query);
        $this->whereBoundShipment($query);
        $this->whereAwbFilled($query);
        $this->whereShipmentTrackNotIn($query, [ShiprocketTrackNormalized::Delivered->value]);

        return $query;
    }

    private function outForPickupQuery(string $search): Builder
    {
        $query = $this->shippingQuery($search);
        $this->whereShipmentTrackIn($query, [ShiprocketTrackNormalized::OutForPickup->value]);

        return $query;
    }

    private function pickedUpQuery(string $search): Builder
    {
        $query = $this->shippingQuery($search);
        $this->whereShipmentTrackIn($query, [ShiprocketTrackNormalized::PickedUp->value]);

        return $query;
    }

    private function inTransitQuery(string $search): Builder
    {
        $query = $this->shippingQuery($search);
        $query->where(function (Builder $movement): void {
            $movement->where(function (Builder $normalized): void {
                $this->whereShipmentTrackIn($normalized, $this->inTransitTrackValues());
            })->orWhere(function (Builder $scan): void {
                $this->whereCourierScanText($scan, $this->inTransitScanNeedles());
            });
        });

        return $query;
    }

    private function readyForPickupQuery(string $search): Builder
    {
        $query = $this->shippingQuery($search);
        $query->whereNotNull('hardware_fulfilments.ready_for_pickup_at');
        $this->whereShipmentTrackNotIn($query, $this->tracksPastReadyForPickup());
        $query->where(function (Builder $scan): void {
            $this->whereNoCourierScanText($scan, $this->tracksPastReadyScanNeedles());
        });

        return $query;
    }

    /**
     * Courier movement that must leave the Ready for Pickup bucket.
     *
     * @return list<string>
     */
    private function tracksPastReadyForPickup(): array
    {
        return [
            ShiprocketTrackNormalized::OutForPickup->value,
            ShiprocketTrackNormalized::PickedUp->value,
            ShiprocketTrackNormalized::InTransit->value,
            ShiprocketTrackNormalized::OutForDelivery->value,
            ShiprocketTrackNormalized::Delivered->value,
            ShiprocketTrackNormalized::Ndr->value,
            ShiprocketTrackNormalized::Rto->value,
        ];
    }

    /**
     * In Transit tab includes later scans that are not their own tab.
     *
     * @return list<string>
     */
    private function inTransitTrackValues(): array
    {
        return [
            ShiprocketTrackNormalized::InTransit->value,
            ShiprocketTrackNormalized::OutForDelivery->value,
            ShiprocketTrackNormalized::Ndr->value,
            ShiprocketTrackNormalized::Rto->value,
        ];
    }

    /**
     * @return list<string>
     */
    private function inTransitScanNeedles(): array
    {
        return ['in transit', 'out for delivery', 'ndr', 'non-delivery', 'non delivery', 'rto'];
    }

    /**
     * @return list<string>
     */
    private function tracksPastReadyScanNeedles(): array
    {
        return [
            'out for pickup',
            'picked up',
            'in transit',
            'out for delivery',
            'delivered',
            'ndr',
            'non-delivery',
            'non delivery',
            'rto',
        ];
    }

    /**
     * @param  list<string>  $needles
     */
    private function whereCourierScanText(Builder $query, array $needles): void
    {
        $query->whereExists(function ($sub) use ($needles): void {
            $this->constrainBoundShipment($sub);
            $sub->where(function ($scan) use ($needles): void {
                foreach ($needles as $needle) {
                    $like = '%'.$needle.'%';
                    $scan->orWhereRaw('LOWER(COALESCE(shipments.last_scan_activity, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(shipments.provider_track_status, \'\')) LIKE ?', [$like]);
                }
            });
        });
    }

    /**
     * @param  list<string>  $needles
     */
    private function whereNoCourierScanText(Builder $query, array $needles): void
    {
        $query->whereNotExists(function ($sub) use ($needles): void {
            $this->constrainBoundShipment($sub);
            $sub->where(function ($scan) use ($needles): void {
                foreach ($needles as $needle) {
                    $like = '%'.$needle.'%';
                    $scan->orWhereRaw('LOWER(COALESCE(shipments.last_scan_activity, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(shipments.provider_track_status, \'\')) LIKE ?', [$like]);
                }
            });
        });
    }

    /**
     * Paid hardware orders placed and ingested on or after 7 Dec 2026 00:00 IST.
     *
     * Drives from hardware_fulfilments.created_at, then probes commerce_orders
     * by primary key for payment and ordered_at. Dismissed review follow-ups
     * stay in the audit table and drop out of this queue.
     */
    private function reviewQuery(string $search): Builder
    {
        $query = HardwareFulfilment::query()->select('hardware_fulfilments.*');
        HardwareReviewCohort::apply($query);
        $this->applyFulfilmentSearch($query, $search);

        return $query;
    }

    /**
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function reviewPage(
        string $search,
        int $page,
        int $perPage,
        ?int $offsetOverride,
        ?int $limitOverride,
        bool $fastSlice,
        ?int $knownTotal,
    ): array {
        $query = $this->reviewQuery($search);
        $offset = $offsetOverride ?? max(0, ($page - 1) * $perPage);
        $limit = $limitOverride ?? $perPage;
        $ids = (clone $query)
            ->orderByDesc('hardware_fulfilments.created_at')
            ->orderByDesc('hardware_fulfilments.id')
            ->offset(max(0, $offset))
            ->limit($limit)
            ->pluck('hardware_fulfilments.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $total = $fastSlice && $knownTotal !== null
            ? $knownTotal
            : (clone $query)->count();

        return [
            'fulfilment_ids' => $ids,
            'order_ids' => [],
            'total' => $total,
        ];
    }

    public function fulfilmentInReviewCohort(HardwareFulfilment $fulfilment): bool
    {
        return HardwareReviewCohort::contains($fulfilment);
    }

    private function completedQuery(string $search): Builder
    {
        $query = HardwareFulfilment::query();
        if (trim($search) === '') {
            $this->forceMysqlIndex($query, 'hardware_fulfilments_state_index');
        }
        $query->whereIn('hardware_fulfilments.state', [
            HardwareFulfilmentState::Shipped->value,
            HardwareFulfilmentState::Synced->value,
            HardwareFulfilmentState::RtoReplacementClosed->value,
            HardwareFulfilmentState::RtoClosedNoReship->value,
        ]);
        $this->applyFulfilmentSearch($query, $search);

        return $query;
    }

    /**
     * Shipped + synced total. Same predicate as {@see completedQuery()} with an
     * empty search, including the state-index hint on MariaDB.
     */
    public function completedCount(string $search = ''): int
    {
        return $this->fulfilmentCount($this->completedQuery($search));
    }

    private function constrainAwbPending(Builder $query): void
    {
        $this->whereHasAllocatedSerial($query);
        $this->whereHasInvoice($query);
        $this->whereBoundShipment($query);
        $this->whereAwbEmpty($query);
        $this->whereNotProviderRejectedAwbBlocked($query);
    }

    /**
     * Stocked fulfilments without AWB that are not yet in Shipping: awaiting invoice,
     * ready for shipment (no bound courier shipment), or external pre-dispatch.
     */
    private function constrainPreAwbNeedsAction(Builder $query): void
    {
        $this->whereHasAllocatedSerial($query);
        $this->whereAwbEmpty($query);
        $this->whereNotProviderRejectedAwbBlocked($query);
        $query->where(function (Builder $preShip): void {
            $preShip->whereNot(function (Builder $invoiced): void {
                $this->whereHasInvoice($invoiced);
            })->orWhereNot(function (Builder $bound): void {
                $this->whereBoundShipment($bound);
            });
        });
    }

    private function activeFulfilmentQuery(string $search): Builder
    {
        $query = HardwareFulfilment::query()
            ->whereNotIn('hardware_fulfilments.state', [
                HardwareFulfilmentState::Ingested->value,
                HardwareFulfilmentState::Shipped->value,
                HardwareFulfilmentState::Synced->value,
                HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
                HardwareFulfilmentState::CancelledPreShipment->value,
                HardwareFulfilmentState::RtoReplacementClosed->value,
                HardwareFulfilmentState::RtoClosedNoReship->value,
            ])
            ->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());
        $this->whereNotExcludedByBlockingRefund($query);
        $this->applyFulfilmentSearch($query, $search);

        return $query;
    }

    private function allActiveFulfilmentQuery(string $search): Builder
    {
        $query = HardwareFulfilment::query()
            ->whereNotIn('hardware_fulfilments.state', [
                HardwareFulfilmentState::Shipped->value,
                HardwareFulfilmentState::Synced->value,
                HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
                HardwareFulfilmentState::CancelledPreShipment->value,
                HardwareFulfilmentState::RtoReplacementClosed->value,
                HardwareFulfilmentState::RtoClosedNoReship->value,
            ])
            ->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());
        $this->whereNotExcludedByBlockingRefund($query);
        $this->applyFulfilmentSearch($query, $search);
        HardwareFulfilmentEligibility::excludePreCutoffIngested($query);

        return $query;
    }

    /**
     * SQL parity with {@see HardwarePhysicalStockCommitment::isStockCommitted()}.
     */
    private function whereMissingAllocatedSerial(Builder $query): void
    {
        $this->whereUnmetPhysicalStockAllocation($query);
    }

    /**
     * SQL parity with {@see HardwarePhysicalStockCommitment::isStockCommitted()}.
     */
    private function whereHasAllocatedSerial(Builder $query): void
    {
        $query->whereNot(function (Builder $unmet): void {
            $this->whereUnmetPhysicalStockAllocation($unmet);
        });
    }

    /**
     * Honour quantity-only commits in fulfilment metadata; do not infer from AWB alone.
     */
    private function whereUnmetPhysicalStockAllocation(Builder $query): void
    {
        $query->where(function (Builder $outer): void {
            $outer->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('commerce_order_items as coi')
                    ->whereColumn('coi.commerce_order_id', 'hardware_fulfilments.commerce_order_id')
                    ->where(function ($physical): void {
                        $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                            ->orWhereNotNull('coi.model_id');
                    });
            })->orWhereExists(function ($sub): void {
                $this->constrainUnmetSerializedStock($sub);
            })->orWhereExists(function ($sub): void {
                $this->constrainUnmetQuantityStock($sub);
            })->orWhereExists(function ($sub): void {
                $this->constrainUnmappedPhysicalStock($sub);
            });
        });
    }

    private function constrainUnmappedPhysicalStock($sub): void
    {
        $sub->selectRaw('1')
            ->from('commerce_order_items as coi')
            ->whereColumn('coi.commerce_order_id', 'hardware_fulfilments.commerce_order_id')
            ->where(function ($physical): void {
                $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                    ->orWhereNotNull('coi.model_id');
            })
            ->where(function ($missing): void {
                $missing->whereNull('coi.model_id')
                    ->orWhere('coi.model_id', '<', 1)
                    ->orWhereNotExists(function ($map): void {
                        $map->selectRaw('1')
                            ->from('channel_sku_maps')
                            ->join('inventory_products', 'inventory_products.id', '=', 'channel_sku_maps.inventory_product_id')
                            ->whereColumn('channel_sku_maps.channel', 'hardware_fulfilments.channel')
                            ->whereColumn('channel_sku_maps.model_id', 'coi.model_id')
                            ->where('inventory_products.is_active', true);
                    });
            });
    }

    private function constrainUnmetSerializedStock($sub): void
    {
        $sub->selectRaw('1')
            ->from('commerce_order_items as coi')
            ->join('channel_sku_maps as csm', function ($join): void {
                $join->on('csm.channel', '=', 'hardware_fulfilments.channel')
                    ->on('csm.model_id', '=', 'coi.model_id');
            })
            ->join('inventory_products as ip', function ($join): void {
                $join->on('ip.id', '=', 'csm.inventory_product_id')
                    ->where('ip.is_active', true);
            })
            ->whereColumn('coi.commerce_order_id', 'hardware_fulfilments.commerce_order_id')
            ->where(function ($physical): void {
                $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                    ->orWhereNotNull('coi.model_id');
            })
            ->where('ip.is_serialized', true)
            ->whereRaw(
                '(SELECT COUNT(*) FROM hardware_fulfilment_serials hfs WHERE hfs.hardware_fulfilment_id = hardware_fulfilments.id AND hfs.commerce_order_item_id = coi.id AND hfs.status = ? AND hfs.serial_number IS NOT NULL AND hfs.serial_number != ?) < coi.qty',
                [HardwareFulfilmentSerialStatus::Allocated->value, ''],
            );
    }

    private function constrainUnmetQuantityStock($sub): void
    {
        $sub->selectRaw('1')
            ->from('commerce_order_items as coi')
            ->join('channel_sku_maps as csm', function ($join): void {
                $join->on('csm.channel', '=', 'hardware_fulfilments.channel')
                    ->on('csm.model_id', '=', 'coi.model_id');
            })
            ->join('inventory_products as ip', function ($join): void {
                $join->on('ip.id', '=', 'csm.inventory_product_id')
                    ->where('ip.is_active', true);
            })
            ->whereColumn('coi.commerce_order_id', 'hardware_fulfilments.commerce_order_id')
            ->where(function ($physical): void {
                $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                    ->orWhereNotNull('coi.model_id');
            })
            ->where('ip.is_serialized', false)
            ->where(function ($qty): void {
                // NULL metadata is unmet without parsing JSON. JSON_EXTRACT runs
                // only for rows that actually store a metadata document.
                $qty->whereNull('hardware_fulfilments.metadata')
                    ->orWhere(function ($json): void {
                        $json->whereNotNull('hardware_fulfilments.metadata')
                            ->where(function ($unmet): void {
                                $unmet->whereNull(DB::raw($this->metadataQuantityCommittedAtSql()))
                                    ->orWhereRaw($this->metadataQuantityBelowLineSql());
                            });
                    });
            });
    }

    /**
     * Active-fulfilment tab totals.
     *
     * The previous shape projected thirteen correlated EXISTS predicates inside
     * SELECT CASE. MariaDB nested-looped those and examined ~144M rows per call.
     * This reads the active id set once (state index on MariaDB), then four
     * indexed WHERE IN lookups, and folds the same booleans in PHP.
     *
     * @return array{
     *     mapping: int,
     *     awaiting_serial: int,
     *     awb_pending: int,
     *     pre_awb: int,
     *     shipping: int,
     *     out_for_pickup: int,
     *     picked_up: int,
     *     in_transit: int,
     *     ready_for_pickup: int
     * }
     */
    private function activeFulfilmentBucketCounts(string $search): array
    {
        $counts = [
            'mapping' => 0,
            'awaiting_serial' => 0,
            'awb_pending' => 0,
            'pre_awb' => 0,
            'shipping' => 0,
            'out_for_pickup' => 0,
            'picked_up' => 0,
            'in_transit' => 0,
            'ready_for_pickup' => 0,
        ];

        $base = $this->activeFulfilmentQuery($search);
        if (trim($search) === '') {
            $this->forceMysqlIndex($base, 'hardware_fulfilments_state_index');
        }

        $rows = $base
            ->leftJoin('commerce_orders as hf_bucket_co', 'hf_bucket_co.id', '=', 'hardware_fulfilments.commerce_order_id')
            ->select([
                'hardware_fulfilments.id',
                'hardware_fulfilments.shipment_id',
                'hardware_fulfilments.awb',
                'hardware_fulfilments.statutory_invoice_id',
                'hardware_fulfilments.ready_for_pickup_at',
                'hardware_fulfilments.metadata',
            ])
            ->addSelect('hf_bucket_co.statutory_invoice_id as order_statutory_invoice_id')
            ->toBase()
            ->get();

        if ($rows->isEmpty()) {
            return $counts;
        }

        $fulfilments = [];
        $fulfilmentIds = [];
        $shipmentIds = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $fulfilments[$id] = $row;
            $fulfilmentIds[] = $id;
            $shipmentId = (int) ($row->shipment_id ?? 0);
            if ($shipmentId > 0) {
                $shipmentIds[$shipmentId] = $shipmentId;
            }
        }
        $fulfilmentIds = array_values(array_unique($fulfilmentIds));

        $linesByFulfilment = $this->physicalLinesByFulfilment($fulfilmentIds);
        $serialsByFulfilment = $this->allocatedSerialCounts($fulfilmentIds);
        $validInvoiceIds = $this->filledInvoiceIds($fulfilments);
        $shipmentsByFulfilment = $this->linkedShipmentsByFulfilment($fulfilments, $fulfilmentIds, array_values($shipmentIds));
        $tracksProvider = $this->shipmentsHaveProviderTrack();

        foreach ($fulfilments as $id => $row) {
            $bucket = $this->bucketForFulfilment(
                $row,
                $linesByFulfilment[$id] ?? [],
                $serialsByFulfilment[$id] ?? [],
                $validInvoiceIds,
                $shipmentsByFulfilment[$id] ?? [],
                $tracksProvider,
            );
            foreach ($bucket as $key => $increment) {
                if ($increment) {
                    $counts[$key]++;
                }
            }
        }

        return $counts;
    }

    /**
     * @param  list<int>  $fulfilmentIds
     * @return array<int, list<object>>
     */
    private function physicalLinesByFulfilment(array $fulfilmentIds): array
    {
        $grouped = [];
        foreach (array_chunk($fulfilmentIds, 400) as $chunk) {
            $lines = DB::query()
                ->from('hardware_fulfilments as hf')
                ->join('commerce_order_items as coi', 'coi.commerce_order_id', '=', 'hf.commerce_order_id')
                ->leftJoin('channel_sku_maps as csm', function ($join): void {
                    $join->on('csm.channel', '=', 'hf.channel')
                        ->on('csm.model_id', '=', 'coi.model_id');
                })
                ->leftJoin('inventory_products as ip', function ($join): void {
                    $join->on('ip.id', '=', 'csm.inventory_product_id')
                        ->where('ip.is_active', true);
                })
                ->whereIn('hf.id', $chunk)
                ->where(function ($physical): void {
                    $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                        ->orWhereNotNull('coi.model_id');
                })
                ->get([
                    'hf.id as fulfilment_id',
                    'coi.id as item_id',
                    'coi.qty',
                    'coi.model_id',
                    'ip.id as product_id',
                    'ip.is_serialized',
                ]);

            foreach ($lines as $line) {
                $grouped[(int) $line->fulfilment_id][] = $line;
            }
        }

        return $grouped;
    }

    /**
     * @param  list<int>  $fulfilmentIds
     * @return array<int, array<int, int>>
     */
    private function allocatedSerialCounts(array $fulfilmentIds): array
    {
        $counts = [];
        foreach (array_chunk($fulfilmentIds, 400) as $chunk) {
            $rows = DB::table('hardware_fulfilment_serials')
                ->select('hardware_fulfilment_id', 'commerce_order_item_id')
                ->selectRaw('COUNT(*) as allocated')
                ->whereIn('hardware_fulfilment_id', $chunk)
                ->where('status', HardwareFulfilmentSerialStatus::Allocated->value)
                ->whereNotNull('serial_number')
                ->where('serial_number', '!=', '')
                ->groupBy('hardware_fulfilment_id', 'commerce_order_item_id')
                ->get();

            foreach ($rows as $row) {
                $counts[(int) $row->hardware_fulfilment_id][(int) $row->commerce_order_item_id] = (int) $row->allocated;
            }
        }

        return $counts;
    }

    /**
     * @param  array<int, object>  $fulfilments
     * @return array<int, true>
     */
    private function filledInvoiceIds(array $fulfilments): array
    {
        $ids = [];
        foreach ($fulfilments as $row) {
            foreach ([$row->statutory_invoice_id ?? null, $row->order_statutory_invoice_id ?? null] as $id) {
                $int = (int) $id;
                if ($int > 0) {
                    $ids[$int] = $int;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $valid = [];
        foreach (array_chunk(array_values($ids), 400) as $chunk) {
            $found = DB::table('statutory_invoices')
                ->whereIn('id', $chunk)
                ->whereNotNull('invoice_number')
                ->where('invoice_number', '!=', '')
                ->pluck('id');
            foreach ($found as $id) {
                $valid[(int) $id] = true;
            }
        }

        return $valid;
    }

    /**
     * Shipments linked the same way as constrainBoundShipment: shipments.id =
     * hardware_fulfilments.shipment_id OR shipments.hardware_fulfilment_id =
     * hardware_fulfilments.id. Both columns are unique.
     *
     * @param  array<int, object>  $fulfilments
     * @param  list<int>  $fulfilmentIds
     * @param  list<int>  $shipmentIds
     * @return array<int, list<object>>
     */
    private function linkedShipmentsByFulfilment(array $fulfilments, array $fulfilmentIds, array $shipmentIds): array
    {
        $columns = [
            'id',
            'hardware_fulfilment_id',
            'awb',
            'external_order_id',
            'external_shipment_id',
            'failure_class',
            'last_error',
        ];
        if ($this->shipmentsHaveProviderTrack()) {
            $columns[] = 'provider_track_normalized';
        }
        if ($this->shipmentHasColumn('last_scan_activity')) {
            $columns[] = 'last_scan_activity';
        }
        if ($this->shipmentHasColumn('provider_track_status')) {
            $columns[] = 'provider_track_status';
        }

        $byId = [];
        foreach (array_chunk($shipmentIds, 400) as $chunk) {
            foreach (DB::table('shipments')->whereIn('id', $chunk)->get($columns) as $shipment) {
                $byId[(int) $shipment->id] = $shipment;
            }
        }

        $byFulfilment = [];
        foreach (array_chunk($fulfilmentIds, 400) as $chunk) {
            foreach (DB::table('shipments')->whereIn('hardware_fulfilment_id', $chunk)->get($columns) as $shipment) {
                $shipmentId = (int) $shipment->id;
                $byId[$shipmentId] = $shipment;
                $ownerId = (int) ($shipment->hardware_fulfilment_id ?? 0);
                if ($ownerId > 0) {
                    $byFulfilment[$ownerId][$shipmentId] = $shipment;
                }
            }
        }

        $linked = [];
        foreach ($fulfilmentIds as $fulfilmentId) {
            $rows = $byFulfilment[$fulfilmentId] ?? [];
            $shipmentId = (int) ($fulfilments[$fulfilmentId]->shipment_id ?? 0);
            if ($shipmentId > 0 && isset($byId[$shipmentId])) {
                $rows[$shipmentId] = $byId[$shipmentId];
            }
            $linked[$fulfilmentId] = array_values($rows);
        }

        return $linked;
    }

    /**
     * @param  list<object>  $lines
     * @param  array<int, int>  $serials
     * @param  array<int, true>  $validInvoiceIds
     * @param  list<object>  $shipments
     * @return array<string, bool>
     */
    private function bucketForFulfilment(
        object $row,
        array $lines,
        array $serials,
        array $validInvoiceIds,
        array $shipments,
        bool $tracksProvider,
    ): array {
        $unmet = $lines === [];
        $missingSku = false;
        $metadata = $this->decodeFulfilmentMetadata($row->metadata ?? null);

        foreach ($lines as $line) {
            $modelId = $line->model_id === null ? null : (int) $line->model_id;
            $productId = $line->product_id === null ? 0 : (int) $line->product_id;
            if ($modelId === null || $modelId < 1 || $productId < 1) {
                $missingSku = true;
                $unmet = true;

                continue;
            }

            $qty = (int) $line->qty;
            if ((int) $line->is_serialized === 1) {
                $allocated = (int) ($serials[(int) $line->item_id] ?? 0);
                if ($allocated < $qty) {
                    $unmet = true;
                }

                continue;
            }

            if ($this->quantityCommittedIsBelowLine($metadata, (int) $line->item_id, $qty)) {
                $unmet = true;
            }
        }

        $movement = $this->shipmentMovementFlags($shipments, $tracksProvider);
        $awbFilled = $this->sqlTextFilled($row->awb ?? null) || $movement['shipment_awb'];
        $stocked = ! $unmet;
        $hasInvoice = $this->invoiceIdIsFilled($row->statutory_invoice_id ?? null, $validInvoiceIds)
            || $this->invoiceIdIsFilled($row->order_statutory_invoice_id ?? null, $validInvoiceIds);
        $shipping = $stocked && $hasInvoice && $movement['bound'] && $awbFilled && $movement['track_not_delivered'];
        $awbEmpty = ! $awbFilled;
        $readyMarked = $row->ready_for_pickup_at !== null && $row->ready_for_pickup_at !== '';

        return [
            'mapping' => $unmet && $missingSku,
            'awaiting_serial' => $unmet && ! $missingSku,
            'awb_pending' => $stocked && $hasInvoice && $movement['bound'] && $awbEmpty && ! $movement['provider_rejected'],
            'pre_awb' => $stocked && $awbEmpty && ! $shipping && ! $movement['provider_rejected'] && (! $hasInvoice || ! $movement['bound']),
            'shipping' => $shipping,
            'out_for_pickup' => $shipping && $movement['out_for_pickup'],
            'picked_up' => $shipping && $movement['picked_up'],
            'in_transit' => $shipping && $movement['in_transit'],
            'ready_for_pickup' => $shipping && $readyMarked && $movement['track_allows_ready'],
        ];
    }

    /**
     * @param  list<object>  $shipments
     * @return array{
     *     bound: bool,
     *     shipment_awb: bool,
     *     provider_rejected: bool,
     *     track_not_delivered: bool,
     *     out_for_pickup: bool,
     *     picked_up: bool,
     *     in_transit: bool,
     *     track_allows_ready: bool
     * }
     */
    private function shipmentMovementFlags(array $shipments, bool $tracksProvider): array
    {
        $flags = [
            'bound' => false,
            'shipment_awb' => false,
            'provider_rejected' => false,
            'track_not_delivered' => ! $tracksProvider,
            'out_for_pickup' => false,
            'picked_up' => false,
            'in_transit' => false,
            'track_allows_ready' => ! $tracksProvider,
        ];

        $delivered = ShiprocketTrackNormalized::Delivered->value;
        $pastReady = $this->tracksPastReadyForPickup();
        $inTransitTracks = $this->inTransitTrackValues();

        foreach ($shipments as $shipment) {
            if ($this->sqlTextFilled($shipment->external_order_id ?? null) && $this->sqlTextFilled($shipment->external_shipment_id ?? null)) {
                $flags['bound'] = true;
            }
            if ($this->sqlTextFilled($shipment->awb ?? null)) {
                $flags['shipment_awb'] = true;
            }
            if (($shipment->failure_class ?? null) === 'provider_rejected' && $this->sqlTextFilled($shipment->last_error ?? null)) {
                $flags['provider_rejected'] = true;
            }
            if ($this->courierScanMatches($shipment, $this->inTransitScanNeedles())) {
                $flags['in_transit'] = true;
            }

            if (! $tracksProvider) {
                continue;
            }

            $track = $shipment->provider_track_normalized ?? null;
            $track = $track === null || $track === '' ? null : (string) $track;
            if ($track === null || $track !== $delivered) {
                $flags['track_not_delivered'] = true;
            }
            if ($track === ShiprocketTrackNormalized::OutForPickup->value) {
                $flags['out_for_pickup'] = true;
            }
            if ($track === ShiprocketTrackNormalized::PickedUp->value) {
                $flags['picked_up'] = true;
            }
            if ($track !== null && in_array($track, $inTransitTracks, true)) {
                $flags['in_transit'] = true;
            }
        }

        if ($tracksProvider) {
            $normalizedAllowsReady = false;
            foreach ($shipments as $shipment) {
                $track = $shipment->provider_track_normalized ?? null;
                $track = $track === null || $track === '' ? null : (string) $track;
                if ($track === null || ! in_array($track, $pastReady, true)) {
                    $normalizedAllowsReady = true;
                    break;
                }
            }
            $scanBlocksReady = false;
            foreach ($shipments as $shipment) {
                if ($this->courierScanMatches($shipment, $this->tracksPastReadyScanNeedles())) {
                    $scanBlocksReady = true;
                    break;
                }
            }
            $flags['track_allows_ready'] = $normalizedAllowsReady && ! $scanBlocksReady;
        } else {
            $scanBlocksReady = false;
            foreach ($shipments as $shipment) {
                if ($this->courierScanMatches($shipment, $this->tracksPastReadyScanNeedles())) {
                    $scanBlocksReady = true;
                    break;
                }
            }
            $flags['track_allows_ready'] = ! $scanBlocksReady;
        }

        return $flags;
    }

    /**
     * @param  list<string>  $needles
     */
    private function courierScanMatches(object $shipment, array $needles): bool
    {
        $activity = strtolower((string) ($shipment->last_scan_activity ?? ''));
        $status = strtolower((string) ($shipment->provider_track_status ?? ''));
        foreach ($needles as $needle) {
            if ($needle !== '' && (str_contains($activity, $needle) || str_contains($status, $needle))) {
                return true;
            }
        }

        return false;
    }

    private function decodeFulfilmentMetadata(mixed $metadata): ?array
    {
        if ($metadata === null) {
            return null;
        }
        if (is_array($metadata)) {
            return $metadata;
        }
        if (! is_string($metadata) || trim($metadata) === '') {
            return null;
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Same result as constrainUnmetQuantityStock for one non-serialized line.
     * NULL metadata, a missing commit timestamp, or a committed qty below the
     * line qty is unmet. Over-commit is met, matching the SQL `<` comparison.
     */
    private function quantityCommittedIsBelowLine(?array $metadata, int $itemId, int $qty): bool
    {
        if ($metadata === null || ! array_key_exists('quantity_stock_committed_at', $metadata) || $metadata['quantity_stock_committed_at'] === null) {
            return true;
        }

        $stock = $metadata['quantity_stock'] ?? null;
        $raw = 0;
        if (is_array($stock)) {
            if (array_key_exists((string) $itemId, $stock)) {
                $raw = $stock[(string) $itemId];
            } elseif (array_key_exists($itemId, $stock)) {
                $raw = $stock[$itemId];
            }
        }

        return $this->jsonNumeric($raw) < $qty;
    }

    private function jsonNumeric(mixed $raw): int
    {
        if ($raw === null || $raw === false || $raw === '') {
            return 0;
        }

        if (is_bool($raw)) {
            $number = $raw ? 1 : 0;
        } elseif (is_int($raw) || is_float($raw)) {
            $number = (int) $raw;
        } else {
            $string = trim((string) $raw);
            if (preg_match('/^[+-]?\d+/', $string, $match) === 1) {
                $number = (int) $match[0];
            } else {
                return 0;
            }
        }

        if (DB::connection()->getDriverName() !== 'sqlite' && $number < 0) {
            return PHP_INT_MAX;
        }

        return $number;
    }

    /**
     * @param  array<int, true>  $validInvoiceIds
     */
    private function invoiceIdIsFilled(mixed $id, array $validInvoiceIds): bool
    {
        $int = (int) $id;

        return $int > 0 && isset($validInvoiceIds[$int]);
    }

    private function sqlTextFilled(mixed $value): bool
    {
        return $value !== null && (string) $value !== '';
    }

    private function forceMysqlIndex(Builder $query, string $index): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $query->getQuery()->from(DB::raw('`hardware_fulfilments` USE INDEX (`'.$index.'`)'));
    }

    private function metadataQuantityCommittedAtSql(): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "json_extract(hardware_fulfilments.metadata, '$.quantity_stock_committed_at')",
            default => "JSON_UNQUOTE(JSON_EXTRACT(hardware_fulfilments.metadata, '$.quantity_stock_committed_at'))",
        };
    }

    private function metadataQuantityBelowLineSql(): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "CAST(COALESCE(json_extract(hardware_fulfilments.metadata, '$.quantity_stock.' || coi.id), 0) AS INTEGER) < coi.qty",
            default => "CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(hardware_fulfilments.metadata, CONCAT('$.quantity_stock.\"', coi.id, '\"'))), 0) AS UNSIGNED) < coi.qty",
        };
    }

    private function whereNotExcludedByBlockingRefund(Builder $query): void
    {
        HardwareFulfilmentRefundGuard::excludeFulfilmentsWithBlockingRefund($query);
    }

    /**
     * Provider-rejected AWB assignment (RBP2536 pattern): not ordinary AWB Pending.
     */
    private function whereNotProviderRejectedAwbBlocked(Builder $query): void
    {
        $query->whereNotExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->where(function ($join): void {
                    $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                        ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
                })
                ->where('shipments.failure_class', 'provider_rejected')
                ->whereNotNull('shipments.last_error')
                ->where('shipments.last_error', '!=', '');
        });
    }

    /**
     * SQL hook for Exceptions legacy bucket: visible, distinguishable from AWB Pending.
     */
    private function constrainProviderRejectedAwbBlocked(Builder $query): void
    {
        $query->whereNotIn('hardware_fulfilments.state', [
            HardwareFulfilmentState::Shipped->value,
            HardwareFulfilmentState::Synced->value,
            HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
            HardwareFulfilmentState::CancelledPreShipment->value,
            HardwareFulfilmentState::RtoReplacementClosed->value,
            HardwareFulfilmentState::RtoClosedNoReship->value,
        ])->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());

        $this->whereHasAllocatedSerial($query);
        $this->whereHasInvoice($query);
        $this->whereBoundShipment($query);
        $this->whereAwbEmpty($query);
        $query->whereExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->where(function ($join): void {
                    $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                        ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
                })
                ->where('shipments.failure_class', 'provider_rejected')
                ->whereNotNull('shipments.last_error')
                ->where('shipments.last_error', '!=', '');
        });
    }

    private function whereHasInvoice(Builder $query): void
    {
        $query->whereExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('statutory_invoices')
                ->leftJoin('commerce_orders as invoice_commerce', 'invoice_commerce.id', '=', 'hardware_fulfilments.commerce_order_id')
                ->where(function ($invoice): void {
                    $invoice->whereColumn('statutory_invoices.id', 'hardware_fulfilments.statutory_invoice_id')
                        ->orWhereColumn('statutory_invoices.id', 'invoice_commerce.statutory_invoice_id');
                })
                ->whereNotNull('statutory_invoices.invoice_number')
                ->where('statutory_invoices.invoice_number', '!=', '');
        });
    }

    private function whereBoundShipment(Builder $query): void
    {
        $query->whereExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->where(function ($join): void {
                    $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                        ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
                })
                ->whereNotNull('shipments.external_order_id')
                ->where('shipments.external_order_id', '!=', '')
                ->whereNotNull('shipments.external_shipment_id')
                ->where('shipments.external_shipment_id', '!=', '');
        });
    }

    private function whereAwbFilled(Builder $query): void
    {
        $query->where(function (Builder $awb): void {
            $awb->where(function (Builder $hf): void {
                $hf->whereNotNull('hardware_fulfilments.awb')
                    ->where('hardware_fulfilments.awb', '!=', '');
            })->orWhereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('shipments')
                    ->where(function ($join): void {
                        $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                            ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
                    })
                    ->whereNotNull('shipments.awb')
                    ->where('shipments.awb', '!=', '');
            });
        });
    }

    private function whereAwbEmpty(Builder $query): void
    {
        $query->where(function (Builder $awb): void {
            $awb->whereNull('hardware_fulfilments.awb')
                ->orWhere('hardware_fulfilments.awb', '');
        })->whereNotExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->where(function ($join): void {
                    $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                        ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
                })
                ->whereNotNull('shipments.awb')
                ->where('shipments.awb', '!=', '');
        });
    }

    /**
     * @param  list<string>  $values
     */
    private function whereShipmentTrackIn(Builder $query, array $values): void
    {
        if (! $this->shipmentsHaveProviderTrack()) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->whereExists(function ($sub) use ($values): void {
            $this->constrainBoundShipment($sub);
            $sub->whereIn('shipments.provider_track_normalized', $values);
        });
    }

    /**
     * @param  list<string>  $values
     */
    private function whereShipmentTrackNotIn(Builder $query, array $values): void
    {
        if (! $this->shipmentsHaveProviderTrack()) {
            return;
        }

        $query->whereExists(function ($sub) use ($values): void {
            $this->constrainBoundShipment($sub);
            $sub->where(function ($track) use ($values): void {
                $track->whereNull('shipments.provider_track_normalized')
                    ->orWhereNotIn('shipments.provider_track_normalized', $values);
            });
        });
    }

    private function constrainBoundShipment($sub): void
    {
        $sub->selectRaw('1')
            ->from('shipments')
            ->where(function ($join): void {
                $join->whereColumn('shipments.id', 'hardware_fulfilments.shipment_id')
                    ->orWhereColumn('shipments.hardware_fulfilment_id', 'hardware_fulfilments.id');
            });
    }

    private function shipmentsHaveProviderTrack(): bool
    {
        return $this->hasProviderTrackColumn ??= $this->shipmentHasColumn('provider_track_normalized');
    }

    private function shipmentHasColumn(string $column): bool
    {
        $this->shipmentColumnMap ??= array_fill_keys(Schema::getColumnListing('shipments'), true);

        return isset($this->shipmentColumnMap[$column]);
    }

    private function whereMissingSkuMap(Builder $query): void
    {
        $query->where($this->missingSkuMapConstraint());
    }

    private function whereHasSkuMap(Builder $query): void
    {
        $query->whereNot($this->missingSkuMapConstraint());
    }

    /**
     * @return \Closure(Builder): void
     */
    private function missingSkuMapConstraint(): \Closure
    {
        return function (Builder $query): void {
            $query->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('commerce_order_items as coi')
                    ->whereColumn('coi.commerce_order_id', 'hardware_fulfilments.commerce_order_id')
                    ->where(function ($physical): void {
                        $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                            ->orWhereNotNull('coi.model_id');
                    })
                    ->where(function ($missing): void {
                        $missing->whereNull('coi.model_id')
                            ->orWhere('coi.model_id', '<', 1)
                            ->orWhereNotExists(function ($map): void {
                                $map->selectRaw('1')
                                    ->from('channel_sku_maps')
                                    ->join('inventory_products', 'inventory_products.id', '=', 'channel_sku_maps.inventory_product_id')
                                    ->whereColumn('channel_sku_maps.channel', 'hardware_fulfilments.channel')
                                    ->whereColumn('channel_sku_maps.model_id', 'coi.model_id')
                                    ->where('inventory_products.is_active', true);
                            });
                    });
            });
        };
    }

    private function awaitingMappingOrderQuery(Carbon $fromIst, Carbon $toIst, string $search): Builder
    {
        $fromBound = HardwareFulfilmentEligibility::createdAtSqlBound($fromIst);
        $toBound = HardwareFulfilmentEligibility::createdAtSqlBound($toIst);

        $query = $this->rdeWithoutFulfilment()
            ->cashfreeVerified()
            ->whereNotIn('orders.order_id', $this->ownerBlockedSourceIds())
            ->where(function (Builder $inner): void {
                $inner->whereNull('orders.serial_number')->orWhere('orders.serial_number', '');
            })
            ->where(function (Builder $inner): void {
                $inner->whereNull('orders.transaction_id')->orWhere('orders.transaction_id', '');
            })
            ->where('orders.created_at', '>=', $fromBound)
            ->where('orders.created_at', '<=', $toBound)
            ->where(function (Builder $linked): void {
                $linked->whereExists(function ($commerce): void {
                    $this->constrainAwaitingMappingCommerce($commerce, 'commerce_orders.support_order_id', 'orders.id');
                })->orWhereExists(function ($commerce): void {
                    $this->constrainAwaitingMappingCommerce($commerce, 'commerce_orders.source_id', 'orders.order_id');
                });
            });
        $this->applyOrderSearch($query, $search);

        return $query;
    }

    /**
     * Split the support-order / source-id OR so each probe can use its index.
     * (A OR B) AND tender AND unmapped-line is the same as the two exists arms.
     */
    private function constrainAwaitingMappingCommerce($commerce, string $commerceColumn, string $orderColumn): void
    {
        $commerce->selectRaw('1')
            ->from('commerce_orders')
            ->whereColumn($commerceColumn, $orderColumn)
            ->where(function ($tender): void {
                $tender->whereNull('commerce_orders.wallet_tender_amount')
                    ->orWhere('commerce_orders.wallet_tender_amount', '<', 0.01);
            })
            ->whereExists(function ($item): void {
                $item->selectRaw('1')
                    ->from('commerce_order_items as coi')
                    ->whereColumn('coi.commerce_order_id', 'commerce_orders.id')
                    ->where(function ($physical): void {
                        $physical->where('coi.shipping_line_kind', HardwareFulfilmentEligibility::PHYSICAL_LINE_KIND)
                            ->orWhereNotNull('coi.model_id');
                    })
                    ->where(function ($missing): void {
                        $missing->whereNull('coi.model_id')
                            ->orWhere('coi.model_id', '<', 1)
                            ->orWhereNotExists(function ($map): void {
                                $map->selectRaw('1')
                                    ->from('channel_sku_maps')
                                    ->join('inventory_products', 'inventory_products.id', '=', 'channel_sku_maps.inventory_product_id')
                                    ->whereColumn('channel_sku_maps.channel', 'commerce_orders.channel')
                                    ->whereColumn('channel_sku_maps.model_id', 'coi.model_id')
                                    ->where('inventory_products.is_active', true);
                            });
                    });
            });
    }

    private function windowedRinQuery(Carbon $fromIst, Carbon $toIst, string $search): Builder
    {
        $fromBound = HardwareFulfilmentEligibility::createdAtSqlBound($fromIst);
        $toBound = HardwareFulfilmentEligibility::createdAtSqlBound($toIst);

        $query = Order::query()
            ->where('orders.order_id', 'like', 'RIN%')
            ->where('orders.created_at', '>=', $fromBound)
            ->where('orders.created_at', '<=', $toBound)
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('hardware_fulfilments')
                    ->whereColumn('hardware_fulfilments.source_id', 'orders.order_id');
            });
        $this->applyOrderSearch($query, $search);

        return $query;
    }

    private function rdeWithoutFulfilment(): Builder
    {
        return Order::query()
            ->where(function (Builder $query): void {
                foreach (HardwareFulfilmentEligibility::HARDWARE_SOURCE_PREFIXES as $prefix) {
                    $query->orWhere('orders.order_id', 'like', $prefix.'%');
                }
            })
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('hardware_fulfilments')
                    ->whereColumn('hardware_fulfilments.source_id', 'orders.order_id');
            })
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('hardware_fulfilments')
                    ->whereNotNull('hardware_fulfilments.support_order_id')
                    ->whereColumn('hardware_fulfilments.support_order_id', 'orders.id');
            });
    }

    private function applyFulfilmentSearch(Builder $query, string $search): void
    {
        $lookup = HardwareWorkspaceSearchLookup::classify($search);
        if ($lookup['kind'] === 'none') {
            return;
        }

        if ($lookup['kind'] === 'order_id') {
            $query->where('hardware_fulfilments.source_id', 'like', $lookup['prefix']);

            return;
        }

        if ($lookup['kind'] === 'serial') {
            $prefix = $lookup['prefix'];
            $query->where(function (Builder $inner) use ($prefix): void {
                $inner->where('hardware_fulfilments.source_id', 'like', $prefix)
                    ->orWhereIn('hardware_fulfilments.id', function ($sub) use ($prefix): void {
                        $sub->select('hardware_fulfilment_serials.hardware_fulfilment_id')
                            ->from('hardware_fulfilment_serials')
                            ->where('hardware_fulfilment_serials.serial_number', 'like', $prefix);
                    });
            });

            return;
        }

        if ($lookup['kind'] === 'phone') {
            $prefix = $lookup['prefix'];
            $query->whereExists(function ($sub) use ($prefix): void {
                $sub->selectRaw('1')
                    ->from('orders')
                    ->whereColumn('orders.order_id', 'hardware_fulfilments.source_id')
                    ->where('orders.customer_phone', 'like', $prefix);
            });

            return;
        }

        $like = $lookup['prefix'];
        $query->where(function (Builder $inner) use ($like): void {
            $inner->where('hardware_fulfilments.source_id', 'like', $like)
                ->orWhereExists(function ($sub) use ($like): void {
                    $sub->selectRaw('1')
                        ->from('commerce_orders')
                        ->whereColumn('commerce_orders.id', 'hardware_fulfilments.commerce_order_id')
                        ->where('commerce_orders.customer_name', 'like', $like);
                })
                ->orWhereExists(function ($sub) use ($like): void {
                    $sub->selectRaw('1')
                        ->from('hardware_fulfilment_serials')
                        ->whereColumn('hardware_fulfilment_serials.hardware_fulfilment_id', 'hardware_fulfilments.id')
                        ->where('hardware_fulfilment_serials.serial_number', 'like', $like);
                })
                ->orWhereExists(function ($sub) use ($like): void {
                    $sub->selectRaw('1')
                        ->from('commerce_order_items as search_coi')
                        ->whereColumn('search_coi.commerce_order_id', 'hardware_fulfilments.commerce_order_id')
                        ->where(function ($product) use ($like): void {
                            $product->where('search_coi.sku', 'like', $like)
                                ->orWhere('search_coi.catalog_sku', 'like', $like)
                                ->orWhere('search_coi.description', 'like', $like);
                        });
                });
        });
    }

    private function applyOrderSearch(Builder $query, string $search): void
    {
        $lookup = HardwareWorkspaceSearchLookup::classify($search);
        if ($lookup['kind'] === 'none') {
            return;
        }

        if ($lookup['kind'] === 'order_id' || $lookup['kind'] === 'serial') {
            $query->where('orders.order_id', 'like', $lookup['prefix']);

            return;
        }

        if ($lookup['kind'] === 'phone') {
            $query->where('orders.customer_phone', 'like', $lookup['prefix']);

            return;
        }

        $like = $lookup['prefix'];
        $query->where(function (Builder $inner) use ($like): void {
            $inner->where('orders.order_id', 'like', $like)
                ->orWhere('orders.customer_name', 'like', $like);
        });
    }

    /**
     * Order-id and serial searches skip arms that cannot match the token, so a
     * prefix lookup does not also scan awaiting-mapping / RIN windows.
     *
     * @return list<Builder>
     */
    private function orderArms(
        Carbon $fromIst,
        Carbon $toIst,
        string $search,
        bool $workCandidates,
        bool $awaitingMapping,
        bool $rin,
    ): array {
        $lookup = HardwareWorkspaceSearchLookup::classify($search);
        $arms = [];

        if ($workCandidates && HardwareWorkspaceSearchLookup::includesHardwareSourceOrders($lookup)) {
            $arms[] = $this->workCandidateOrderQuery($fromIst, $toIst, $search);
        }

        if ($awaitingMapping && HardwareWorkspaceSearchLookup::includesHardwareSourceOrders($lookup)) {
            $arms[] = $this->awaitingMappingOrderQuery($fromIst, $toIst, $search);
        }

        if ($rin && HardwareWorkspaceSearchLookup::includesRinOrders($lookup)) {
            $arms[] = $this->windowedRinQuery($fromIst, $toIst, $search);
        }

        return $arms;
    }

    /**
     * @param  list<Builder>  $orderQueries
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function identifierPageOrFulfilment(
        Builder $hfQuery,
        array $orderQueries,
        int $page,
        int $perPage,
        ?int $offsetOverride,
        ?int $limitOverride,
        bool $fastSlice = false,
        ?int $knownTotal = null,
    ): array {
        if ($orderQueries === []) {
            return $this->fulfilmentPage($hfQuery, $page, $perPage, $offsetOverride, $limitOverride, $fastSlice, $knownTotal);
        }

        return $this->unionIdentifierPage($hfQuery, $orderQueries, $page, $perPage, $offsetOverride, $limitOverride, $fastSlice, $knownTotal);
    }

    private function fulfilmentCount(Builder $query): int
    {
        return (clone $query)->count();
    }

    /**
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function fulfilmentPage(
        Builder $query,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
        bool $fastSlice = false,
        ?int $knownTotal = null,
    ): array {
        $offset = $offsetOverride ?? max(0, ($page - 1) * $perPage);
        $limit = $limitOverride ?? $perPage;
        $ids = (clone $query)
            ->orderByDesc('hardware_fulfilments.id')
            ->offset(max(0, $offset))
            ->limit($limit)
            ->pluck('hardware_fulfilments.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $total = $fastSlice && $knownTotal !== null
            ? $knownTotal
            : (clone $query)->count();

        return [
            'fulfilment_ids' => $ids,
            'order_ids' => [],
            'total' => $total,
        ];
    }

    /**
     * Identifier UNION with SQL OFFSET/LIMIT. Does not load fulfilment models.
     *
     * @param  list<Builder>  $orderQueries
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function unionIdentifierPage(
        Builder $hfQuery,
        array $orderQueries,
        int $page,
        int $perPage,
        ?int $offsetOverride = null,
        ?int $limitOverride = null,
        bool $fastSlice = false,
        ?int $knownTotal = null,
    ): array {
        if ($fastSlice && $knownTotal !== null) {
            return $this->fastLimitUnionIdentifierPage(
                $hfQuery,
                $orderQueries,
                $page,
                $perPage,
                $offsetOverride,
                $limitOverride,
                $knownTotal,
            );
        }

        if ($this->progressiveTextSearchSkipsCount()) {
            return $this->progressiveTextChunkWithoutCount(
                $hfQuery,
                $orderQueries,
                $page,
                $perPage,
                $offsetOverride,
                $limitOverride,
            );
        }

        $union = $this->identifierUnion($hfQuery, $orderQueries);

        $total = DB::query()->fromSub($union, 'hardware_identifier_page')->count();
        $offset = $offsetOverride ?? max(0, ($page - 1) * $perPage);
        $limit = $limitOverride ?? $perPage;
        $slice = DB::query()->fromSub($union, 'hardware_identifier_page')
            ->orderByDesc('sort_at')
            ->offset(max(0, $offset))
            ->limit($limit)
            ->get();

        return $this->identifierSliceResult($slice, $total);
    }

    /**
     * Name search on a progressive chunk must not COUNT(*) the union. Indexed
     * order-id / serial / phone searches never reach this path.
     */
    private function progressiveTextSearchSkipsCount(): bool
    {
        $request = request();
        if ($request === null || ! $request->boolean('hw_progressive') || ! $request->filled('hw_chunk_limit')) {
            return false;
        }

        return HardwareWorkspaceSearchLookup::classify((string) $request->query('q', ''))['kind'] === 'text';
    }

    /**
     * @param  list<Builder>  $orderQueries
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function progressiveTextChunkWithoutCount(
        Builder $hfQuery,
        array $orderQueries,
        int $page,
        int $perPage,
        ?int $offsetOverride,
        ?int $limitOverride,
    ): array {
        $offset = max(0, $offsetOverride ?? max(0, ($page - 1) * $perPage));
        $limit = $limitOverride ?? $perPage;
        $pageSet = $this->fastLimitUnionIdentifierPage(
            $hfQuery,
            $orderQueries,
            $page,
            $perPage,
            $offsetOverride,
            $limitOverride,
            0,
        );
        $returned = count($pageSet['fulfilment_ids']) + count($pageSet['order_ids']);
        $pageSet['total'] = $returned < $limit ? $offset + $returned : $offset + $returned + 1;

        return $pageSet;
    }

    /**
     * Progressive Shipping / All Active slice. Each arm stops at LIMIT instead of
     * materialising the union for COUNT(*) and a full derived-table sort.
     *
     * @param  list<Builder>  $orderQueries
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function fastLimitUnionIdentifierPage(
        Builder $hfQuery,
        array $orderQueries,
        int $page,
        int $perPage,
        ?int $offsetOverride,
        ?int $limitOverride,
        int $knownTotal,
    ): array {
        $offset = max(0, $offsetOverride ?? max(0, ($page - 1) * $perPage));
        $limit = $limitOverride ?? $perPage;
        $window = $offset + $limit;
        $candidates = [];

        $fulfilmentRows = (clone $hfQuery)
            ->leftJoin('commerce_orders as hw_sort_co', 'hw_sort_co.id', '=', 'hardware_fulfilments.commerce_order_id')
            ->selectRaw("'hf' as kind, hardware_fulfilments.id as id, COALESCE(hw_sort_co.ordered_at, hardware_fulfilments.ingested_at) as sort_at")
            ->orderByDesc('hardware_fulfilments.id')
            ->limit($window)
            ->get();
        foreach ($fulfilmentRows as $row) {
            $candidates[] = $row;
        }

        foreach ($orderQueries as $orderQuery) {
            $orderRows = (clone $orderQuery)
                ->selectRaw("'order' as kind, orders.id as id, orders.created_at as sort_at")
                ->orderByDesc('orders.id')
                ->limit($window)
                ->get();
            foreach ($orderRows as $row) {
                $candidates[] = $row;
            }
        }

        usort($candidates, static function (object $left, object $right): int {
            $bySort = strcmp((string) $right->sort_at, (string) $left->sort_at);
            if ($bySort !== 0) {
                return $bySort;
            }

            return ((int) $right->id) <=> ((int) $left->id);
        });

        return $this->identifierSliceResult(array_slice($candidates, $offset, $limit), $knownTotal);
    }

    /**
     * @param  list<Builder>  $orderQueries
     * @return array{
     *     entries: list<array{kind: string, id: int}>,
     *     fulfilment_ids: list<int>,
     *     order_ids: list<int>,
     *     total: int
     * }
     */
    private function orderedUnionIdentifiers(Builder $hfQuery, array $orderQueries): array
    {
        $rows = DB::query()->fromSub($this->identifierUnion($hfQuery, $orderQueries), 'hardware_identifier_page')
            ->orderByDesc('sort_at')
            ->get();

        $entries = [];
        $fulfilmentIds = [];
        $orderIds = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            if ((string) $row->kind === 'hf') {
                $entries[] = ['kind' => 'hf', 'id' => $id];
                $fulfilmentIds[] = $id;
            } else {
                $entries[] = ['kind' => 'order', 'id' => $id];
                $orderIds[] = $id;
            }
        }

        return [
            'entries' => $entries,
            'fulfilment_ids' => $fulfilmentIds,
            'order_ids' => $orderIds,
            'total' => count($entries),
        ];
    }

    /**
     * @param  list<Builder>  $orderQueries
     */
    private function identifierUnion(Builder $hfQuery, array $orderQueries): Builder
    {
        $union = (clone $hfQuery)
            ->leftJoin('commerce_orders as hw_sort_co', 'hw_sort_co.id', '=', 'hardware_fulfilments.commerce_order_id')
            ->selectRaw("'hf' as kind, hardware_fulfilments.id as id, COALESCE(hw_sort_co.ordered_at, hardware_fulfilments.ingested_at) as sort_at");

        foreach ($orderQueries as $orderQuery) {
            $union = $union->unionAll(
                (clone $orderQuery)->selectRaw("'order' as kind, orders.id as id, orders.created_at as sort_at")
            );
        }

        return $union;
    }

    /**
     * @param  iterable<int, object>  $slice
     * @return array{fulfilment_ids: list<int>, order_ids: list<int>, total: int}
     */
    private function identifierSliceResult(iterable $slice, int $total): array
    {
        $fulfilmentIds = [];
        $orderIds = [];
        foreach ($slice as $row) {
            if ((string) $row->kind === 'hf') {
                $fulfilmentIds[] = (int) $row->id;
            } else {
                $orderIds[] = (int) $row->id;
            }
        }

        return [
            'fulfilment_ids' => $fulfilmentIds,
            'order_ids' => $orderIds,
            'total' => $total,
        ];
    }

    private function workCandidateOrderQuery(Carbon $fromIst, Carbon $toIst, string $search): Builder
    {
        $blocked = $this->ownerBlockedSourceIds();
        $fromBound = HardwareFulfilmentEligibility::createdAtSqlBound($fromIst);
        $toBound = HardwareFulfilmentEligibility::createdAtSqlBound($toIst);

        $query = $this->rdeWithoutFulfilment()
            ->where('orders.created_at', '>=', $fromBound)
            ->where('orders.created_at', '<=', $toBound)
            ->where(function (Builder $inner) use ($blocked): void {
                $inner->where(function (Builder $review) use ($blocked): void {
                    $review->whereNotIn('orders.order_id', $blocked)
                        ->where(function (Builder $paid): void {
                            $paid->whereNotNull('orders.cashfree_payment_id')
                                ->where('orders.cashfree_payment_id', '!=', '');
                        })
                        ->where(function (Builder $serial): void {
                            $serial->whereNull('orders.serial_number')->orWhere('orders.serial_number', '');
                        })
                        ->where(function (Builder $tx): void {
                            $tx->whereNull('orders.transaction_id')->orWhere('orders.transaction_id', '');
                        });
                });
                if ($blocked !== []) {
                    $inner->orWhereIn('orders.order_id', $blocked);
                }
            });
        $this->applyOrderSearch($query, $search);

        return $query;
    }

    /**
     * @return list<string>
     */
    private function ownerBlockedSourceIds(): array
    {
        return array_values(array_unique(array_merge(
            HardwareFulfilmentEligibility::FROZEN_SOURCE_IDS,
            HardwareFulfilmentEligibility::HOLD_SOURCE_IDS,
            HardwareFulfilmentEligibility::BLOCKED_UNTIL_AUTHORIZED_SOURCE_IDS,
        )));
    }
}
