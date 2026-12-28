<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareReturnSerialDisposition;
use App\Enums\InventoryMovementType;
use App\Enums\InventorySerialStatus;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\HardwareFulfilmentSerial;
use App\Models\InventorySerial;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Hardware\HardwarePrePickupCancellationService;
use App\Services\Inventory\InventoryStockService;
use App\Support\HardwareFulfilment\HardwareReturnSerialReleaseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin receive-return for hardware fulfilments.
 * Releases allocated serials back to stock or writes them off.
 * Issued GST invoices and finance journals are never modified.
 */
final class HardwareReturnSerialReleaseService
{
    public const AUDIT_EVENT = 'hw.fulfilment.serial_released';

    public const EVENT_REASON = 'hardware_return_serial_released';

    public const EVENT_REASON_PRE_PICKUP = 'hardware_pre_pickup_cancellation';

    public function __construct(
        private readonly HardwareReturnSerialReleaseEligibility $eligibility,
        private readonly InventoryStockService $stock,
        private readonly AuditLogService $audit,
        private readonly HardwareFulfilmentServiceCaseSyncService $serviceCaseSync,
        private readonly HardwareSupportOrderIdentitySyncService $supportOrderIdentitySync,
        private readonly HardwarePostRtoActionEligibility $postRtoEligibility,
    ) {}

    public function releaseForPrePickupCancellation(User $actor, HardwareFulfilment $fulfilment, string $reason): HardwareFulfilment
    {
        $releases = [];
        foreach ($this->eligibility->allocatedSerials($fulfilment) as $row) {
            $releases[(int) $row->id] = HardwareReturnSerialDisposition::Available->value;
        }

        if ($releases === []) {
            throw ValidationException::withMessages([
                'serials' => 'No allocated serials are available to return to stock.',
            ]);
        }

        return $this->release(
            $actor,
            $fulfilment,
            $releases,
            $reason,
            prePickupCancellation: true,
        );
    }

    /**
     * @param  array<int|string, string>  $releases  fulfilment serial id => disposition
     */
    public function release(
        User $actor,
        HardwareFulfilment $fulfilment,
        array $releases,
        ?string $note,
        bool $prePickupCancellation = false,
    ): HardwareFulfilment {
        if (! $prePickupCancellation) {
            $this->assertActor($actor);
        }

        $note = $this->cleanNote($note);
        $selected = $this->selectedDispositions($releases);
        if ($selected === []) {
            throw ValidationException::withMessages([
                'releases' => 'Choose a disposition for at least one allocated serial.',
            ]);
        }

        return DB::transaction(function () use ($actor, $fulfilment, $selected, $note, $prePickupCancellation): HardwareFulfilment {
            $locked = HardwareFulfilment::query()
                ->whereKey($fulfilment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $ids = array_keys($selected);
            sort($ids, SORT_NUMERIC);

            $rows = HardwareFulfilmentSerial::query()
                ->where('hardware_fulfilment_id', $locked->id)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($rows->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'releases' => 'One or more serials are not allocated on this fulfilment.',
                ]);
            }

            foreach ($rows as $row) {
                if ($row->status !== HardwareFulfilmentSerialStatus::Allocated) {
                    throw ValidationException::withMessages([
                        'serials' => 'Serial '.$this->serialLabel($row, null).' is already released.',
                    ]);
                }
            }

            if (! $prePickupCancellation && ! $this->eligibility->isEligible($locked)) {
                throw ValidationException::withMessages([
                    'fulfilment' => 'Receive return is available for RTO, refunded, canceled AWB, undelivered, or unshipped fulfilments that still have an allocated serial.',
                ]);
            }

            $serialIds = $rows
                ->map(fn (HardwareFulfilmentSerial $row): int => (int) $row->inventory_serial_id)
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->sort()
                ->values();

            $inventory = InventorySerial::query()
                ->whereIn('id', $serialIds->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $released = [];
            foreach ($rows as $row) {
                $disposition = $selected[(int) $row->id];
                $released[] = $this->releaseRow(
                    $actor,
                    $locked,
                    $row,
                    $inventory->get((int) $row->inventory_serial_id),
                    $disposition,
                    $note,
                    $prePickupCancellation,
                );
            }

            $releasedAt = now();
            HardwareFulfilmentEvent::query()->create([
                'hardware_fulfilment_id' => $locked->id,
                'from_state' => $locked->state,
                'to_state' => $locked->state,
                'actor_type' => 'user',
                'actor_id' => $actor->id,
                'payload' => [
                    'reason' => $prePickupCancellation ? self::EVENT_REASON_PRE_PICKUP : self::EVENT_REASON,
                    'actor_user_id' => $actor->id,
                    'note' => $note,
                    'released_at' => $releasedAt->toIso8601String(),
                    'serials' => $released,
                    'statutory_invoice_unchanged' => true,
                ],
                'created_at' => $releasedAt,
            ]);

            $this->audit->log(
                userId: $actor->id,
                event: $prePickupCancellation ? HardwarePrePickupCancellationService::AUDIT_EVENT : self::AUDIT_EVENT,
                auditable: $locked,
                oldValues: [
                    'serials' => array_map(static fn (array $row): array => [
                        'hardware_fulfilment_serial_id' => $row['hardware_fulfilment_serial_id'],
                        'serial_number' => $row['serial_number'],
                        'inventory_status' => InventorySerialStatus::Sold->value,
                        'fulfilment_serial_status' => HardwareFulfilmentSerialStatus::Allocated->value,
                    ], $released),
                ],
                newValues: [
                    'note' => $note,
                    'actor_user_id' => $actor->id,
                    'released_at' => $releasedAt->toIso8601String(),
                    'serials' => $released,
                    'statutory_invoice_id' => $locked->statutory_invoice_id,
                    'statutory_invoice_modified' => false,
                ],
            );

            if (! $prePickupCancellation) {
                $this->syncSupportCaseRemarksAfterRelease($actor, $locked, $released, $note);
            }

            return $locked->fresh(['serials.inventorySerial']) ?? $locked;
        });
    }

    /**
     * @param  array<int|string, string>  $releases
     * @return array<int, HardwareReturnSerialDisposition>
     */
    private function selectedDispositions(array $releases): array
    {
        $selected = [];
        foreach ($releases as $id => $value) {
            $serialId = (int) $id;
            if ($serialId < 1) {
                throw ValidationException::withMessages([
                    'releases' => 'Choose a serial on this fulfilment.',
                ]);
            }

            $disposition = HardwareReturnSerialDisposition::tryFrom(trim((string) $value));
            if ($disposition === null) {
                throw ValidationException::withMessages([
                    'releases' => 'Choose Available, Damaged, or Lost in Transit.',
                ]);
            }

            if (! $disposition->releases()) {
                continue;
            }

            $selected[$serialId] = $disposition;
        }

        return $selected;
    }

    /**
     * @return array{
     *     hardware_fulfilment_serial_id: int,
     *     inventory_serial_id: int,
     *     serial_number: string,
     *     disposition: string,
     *     inventory_status: string,
     *     fulfilment_serial_status: string
     * }
     */
    private function releaseRow(
        User $actor,
        HardwareFulfilment $fulfilment,
        HardwareFulfilmentSerial $row,
        ?InventorySerial $serial,
        HardwareReturnSerialDisposition $disposition,
        ?string $note,
        bool $prePickupCancellation = false,
    ): array {
        if ($row->status !== HardwareFulfilmentSerialStatus::Allocated) {
            throw ValidationException::withMessages([
                'serials' => 'Serial '.$this->serialLabel($row, $serial).' is already released.',
            ]);
        }

        if ($serial === null) {
            throw ValidationException::withMessages([
                'serials' => 'Allocated inventory serial '.$this->serialLabel($row, null).' was not found.',
            ]);
        }

        if ($serial->status !== InventorySerialStatus::Sold) {
            throw ValidationException::withMessages([
                'serials' => 'Serial '.$serial->serial_number.' is not sold and cannot be released again.',
            ]);
        }

        $serial->loadMissing(['product', 'variant', 'branch']);
        $product = $serial->product;
        $branch = $serial->branch;
        if ($product === null || $branch === null) {
            throw ValidationException::withMessages([
                'serials' => 'Serial '.$serial->serial_number.' is missing its product or branch.',
            ]);
        }

        $variant = $serial->variant;
        $fromStatus = $serial->status;
        $toStatus = $disposition->inventoryStatus();

        if ($disposition === HardwareReturnSerialDisposition::Available) {
            $this->stock->restoreSerialFromSale($serial, $branch);
            $movementType = InventoryMovementType::Return;
            $qty = 1;
        } else {
            $this->stock->quarantineSoldSerialAsDamaged($serial);
            $movementType = InventoryMovementType::Adjustment;
            $qty = 0;
        }

        $serial->refresh();
        $this->stock->recordMovement(
            type: $movementType,
            product: $product,
            branch: $branch,
            qty: $qty,
            actor: $actor,
            variant: $variant,
            serial: $serial,
            fromStatus: $fromStatus,
            toStatus: $toStatus,
            notes: $this->movementNote($fulfilment, $disposition, $note, $prePickupCancellation),
        );

        $row->forceFill([
            'status' => HardwareFulfilmentSerialStatus::Released,
        ])->save();

        return [
            'hardware_fulfilment_serial_id' => (int) $row->id,
            'inventory_serial_id' => (int) $serial->id,
            'serial_number' => (string) $serial->serial_number,
            'disposition' => $disposition->value,
            'inventory_status' => $toStatus->value,
            'fulfilment_serial_status' => HardwareFulfilmentSerialStatus::Released->value,
        ];
    }

    private function movementNote(
        HardwareFulfilment $fulfilment,
        HardwareReturnSerialDisposition $disposition,
        ?string $note,
        bool $prePickupCancellation = false,
    ): string {
        $orderRef = $this->orderReference($fulfilment);
        $dispositionLabel = $disposition->label();

        if ($prePickupCancellation) {
            $text = $orderRef.' · Cancelled before pickup ('.$dispositionLabel.')';
        } elseif (in_array($disposition, [
            HardwareReturnSerialDisposition::Damaged,
            HardwareReturnSerialDisposition::LostInTransit,
        ], true)) {
            $text = $orderRef.' · Quarantined ('.$dispositionLabel.')';
        } else {
            $text = $orderRef.' · Returned to stock ('.$dispositionLabel.')';
        }

        $cleanNote = $this->cleanNote($note);
        if ($cleanNote !== null && ! $this->noteAlreadyStartsWithOrder($cleanNote, $fulfilment)) {
            $text .= ' — '.$cleanNote;
        }

        return $text;
    }

    private function orderReference(HardwareFulfilment $fulfilment): string
    {
        $orderId = trim((string) $fulfilment->source_id);
        if ($orderId === '') {
            $fulfilment->loadMissing('supportOrder');
            $orderId = trim((string) ($fulfilment->supportOrder?->order_id ?? ''));
        }

        return $orderId !== '' ? 'Order '.$orderId : 'Fulfilment #'.$fulfilment->id;
    }

    private function noteAlreadyStartsWithOrder(string $note, HardwareFulfilment $fulfilment): bool
    {
        $orderId = trim((string) $fulfilment->source_id);
        if ($orderId === '') {
            $fulfilment->loadMissing('supportOrder');
            $orderId = trim((string) ($fulfilment->supportOrder?->order_id ?? ''));
        }

        if ($orderId === '') {
            return false;
        }

        return str_starts_with($note, $orderId)
            || str_starts_with($note, 'Order '.$orderId);
    }

    private function serialLabel(HardwareFulfilmentSerial $row, ?InventorySerial $serial): string
    {
        $number = trim((string) ($serial?->serial_number ?: $row->serial_number));

        return $number !== '' ? $number : '#'.$row->id;
    }

    private function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }

    private function assertActor(User $actor): void
    {
        if (! HardwareReturnSerialReleaseAccess::allows($actor)) {
            throw new AuthorizationException('Only Admin or Super Admin can receive a hardware return.');
        }
    }

    /**
     * @param  list<array{
     *     hardware_fulfilment_serial_id: int,
     *     inventory_serial_id: int,
     *     serial_number: string,
     *     disposition: string,
     *     inventory_status: string,
     *     fulfilment_serial_status: string
     * }>  $released
     */
    private function syncSupportCaseRemarksAfterRelease(
        User $actor,
        HardwareFulfilment $fulfilment,
        array $released,
        ?string $note,
    ): void {
        $supportOrder = $this->serviceCaseSync->resolveSupportOrder($fulfilment);
        if (! $supportOrder instanceof Order) {
            return;
        }

        $isRto = $this->postRtoEligibility->hasVerifiedShipmentRtoEvidence($fulfilment);
        $serials = array_map(static fn (array $row): array => [
            'serial_number' => (string) ($row['serial_number'] ?? ''),
            'disposition' => (string) ($row['disposition'] ?? ''),
        ], $released);

        foreach ($this->supportOrderIdentitySync->openIncidentsForOrder($supportOrder) as $incident) {
            $this->supportOrderIdentitySync->recordReturnSerialReleasedRemark(
                incident: $incident,
                actor: $actor,
                releasedSerials: $serials,
                note: $note,
                isRto: $isRto,
            );
        }
    }
}
