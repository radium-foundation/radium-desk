<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentStatus;
use App\Enums\RemarkOrigin;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\Remark;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\RemarkService;
use App\Services\ServiceCaseAutomationMonitorService;
use App\Services\ServiceCaseStatusService;
use App\Support\Inventory\InventorySerialNumber;
use App\Support\Orders\OrderSerialOwnership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * After hardware fulfilment reaches AWB assignment, copy allocated serials onto
 * the support order and advance stuck awaiting_product_details service cases.
 */
final class HardwareFulfilmentServiceCaseSyncService
{
    public const NOTE_BODY = 'Synced from Hardware Fulfilment: serial allocated & AWB assigned';

    public const AUDIT_EVENT = 'hardware_fulfilment.service_case_synced';

    public const SERIAL_MAX_LENGTH = 100;

    public function __construct(
        private readonly ServiceCaseStatusService $statusService,
        private readonly RemarkService $remarkService,
        private readonly ServiceCaseAutomationMonitorService $automationMonitor,
        private readonly AuditLogService $auditLogService,
        private readonly HardwareSupportOrderIdentitySyncService $supportOrderIdentitySync,
    ) {}

    /**
     * @return list<HardwareFulfilmentState>
     */
    public static function eligibleStates(): array
    {
        return [
            HardwareFulfilmentState::AwbAssigned,
            HardwareFulfilmentState::Shipped,
            HardwareFulfilmentState::Synced,
        ];
    }

    public function isEligibleState(?HardwareFulfilmentState $state): bool
    {
        return $state !== null && in_array($state, self::eligibleStates(), true);
    }

    /**
     * Safe hook for AWB assignment: never fail the fulfilment transition.
     */
    public function syncAfterAwbAssignment(HardwareFulfilment $fulfilment): void
    {
        try {
            $this->sync($fulfilment, persist: true);
        } catch (Throwable $exception) {
            Log::warning('hardware_fulfilment.service_case_sync_failed', [
                'hardware_fulfilment_id' => $fulfilment->id,
                'source_id' => $fulfilment->source_id,
                'state' => $fulfilment->state instanceof HardwareFulfilmentState
                    ? $fulfilment->state->value
                    : (string) $fulfilment->state,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array{
     *     fulfilment_id: int,
     *     source_id: string,
     *     state: string,
     *     order_id: string|null,
     *     order_db_id: int|null,
     *     serials: list<string>,
     *     serial_to_copy: string|null,
     *     would_copy_serial: bool,
     *     copied_serial: bool,
     *     skipped_serial_reason: string|null,
     *     incidents: list<array{id: int, reference_no: string|null, from_status: string, to_status: string, advanced: bool}>,
     *     eligible: bool,
     *     skip_reason: string|null
     * }
     */
    public function sync(HardwareFulfilment $fulfilment, bool $persist = true): array
    {
        $fulfilment = $fulfilment->fresh(['serials', 'commerceOrder', 'supportOrder']) ?? $fulfilment;
        $state = $fulfilment->state instanceof HardwareFulfilmentState
            ? $fulfilment->state
            : HardwareFulfilmentState::tryFrom((string) $fulfilment->state);

        $preview = [
            'fulfilment_id' => (int) $fulfilment->id,
            'source_id' => (string) $fulfilment->source_id,
            'state' => $state?->value ?? (string) $fulfilment->state,
            'order_id' => null,
            'order_db_id' => null,
            'serials' => [],
            'serial_to_copy' => null,
            'would_copy_serial' => false,
            'copied_serial' => false,
            'skipped_serial_reason' => null,
            'incidents' => [],
            'eligible' => false,
            'skip_reason' => null,
        ];

        if (! $this->isEligibleState($state)) {
            $preview['skip_reason'] = 'fulfilment_not_awb_assigned';

            return $preview;
        }

        $order = $this->resolveSupportOrder($fulfilment);
        if ($order === null) {
            $preview['skip_reason'] = 'support_order_missing';

            return $preview;
        }

        $preview['order_id'] = (string) $order->order_id;
        $preview['order_db_id'] = (int) $order->id;

        $serials = $this->allocatedSerials($fulfilment);
        $preview['serials'] = $serials;

        if ($serials === []) {
            $preview['skip_reason'] = 'no_allocated_serials';

            return $preview;
        }

        $serialToCopy = $this->serialForOrderColumn($serials);
        $preview['serial_to_copy'] = $serialToCopy;

        $orderSerial = trim((string) ($order->serial_number ?? ''));
        if ($orderSerial !== '') {
            $preview['skipped_serial_reason'] = 'order_serial_already_set';
        } elseif ($serialToCopy === null) {
            $preview['skipped_serial_reason'] = 'serial_exceeds_column_length';
        } elseif (! OrderSerialOwnership::isAvailableForOrder($serialToCopy, (int) $order->id)) {
            $preview['skipped_serial_reason'] = 'serial_owned_by_another_order';
        } else {
            $preview['would_copy_serial'] = true;
        }

        $incidents = $this->awaitingProductDetailsIncidents($order);
        foreach ($incidents as $incident) {
            $preview['incidents'][] = [
                'id' => (int) $incident->id,
                'reference_no' => $incident->reference_no,
                'from_status' => IncidentStatus::AwaitingProductDetails->value,
                'to_status' => IncidentStatus::Open->value,
                'advanced' => false,
            ];
        }

        $preview['eligible'] = $preview['would_copy_serial'] || $preview['incidents'] !== [];

        if (! $persist) {
            return $preview;
        }

        return DB::transaction(function () use ($fulfilment, $order, $serialToCopy, $preview): array {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($lockedOrder === null) {
                $preview['skip_reason'] = 'support_order_missing';
                $preview['eligible'] = false;

                return $preview;
            }

            $actor = $this->automationMonitor->resolveAutomationActor();
            $copied = false;

            $currentSerial = trim((string) ($lockedOrder->serial_number ?? ''));
            if ($currentSerial === ''
                && $serialToCopy !== null
                && OrderSerialOwnership::isAvailableForOrder($serialToCopy, (int) $lockedOrder->id)
            ) {
                $lockedOrder->forceFill([
                    'serial_number' => $serialToCopy,
                    'serial_entered_at' => $lockedOrder->serial_entered_at ?? now(),
                    'serial_entered_by_user_id' => $lockedOrder->serial_entered_by_user_id ?? $actor->id,
                    'updated_by' => $actor->id,
                ])->save();
                $copied = true;

                $this->auditLogService->log(
                    userId: $actor->id,
                    event: 'serial.assigned',
                    auditable: $lockedOrder->fresh() ?? $lockedOrder,
                    oldValues: ['serial_number' => null],
                    newValues: [
                        'serial_number' => $serialToCopy,
                        'source' => 'hardware_fulfilment_awb_sync',
                        'hardware_fulfilment_id' => $fulfilment->id,
                    ],
                );
            } elseif ($currentSerial !== '') {
                $preview['skipped_serial_reason'] = 'order_serial_already_set';
                $preview['would_copy_serial'] = false;
            }

            $preview['copied_serial'] = $copied;

            $this->supportOrderIdentitySync->backfillBlankProductFields(
                order: $lockedOrder,
                fulfilment: $fulfilment,
                actor: $actor,
                source: 'hardware_fulfilment_awb_sync',
                persist: true,
            );

            $advancedIncidents = [];
            foreach ($this->awaitingProductDetailsIncidents($lockedOrder) as $incident) {
                $lockedIncident = Incident::query()->whereKey($incident->id)->lockForUpdate()->first();
                if ($lockedIncident === null || $lockedIncident->status !== IncidentStatus::AwaitingProductDetails) {
                    continue;
                }

                $updated = $this->statusService->updateStatus(
                    incident: $lockedIncident,
                    status: IncidentStatus::Open,
                    actor: $actor,
                );

                $this->recordSyncNote($updated, $actor);

                $this->auditLogService->log(
                    userId: $actor->id,
                    event: self::AUDIT_EVENT,
                    auditable: $updated,
                    oldValues: ['status' => IncidentStatus::AwaitingProductDetails->value],
                    newValues: [
                        'status' => IncidentStatus::Open->value,
                        'hardware_fulfilment_id' => $fulfilment->id,
                        'serial_number' => $lockedOrder->fresh()?->serial_number,
                        'note' => self::NOTE_BODY,
                    ],
                );

                $advancedIncidents[] = [
                    'id' => (int) $updated->id,
                    'reference_no' => $updated->reference_no,
                    'from_status' => IncidentStatus::AwaitingProductDetails->value,
                    'to_status' => IncidentStatus::Open->value,
                    'advanced' => true,
                ];
            }

            $preview['incidents'] = $advancedIncidents;
            $preview['eligible'] = $copied || $advancedIncidents !== [];
            $preview['order_id'] = (string) $lockedOrder->order_id;

            return $preview;
        });
    }

    /**
     * Hardware cases whose serial is on the support order and whose fulfilment
     * has reached AWB assignment should not keep showing response-overdue RO.
     */
    public function clearsResponseSla(Incident $incident): bool
    {
        $incident->loadMissing('order');
        $order = $incident->order;
        if ($order === null) {
            return false;
        }

        if (! Order::isHardwareOrderId((string) $order->order_id)) {
            return false;
        }

        if (! filled(trim((string) ($order->serial_number ?? '')))) {
            return false;
        }

        $states = array_map(
            static fn (HardwareFulfilmentState $state): string => $state->value,
            self::eligibleStates(),
        );

        $direct = HardwareFulfilment::query()
            ->where('support_order_id', $order->id)
            ->whereIn('state', $states)
            ->exists();

        if ($direct) {
            return true;
        }

        return HardwareFulfilment::query()
            ->whereIn('state', $states)
            ->whereHas('commerceOrder', function ($query) use ($order): void {
                $query->where('support_order_id', $order->id);
            })
            ->exists();
    }

    /**
     * @return Collection<int, HardwareFulfilment>
     */
    public function candidateFulfilments(): Collection
    {
        $states = array_map(
            static fn (HardwareFulfilmentState $state): string => $state->value,
            self::eligibleStates(),
        );

        return HardwareFulfilment::query()
            ->with(['serials', 'commerceOrder', 'supportOrder'])
            ->whereIn('state', $states)
            ->orderBy('id')
            ->get()
            ->filter(function (HardwareFulfilment $fulfilment): bool {
                $order = $this->resolveSupportOrder($fulfilment);
                if ($order === null) {
                    return false;
                }

                if ($this->allocatedSerials($fulfilment) === []) {
                    return false;
                }

                $serialMissing = trim((string) ($order->serial_number ?? '')) === '';
                $stuckIncident = $this->awaitingProductDetailsIncidents($order)->isNotEmpty();

                return $serialMissing || $stuckIncident;
            })
            ->values();
    }

    public function resolveSupportOrder(HardwareFulfilment $fulfilment): ?Order
    {
        $fulfilment->loadMissing(['supportOrder', 'commerceOrder']);

        if ($fulfilment->supportOrder instanceof Order) {
            return $fulfilment->supportOrder;
        }

        if ($fulfilment->support_order_id !== null) {
            $order = Order::query()->find($fulfilment->support_order_id);
            if ($order instanceof Order) {
                return $order;
            }
        }

        $commerceSupportId = $fulfilment->commerceOrder?->support_order_id;
        if ($commerceSupportId !== null) {
            $order = Order::query()->find($commerceSupportId);
            if ($order instanceof Order) {
                return $order;
            }
        }

        $sourceId = trim((string) $fulfilment->source_id);
        if ($sourceId !== '') {
            return Order::query()->where('order_id', $sourceId)->first();
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function allocatedSerials(HardwareFulfilment $fulfilment): array
    {
        $fulfilment->loadMissing('serials');

        $fromRows = $fulfilment->serials
            ->filter(function ($row): bool {
                $status = $row->status instanceof HardwareFulfilmentSerialStatus
                    ? $row->status
                    : HardwareFulfilmentSerialStatus::tryFrom((string) $row->status);

                return $status === HardwareFulfilmentSerialStatus::Allocated
                    && filled(trim((string) $row->serial_number));
            })
            ->map(fn ($row): string => InventorySerialNumber::normalize((string) $row->serial_number))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($fromRows !== []) {
            return $fromRows;
        }

        $metadataSerials = $fulfilment->metadata['invoice_serials']
            ?? $fulfilment->metadata['allocated_serials']
            ?? $fulfilment->metadata['serials']
            ?? [];

        if (is_string($metadataSerials)) {
            $metadataSerials = InventorySerialNumber::parseList($metadataSerials);
        }

        if (! is_array($metadataSerials)) {
            return [];
        }

        $normalized = [];
        foreach ($metadataSerials as $serial) {
            if (is_array($serial)) {
                $serial = $serial['serial_number'] ?? $serial['serial'] ?? null;
            }
            if (! is_string($serial) && ! is_numeric($serial)) {
                continue;
            }
            $value = InventorySerialNumber::normalize((string) $serial);
            if ($value !== '') {
                $normalized[] = $value;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * orders.serial_number is a single 100-char identity field, not a joined list.
     *
     * @param  list<string>  $serials
     */
    public function serialForOrderColumn(array $serials): ?string
    {
        $first = $serials[0] ?? null;
        if ($first === null) {
            return null;
        }

        $normalized = InventorySerialNumber::normalize($first);
        if ($normalized === '' || strlen($normalized) > self::SERIAL_MAX_LENGTH) {
            return null;
        }

        return $normalized;
    }

    /**
     * @return Collection<int, Incident>
     */
    private function awaitingProductDetailsIncidents(Order $order): Collection
    {
        return Incident::query()
            ->where(function ($query) use ($order): void {
                $query->where('order_id', $order->id)
                    ->orWhere('order_record_id', $order->id);
            })
            ->where('status', IncidentStatus::AwaitingProductDetails)
            ->orderBy('id')
            ->get();
    }

    private function recordSyncNote(Incident $incident, User $actor): void
    {
        $alreadyNoted = Remark::query()
            ->where('remarkable_type', $incident->getMorphClass())
            ->where('remarkable_id', $incident->id)
            ->where('body', self::NOTE_BODY)
            ->exists();

        if ($alreadyNoted) {
            return;
        }

        $this->remarkService->createForRemarkable(
            remarkable: $incident,
            actor: $actor,
            body: self::NOTE_BODY,
            origin: RemarkOrigin::System,
            systemSource: 'hardware_fulfilment_awb_sync',
        );
    }
}
