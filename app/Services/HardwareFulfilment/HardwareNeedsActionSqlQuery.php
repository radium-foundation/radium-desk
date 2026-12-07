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

    /**
     * Tab totals for the hardware workspace.
     *
     * Active buckets share one pass over hardware_fulfilments. Stock, invoice,
     * and shipment predicates — including JSON metadata — are projected once
     * per row and summed, instead of eight separate COUNT(*) scans.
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
        $completed = $this->fulfilmentCount($this->completedQuery($search));
        $outForPickup = $buckets['out_for_pickup'];
        $pickedUp = $buckets['picked_up'];
        $inTransit = $buckets['in_transit'];
        $readyForPickup = $buckets['ready_for_pickup'];

        $needsAction = $mapping + $awaitingSerial + $awbPending;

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
     * Paid hardware orders created on or after 7 Dec 2026 00:00 IST.
     *
     * Drives from hardware_fulfilments.created_at, then keeps every active
     * shipment state. Dismissed review follow-ups stay in the audit table
     * and drop out of this queue.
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
        $query = HardwareFulfilment::query()
            ->whereIn('state', [
                HardwareFulfilmentState::Shipped->value,
                HardwareFulfilmentState::Synced->value,
            ]);
        $this->applyFulfilmentSearch($query, $search);

        return $query;
    }

    private function constrainAwbPending(Builder $query): void
    {
        $this->whereHasAllocatedSerial($query);
        $this->whereHasInvoice($query);
        $this->whereBoundShipment($query);
        $this->whereAwbEmpty($query);
        $this->whereNotProviderRejectedAwbBlocked($query);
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
            ])
            ->whereNotIn('hardware_fulfilments.source_id', $this->ownerBlockedSourceIds());
        $this->whereNotExcludedByBlockingRefund($query);
        $this->applyFulfilmentSearch($query, $search);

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
     * One grouped pass for every active-fulfilment tab that used to COUNT(*) separately.
     *
     * @return array{
     *     mapping: int,
     *     awaiting_serial: int,
     *     awb_pending: int,
     *     shipping: int,
     *     out_for_pickup: int,
     *     picked_up: int,
     *     in_transit: int,
     *     ready_for_pickup: int
     * }
     */
    private function activeFulfilmentBucketCounts(string $search): array
    {
        $flags = [
            'unmet' => function (Builder $query): void {
                $this->whereUnmetPhysicalStockAllocation($query);
            },
            'missing_sku' => function (Builder $query): void {
                $this->whereMissingSkuMap($query);
            },
            'has_invoice' => function (Builder $query): void {
                $this->whereHasInvoice($query);
            },
            'has_bound_shipment' => function (Builder $query): void {
                $this->whereBoundShipment($query);
            },
            'awb_empty' => function (Builder $query): void {
                $this->whereAwbEmpty($query);
            },
            'awb_filled' => function (Builder $query): void {
                $this->whereAwbFilled($query);
            },
            'not_provider_rejected' => function (Builder $query): void {
                $this->whereNotProviderRejectedAwbBlocked($query);
            },
            'track_not_delivered' => function (Builder $query): void {
                $this->whereShipmentTrackNotIn($query, [ShiprocketTrackNormalized::Delivered->value]);
            },
            'track_out_for_pickup' => function (Builder $query): void {
                $this->whereShipmentTrackIn($query, [ShiprocketTrackNormalized::OutForPickup->value]);
            },
            'track_picked_up' => function (Builder $query): void {
                $this->whereShipmentTrackIn($query, [ShiprocketTrackNormalized::PickedUp->value]);
            },
            'track_in_transit' => function (Builder $query): void {
                $query->where(function (Builder $movement): void {
                    $movement->where(function (Builder $normalized): void {
                        $this->whereShipmentTrackIn($normalized, $this->inTransitTrackValues());
                    })->orWhere(function (Builder $scan): void {
                        $this->whereCourierScanText($scan, $this->inTransitScanNeedles());
                    });
                });
            },
            'ready_marked' => function (Builder $query): void {
                $query->whereNotNull('hardware_fulfilments.ready_for_pickup_at');
            },
            'track_not_ready_block' => function (Builder $query): void {
                $this->whereShipmentTrackNotIn($query, $this->tracksPastReadyForPickup());
                $query->where(function (Builder $scan): void {
                    $this->whereNoCourierScanText($scan, $this->tracksPastReadyScanNeedles());
                });
            },
        ];

        $inner = $this->activeFulfilmentQuery($search);
        $selects = [];
        $selectBindings = [];
        foreach ($flags as $alias => $constrain) {
            $predicate = $this->compiledBooleanPredicate($constrain);
            $selects[] = 'CASE WHEN ('.$predicate['sql'].') THEN 1 ELSE 0 END as '.$alias;
            array_push($selectBindings, ...$predicate['bindings']);
        }
        $inner->selectRaw(implode(', ', $selects), $selectBindings);

        $row = DB::query()
            ->fromSub($inner, 'hf_flags')
            ->selectRaw(<<<'SQL'
                SUM(CASE WHEN unmet = 1 AND missing_sku = 1 THEN 1 ELSE 0 END) as mapping,
                SUM(CASE WHEN unmet = 1 AND missing_sku = 0 THEN 1 ELSE 0 END) as awaiting_serial,
                SUM(CASE WHEN unmet = 0 AND has_invoice = 1 AND has_bound_shipment = 1 AND awb_empty = 1 AND not_provider_rejected = 1 THEN 1 ELSE 0 END) as awb_pending,
                SUM(CASE WHEN unmet = 0 AND has_invoice = 1 AND has_bound_shipment = 1 AND awb_filled = 1 AND track_not_delivered = 1 THEN 1 ELSE 0 END) as shipping,
                SUM(CASE WHEN unmet = 0 AND has_invoice = 1 AND has_bound_shipment = 1 AND awb_filled = 1 AND track_not_delivered = 1 AND track_out_for_pickup = 1 THEN 1 ELSE 0 END) as out_for_pickup,
                SUM(CASE WHEN unmet = 0 AND has_invoice = 1 AND has_bound_shipment = 1 AND awb_filled = 1 AND track_not_delivered = 1 AND track_picked_up = 1 THEN 1 ELSE 0 END) as picked_up,
                SUM(CASE WHEN unmet = 0 AND has_invoice = 1 AND has_bound_shipment = 1 AND awb_filled = 1 AND track_not_delivered = 1 AND track_in_transit = 1 THEN 1 ELSE 0 END) as in_transit,
                SUM(CASE WHEN unmet = 0 AND has_invoice = 1 AND has_bound_shipment = 1 AND awb_filled = 1 AND track_not_delivered = 1 AND ready_marked = 1 AND track_not_ready_block = 1 THEN 1 ELSE 0 END) as ready_for_pickup
            SQL)
            ->first();

        return [
            'mapping' => (int) ($row->mapping ?? 0),
            'awaiting_serial' => (int) ($row->awaiting_serial ?? 0),
            'awb_pending' => (int) ($row->awb_pending ?? 0),
            'shipping' => (int) ($row->shipping ?? 0),
            'out_for_pickup' => (int) ($row->out_for_pickup ?? 0),
            'picked_up' => (int) ($row->picked_up ?? 0),
            'in_transit' => (int) ($row->in_transit ?? 0),
            'ready_for_pickup' => (int) ($row->ready_for_pickup ?? 0),
        ];
    }

    /**
     * Compile a fulfilment constraint into a boolean SQL fragment and its bindings.
     * An empty constraint matches every row, matching callers that add no WHERE.
     *
     * @param  \Closure(Builder): void  $constrain
     * @return array{sql: string, bindings: list<mixed>}
     */
    private function compiledBooleanPredicate(\Closure $constrain): array
    {
        $probe = HardwareFulfilment::query();
        $constrain($probe);
        $query = $probe->getQuery();
        $compiled = trim((string) preg_replace(
            '/^where\s+/i',
            '',
            $query->getGrammar()->compileWheres($query),
        ));

        return [
            'sql' => $compiled !== '' ? $compiled : '1 = 1',
            'bindings' => $query->getBindings(),
        ];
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
        return $this->hasProviderTrackColumn ??= Schema::hasColumn('shipments', 'provider_track_normalized');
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
            ->whereExists(function ($commerce): void {
                $commerce->selectRaw('1')
                    ->from('commerce_orders')
                    ->where(function ($join): void {
                        $join->whereColumn('commerce_orders.support_order_id', 'orders.id')
                            ->orWhereColumn('commerce_orders.source_id', 'orders.order_id');
                    })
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
            });
        $this->applyOrderSearch($query, $search);

        return $query;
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
