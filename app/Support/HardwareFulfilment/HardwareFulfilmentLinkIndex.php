<?php

namespace App\Support\HardwareFulfilment;

use App\Models\HardwareFulfilment;
use App\Models\InventoryBranch;
use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * Request-scoped fulfilment lookup for dashboard rows.
 */
final class HardwareFulfilmentLinkIndex
{
    /** @var array<int, HardwareFulfilment|null> */
    private array $bySupportOrderId = [];

    /** @var array<string, HardwareFulfilment|null> */
    private array $bySourceId = [];

    /** @var array<int, true> */
    private array $primedOrderIds = [];

    /**
     * @param  iterable<int, mixed>  $orders
     */
    public function prime(iterable $orders): void
    {
        $pending = [];

        foreach ($orders as $order) {
            if (! $order instanceof Order || $order->id === null) {
                continue;
            }

            $id = (int) $order->id;
            if (isset($this->primedOrderIds[$id])) {
                continue;
            }

            $pending[$id] = $order;
        }

        if ($pending === []) {
            return;
        }

        $supportRows = HardwareFulfilment::query()
            ->whereIn('support_order_id', array_keys($pending))
            ->orderBy('id')
            ->get();

        foreach ($supportRows as $row) {
            $supportOrderId = (int) $row->support_order_id;
            if (! array_key_exists($supportOrderId, $this->bySupportOrderId)) {
                $this->bySupportOrderId[$supportOrderId] = $row;
            }
        }

        $missingSourceIds = [];
        foreach ($pending as $id => $order) {
            if (! array_key_exists($id, $this->bySupportOrderId)) {
                $this->bySupportOrderId[$id] = null;
            }

            if ($this->bySupportOrderId[$id] !== null) {
                continue;
            }

            $sourceId = trim((string) $order->order_id);
            if ($sourceId !== '' && ! array_key_exists($sourceId, $this->bySourceId)) {
                $missingSourceIds[$sourceId] = $sourceId;
            }
        }

        if ($missingSourceIds !== []) {
            $sourceRows = HardwareFulfilment::query()
                ->whereIn('source_id', array_values($missingSourceIds))
                ->orderBy('id')
                ->get();

            foreach ($sourceRows as $row) {
                $sourceId = (string) $row->source_id;
                if (! array_key_exists($sourceId, $this->bySourceId)) {
                    $this->bySourceId[$sourceId] = $row;
                }
            }

            foreach ($missingSourceIds as $sourceId) {
                if (! array_key_exists($sourceId, $this->bySourceId)) {
                    $this->bySourceId[$sourceId] = null;
                }
            }
        }

        $this->primeBranches(collect($this->bySupportOrderId)->merge($this->bySourceId));

        foreach (array_keys($pending) as $id) {
            $this->primedOrderIds[$id] = true;
        }
    }

    public function contains(Order $order): bool
    {
        return $order->id !== null && isset($this->primedOrderIds[(int) $order->id]);
    }

    public function get(Order $order): ?HardwareFulfilment
    {
        $id = (int) $order->id;
        $bySupport = $this->bySupportOrderId[$id] ?? null;
        if ($bySupport !== null) {
            return $bySupport;
        }

        $sourceId = trim((string) $order->order_id);
        if ($sourceId === '') {
            return null;
        }

        return $this->bySourceId[$sourceId] ?? null;
    }

    /**
     * @param  Collection<int, HardwareFulfilment|null>  $fulfilments
     */
    private function primeBranches(Collection $fulfilments): void
    {
        $branchIds = [];

        foreach ($fulfilments as $fulfilment) {
            if (! $fulfilment instanceof HardwareFulfilment || $fulfilment->fulfilment_branch_id === null) {
                continue;
            }

            if ($fulfilment->relationLoaded('fulfilmentBranch')) {
                continue;
            }

            $branchIds[(int) $fulfilment->fulfilment_branch_id] = (int) $fulfilment->fulfilment_branch_id;
        }

        if ($branchIds === []) {
            return;
        }

        $branches = InventoryBranch::query()
            ->whereIn('id', array_values($branchIds))
            ->get()
            ->keyBy(fn (InventoryBranch $branch): int => (int) $branch->id);

        foreach ($fulfilments as $fulfilment) {
            if (! $fulfilment instanceof HardwareFulfilment || $fulfilment->fulfilment_branch_id === null) {
                continue;
            }

            if ($fulfilment->relationLoaded('fulfilmentBranch')) {
                continue;
            }

            $fulfilment->setRelation(
                'fulfilmentBranch',
                $branches->get((int) $fulfilment->fulfilment_branch_id),
            );
        }
    }
}
