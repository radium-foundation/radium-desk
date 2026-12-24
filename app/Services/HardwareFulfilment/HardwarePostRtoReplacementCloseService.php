<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\InventoryMovementType;
use App\Enums\InventorySerialStatus;
use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentSerial;
use App\Models\InventoryBranch;
use App\Models\InventorySerial;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Inventory\InventoryStockService;
use App\Support\Inventory\InventorySerialNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HardwarePostRtoReplacementCloseService
{
    public const AUDIT_EVENT = 'hw.fulfilment.post_rto_replace';

    public const EVENT_REASON = 'hardware_post_rto_replacement_closed';

    public function __construct(
        private readonly HardwarePostRtoActionEligibility $eligibility,
        private readonly HardwareSkuMapService $skuMap,
        private readonly HardwareFulfilmentWorkflowService $workflow,
        private readonly InventoryStockService $stock,
        private readonly AuditLogService $audit,
        private readonly HardwareFulfilmentServiceCaseSyncService $serviceCaseSync,
        private readonly HardwareSupportOrderIdentitySyncService $supportOrderIdentitySync,
    ) {}

    public function close(User $actor, HardwareFulfilment $fulfilment, string $serialNumber, ?string $note): HardwareFulfilment
    {
        $serialNumber = InventorySerialNumber::normalize(trim($serialNumber));
        if ($serialNumber === '') {
            throw ValidationException::withMessages([
                'replacement_serial' => 'Choose a replacement serial.',
            ]);
        }

        $note = $this->cleanNote($note);

        return DB::transaction(function () use ($actor, $fulfilment, $serialNumber, $note): HardwareFulfilment {
            $locked = HardwareFulfilment::query()
                ->whereKey($fulfilment->id)
                ->lockForUpdate()
                ->with(['commerceOrder.items', 'serials', 'fulfilmentBranch'])
                ->firstOrFail();

            $this->eligibility->assertEligible($locked);

            $order = $this->requireOrder($locked);
            $item = $this->singlePhysicalItem($order);
            $product = $this->skuMap->requireProduct($order->channel, (int) $item->model_id);
            if (! $product->is_serialized) {
                throw ValidationException::withMessages([
                    'replacement_serial' => 'Replacement serial close applies only to serialized hardware lines.',
                ]);
            }

            $branch = $this->requireBranch($locked);
            $lockedSerials = $this->stock->lockAvailableSerialsForSale($product, $branch, [$serialNumber]);
            if ($lockedSerials === []) {
                throw ValidationException::withMessages([
                    'replacement_serial' => "Serial {$serialNumber} is not available at {$branch->code}.",
                ]);
            }

            $stockSerial = $lockedSerials[0];
            $this->assertSerialAvailableForReplacement($stockSerial, $serialNumber, $branch, $product->id);
            $this->detachReleasedFulfilmentSerialClaims($stockSerial, $serialNumber);

            $position = ((int) HardwareFulfilmentSerial::query()
                ->where('hardware_fulfilment_id', $locked->id)
                ->where('commerce_order_item_id', $item->id)
                ->max('position')) + 1;

            $allocatedAt = now();
            $row = HardwareFulfilmentSerial::query()->create([
                'hardware_fulfilment_id' => $locked->id,
                'commerce_order_item_id' => $item->id,
                'line_no' => $item->line_no,
                'position' => $position,
                'inventory_serial_id' => $stockSerial->id,
                'serial_number' => $serialNumber,
                'status' => HardwareFulfilmentSerialStatus::Allocated,
                'allocated_at' => $allocatedAt,
            ]);

            $this->stock->markSerialSold($stockSerial, $branch);
            $this->stock->recordMovement(
                type: InventoryMovementType::Sale,
                product: $product,
                branch: $branch,
                qty: -1,
                actor: $actor,
                variant: $stockSerial->variant,
                serial: $stockSerial,
                fromStatus: InventorySerialStatus::Available,
                toStatus: InventorySerialStatus::Sold,
                notes: 'hardware_post_rto_replacement:'.$locked->id,
            );

            $metadata = $locked->metadata ?? [];
            $metadata['post_rto_resolution'] = 'replacement_allocated';
            $metadata['replacement_serial'] = $serialNumber;
            $metadata['replacement_serial_id'] = (int) $row->id;
            $metadata['replacement_allocated_by'] = $actor->id;
            $metadata['replacement_allocated_at'] = $allocatedAt->toIso8601String();
            if ($note !== null) {
                $metadata['replacement_note'] = $note;
            }

            $locked->forceFill(['metadata' => $metadata])->save();

            $closed = $this->workflow->transition(
                $locked,
                HardwareFulfilmentState::RtoReplacementClosed,
                actorType: 'user',
                actorId: $actor->id,
                payload: [
                    'reason' => self::EVENT_REASON,
                    'replacement_serial' => $serialNumber,
                    'replacement_serial_id' => (int) $row->id,
                    'replacement_note' => $note,
                    'statutory_invoice_unchanged' => true,
                ],
            );

            $this->audit->log(
                userId: $actor->id,
                event: self::AUDIT_EVENT,
                auditable: $closed,
                oldValues: [
                    'state' => $locked->state?->value,
                    'available_serial' => $serialNumber,
                ],
                newValues: [
                    'state' => HardwareFulfilmentState::RtoReplacementClosed->value,
                    'replacement_serial' => $serialNumber,
                    'replacement_serial_id' => (int) $row->id,
                    'note' => $note,
                    'statutory_invoice_id' => $closed->statutory_invoice_id,
                    'invoice_serials_preserved' => $closed->metadata['invoice_serials'] ?? null,
                ],
            );

            $this->syncSupportOrderAfterReplacement($actor, $closed, $serialNumber);

            return $closed->fresh(['serials.inventorySerial', 'commerceOrder.items']) ?? $closed;
        }, 5);
    }

    private function requireOrder(HardwareFulfilment $fulfilment): CommerceOrder
    {
        $order = $fulfilment->commerceOrder;
        if ($order === null) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Hardware fulfilment is missing its commerce order.',
            ]);
        }

        return $order;
    }

    private function singlePhysicalItem(CommerceOrder $order): CommerceOrderItem
    {
        $items = [];
        foreach ($order->items as $item) {
            if (HardwareFulfilmentEligibility::isPhysicalCommerceItem($item)) {
                $items[] = $item;
            }
        }

        if (count($items) !== 1) {
            throw ValidationException::withMessages([
                'replacement_serial' => 'Post-RTO replacement close supports single-line hardware orders only.',
            ]);
        }

        return $items[0];
    }

    private function requireBranch(HardwareFulfilment $fulfilment): InventoryBranch
    {
        $branch = $fulfilment->fulfilmentBranch;
        if ($branch === null) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Fulfilment branch is required before allocating a replacement serial.',
            ]);
        }

        return $branch;
    }

    private function assertSerialAvailableForReplacement(
        InventorySerial $serial,
        string $number,
        InventoryBranch $branch,
        int $productId,
    ): void {
        if ((int) $serial->branch_id !== (int) $branch->id) {
            throw ValidationException::withMessages([
                'replacement_serial' => "Serial {$number} is not stocked at {$branch->code}.",
            ]);
        }

        if ((int) $serial->product_id !== $productId) {
            throw ValidationException::withMessages([
                'replacement_serial' => "Serial {$number} does not match this fulfilment SKU.",
            ]);
        }

        if ($serial->status !== InventorySerialStatus::Available) {
            throw ValidationException::withMessages([
                'replacement_serial' => "Serial {$number} is not available.",
            ]);
        }

        $taken = HardwareFulfilmentSerial::query()
            ->whereIn('status', [
                HardwareFulfilmentSerialStatus::Pending,
                HardwareFulfilmentSerialStatus::Reserved,
                HardwareFulfilmentSerialStatus::Allocated,
            ])
            ->where(function ($query) use ($serial, $number) {
                $query->where('inventory_serial_id', $serial->id)
                    ->orWhere('serial_number', $number);
            })
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'replacement_serial' => "Serial {$number} is already allocated to a hardware fulfilment.",
            ]);
        }
    }

    private function detachReleasedFulfilmentSerialClaims(InventorySerial $serial, string $number): void
    {
        HardwareFulfilmentSerial::query()
            ->where('status', HardwareFulfilmentSerialStatus::Released)
            ->where(function ($query) use ($serial, $number) {
                $query->where('inventory_serial_id', $serial->id)
                    ->orWhere('serial_number', $number);
            })
            ->update([
                'inventory_serial_id' => null,
                'serial_number' => null,
            ]);
    }

    private function cleanNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $trimmed = trim($note);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 2000);
    }

    private function syncSupportOrderAfterReplacement(
        User $actor,
        HardwareFulfilment $fulfilment,
        string $replacementSerial,
    ): void {
        $supportOrder = $this->serviceCaseSync->resolveSupportOrder($fulfilment);
        if (! $supportOrder instanceof Order) {
            return;
        }

        $locked = Order::query()->whereKey($supportOrder->id)->lockForUpdate()->first();
        if ($locked === null) {
            return;
        }

        $previousSerial = trim((string) ($locked->serial_number ?? ''));
        $previousSerial = $previousSerial !== '' ? $previousSerial : null;

        $this->supportOrderIdentitySync->syncSupportOrderSerial(
            order: $locked,
            fulfilment: $fulfilment,
            targetSerial: $replacementSerial,
            actor: $actor,
            source: self::EVENT_REASON,
            overwriteExisting: true,
            persist: true,
        );

        $this->supportOrderIdentitySync->backfillBlankProductFields(
            order: $locked->fresh() ?? $locked,
            fulfilment: $fulfilment,
            actor: $actor,
            source: self::EVENT_REASON,
            persist: true,
        );

        $freshOrder = $locked->fresh() ?? $locked;
        foreach ($this->supportOrderIdentitySync->openIncidentsForOrder($freshOrder) as $incident) {
            $this->supportOrderIdentitySync->recordPostRtoReplacementRemark(
                incident: $incident,
                actor: $actor,
                replacementSerial: $replacementSerial,
                previousSerial: $previousSerial,
            );
        }
    }
}
