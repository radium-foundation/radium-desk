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
use App\Services\HardwareFulfilment\Data\HardwareFulfilmentProductLines;
use App\Services\RemarkService;
use App\Services\SerialValidation\SerialPlaceholderService;
use App\Support\DeviceModelFormatter;
use App\Support\Inventory\InventorySerialNumber;
use App\Support\Orders\OrderSerialOwnership;
use Illuminate\Support\Collection;

/**
 * Keeps support-order serial + product identity aligned with Desk hardware fulfilment.
 */
final class HardwareSupportOrderIdentitySyncService
{
    public const AUDIT_EVENT_PRODUCT_BACKFILL = 'hardware_fulfilment.support_order_product_backfill';

    public const AUDIT_EVENT_SERIAL_SYNC = 'hardware_fulfilment.support_order_serial_sync';

    private const SERIAL_MAX_LENGTH = 100;

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly SerialPlaceholderService $placeholderService,
        private readonly RemarkService $remarkService,
    ) {}

    public function authoritativeSerial(HardwareFulfilment $fulfilment): ?string
    {
        $fulfilment->loadMissing(['serials', 'commerceOrder']);

        $state = $fulfilment->state instanceof HardwareFulfilmentState
            ? $fulfilment->state
            : HardwareFulfilmentState::tryFrom((string) $fulfilment->state);

        $metadata = $fulfilment->metadata ?? [];
        if ($state === HardwareFulfilmentState::RtoReplacementClosed) {
            $replacement = InventorySerialNumber::normalize((string) ($metadata['replacement_serial'] ?? ''));
            if ($replacement !== '') {
                return $replacement;
            }
        }

        $serials = $this->allocatedSerials($fulfilment);

        return $this->serialForOrderColumn($serials);
    }

    /**
     * @return list<string>
     */
    private function allocatedSerials(HardwareFulfilment $fulfilment): array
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
     * @param  list<string>  $serials
     */
    private function serialForOrderColumn(array $serials): ?string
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
     * @return array{product_name: string|null, device_model: string|null}
     */
    public function productIdentityFromFulfilment(HardwareFulfilment $fulfilment, ?Order $support = null): array
    {
        $fulfilment->loadMissing(['commerceOrder.items']);
        $catalog = HardwareFulfilmentProductLines::resolve($fulfilment->commerceOrder, $support);
        if ($catalog['missing']) {
            return ['product_name' => null, 'device_model' => null];
        }

        $line = $catalog['lines'][0] ?? null;
        if ($line === null) {
            return ['product_name' => null, 'device_model' => null];
        }

        $productName = trim((string) ($line['label'] ?? ''));
        if ($productName === '') {
            return ['product_name' => null, 'device_model' => null];
        }

        $deviceModel = trim((string) ($line['short_label'] ?? ''));
        if ($deviceModel === '' || $deviceModel === $productName) {
            $deviceModel = (string) (DeviceModelFormatter::shortDisplay($productName) ?? $productName);
        }

        return [
            'product_name' => mb_substr($productName, 0, 255),
            'device_model' => mb_substr($deviceModel, 0, 255),
        ];
    }

    public function findFulfilmentForSupportOrder(Order $order): ?HardwareFulfilment
    {
        $direct = HardwareFulfilment::query()
            ->where('support_order_id', $order->id)
            ->orderByDesc('id')
            ->first();

        if ($direct instanceof HardwareFulfilment) {
            return $direct->loadMissing(['serials', 'commerceOrder.items']);
        }

        $viaCommerce = HardwareFulfilment::query()
            ->whereHas('commerceOrder', function ($query) use ($order): void {
                $query->where('support_order_id', $order->id);
            })
            ->orderByDesc('id')
            ->first();

        if ($viaCommerce instanceof HardwareFulfilment) {
            return $viaCommerce->loadMissing(['serials', 'commerceOrder.items']);
        }

        $sourceId = trim((string) $order->order_id);
        if ($sourceId === '') {
            return null;
        }

        $viaSource = HardwareFulfilment::query()
            ->where('source_id', $sourceId)
            ->orderByDesc('id')
            ->first();

        return $viaSource instanceof HardwareFulfilment
            ? $viaSource->loadMissing(['serials', 'commerceOrder.items'])
            : null;
    }

    public function supportOrderSerialTrustedByDeskInventory(Order $order): bool
    {
        if (! Order::isHardwareOrderId((string) $order->order_id)) {
            return false;
        }

        $serial = InventorySerialNumber::normalize(trim((string) ($order->serial_number ?? '')));
        if ($serial === '' || $this->placeholderService->isPlaceholder($serial)) {
            return false;
        }

        $fulfilment = $this->findFulfilmentForSupportOrder($order);
        if ($fulfilment === null) {
            return false;
        }

        $authoritative = $this->authoritativeSerial($fulfilment);
        if ($authoritative === null) {
            return false;
        }

        return strcasecmp($serial, $authoritative) === 0;
    }

    /**
     * @return array{changed: bool, updates: array<string, mixed>}
     */
    public function backfillBlankProductFields(
        Order $order,
        HardwareFulfilment $fulfilment,
        User $actor,
        string $source,
        bool $persist = true,
    ): array {
        $identity = $this->productIdentityFromFulfilment($fulfilment, $order);
        $updates = [];
        $oldValues = [];

        if (! filled(trim((string) ($order->product_name ?? ''))) && filled($identity['product_name'])) {
            $updates['product_name'] = $identity['product_name'];
            $oldValues['product_name'] = $order->product_name;
        }

        if (! filled(trim((string) ($order->device_model ?? ''))) && filled($identity['device_model'])) {
            $updates['device_model'] = $identity['device_model'];
            $oldValues['device_model'] = $order->device_model;
        }

        if ($updates === []) {
            return ['changed' => false, 'updates' => []];
        }

        $updates['updated_by'] = $actor->id;

        if ($persist) {
            $order->forceFill($updates)->save();

            $this->auditLogService->log(
                userId: $actor->id,
                event: self::AUDIT_EVENT_PRODUCT_BACKFILL,
                auditable: $order->fresh() ?? $order,
                oldValues: $oldValues,
                newValues: array_merge($updates, [
                    'source' => $source,
                    'hardware_fulfilment_id' => $fulfilment->id,
                ]),
            );
        }

        return ['changed' => true, 'updates' => $updates];
    }

    /**
     * @return array{changed: bool, old_serial: string|null, new_serial: string|null}
     */
    public function syncSupportOrderSerial(
        Order $order,
        HardwareFulfilment $fulfilment,
        string $targetSerial,
        User $actor,
        string $source,
        bool $overwriteExisting,
        bool $persist = true,
    ): array {
        $targetSerial = InventorySerialNumber::normalize(trim($targetSerial));
        if ($targetSerial === '') {
            return ['changed' => false, 'old_serial' => null, 'new_serial' => null];
        }

        $current = InventorySerialNumber::normalize(trim((string) ($order->serial_number ?? '')));
        if ($current !== '' && ! $overwriteExisting) {
            return ['changed' => false, 'old_serial' => $current ?: null, 'new_serial' => $targetSerial];
        }

        if ($current !== '' && strcasecmp($current, $targetSerial) === 0) {
            return ['changed' => false, 'old_serial' => $current, 'new_serial' => $targetSerial];
        }

        if (! OrderSerialOwnership::isAvailableForOrder($targetSerial, (int) $order->id)
            && strcasecmp($current, $targetSerial) !== 0
        ) {
            return ['changed' => false, 'old_serial' => $current ?: null, 'new_serial' => $targetSerial];
        }

        if (! $persist) {
            return [
                'changed' => true,
                'old_serial' => $current !== '' ? $current : null,
                'new_serial' => $targetSerial,
            ];
        }

        $oldSerial = $current !== '' ? $current : null;
        $order->forceFill([
            'serial_number' => $targetSerial,
            'serial_entered_at' => $order->serial_entered_at ?? now(),
            'serial_entered_by_user_id' => $order->serial_entered_by_user_id ?? $actor->id,
            'updated_by' => $actor->id,
        ])->save();

        $this->auditLogService->log(
            userId: $actor->id,
            event: self::AUDIT_EVENT_SERIAL_SYNC,
            auditable: $order->fresh() ?? $order,
            oldValues: [
                'serial_number' => $oldSerial,
            ],
            newValues: [
                'serial_number' => $targetSerial,
                'source' => $source,
                'hardware_fulfilment_id' => $fulfilment->id,
                'old_serial' => $oldSerial,
                'replacement_serial' => $targetSerial,
            ],
        );

        return ['changed' => true, 'old_serial' => $oldSerial, 'new_serial' => $targetSerial];
    }

    /**
     * @return Collection<int, Incident>
     */
    public function openIncidentsForOrder(Order $order): Collection
    {
        return Incident::query()
            ->where(function ($query) use ($order): void {
                $query->where('order_id', $order->id)
                    ->orWhere('order_record_id', $order->id);
            })
            ->whereIn('status', array_map(
                static fn (IncidentStatus $status): string => $status->value,
                IncidentStatus::operationallyActive(),
            ))
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{
     *     order_id: string,
     *     fulfilment_id: int|null,
     *     serial_changed: bool,
     *     product_changed: bool,
     *     skip_reason: string|null
     * }
     */
    public function repairSupportOrder(Order $order, User $actor, bool $persist): array
    {
        $result = [
            'order_id' => (string) $order->order_id,
            'fulfilment_id' => null,
            'serial_changed' => false,
            'product_changed' => false,
            'skip_reason' => null,
        ];

        $fulfilment = $this->findFulfilmentForSupportOrder($order);
        if ($fulfilment === null) {
            $result['skip_reason'] = 'no_hardware_fulfilment';

            return $result;
        }

        $result['fulfilment_id'] = (int) $fulfilment->id;

        $state = $fulfilment->state instanceof HardwareFulfilmentState
            ? $fulfilment->state
            : HardwareFulfilmentState::tryFrom((string) $fulfilment->state);

        $authoritative = $this->authoritativeSerial($fulfilment);
        if ($state === HardwareFulfilmentState::RtoReplacementClosed && $authoritative !== null) {
            $serialResult = $this->syncSupportOrderSerial(
                order: $order,
                fulfilment: $fulfilment,
                targetSerial: $authoritative,
                actor: $actor,
                source: 'desk:hardware-sync-support-orders',
                overwriteExisting: true,
                persist: $persist,
            );
            $result['serial_changed'] = $serialResult['changed'];
        }

        $productResult = $this->backfillBlankProductFields(
            order: $order,
            fulfilment: $fulfilment,
            actor: $actor,
            source: 'desk:hardware-sync-support-orders',
            persist: $persist,
        );
        $result['product_changed'] = $productResult['changed'];

        if (! $result['serial_changed'] && ! $result['product_changed']) {
            $result['skip_reason'] = 'nothing_to_update';
        }

        return $result;
    }

    public function needsRepair(Order $order): bool
    {
        $fulfilment = $this->findFulfilmentForSupportOrder($order);
        if ($fulfilment === null) {
            return false;
        }

        $state = $fulfilment->state instanceof HardwareFulfilmentState
            ? $fulfilment->state
            : HardwareFulfilmentState::tryFrom((string) $fulfilment->state);

        $authoritative = $this->authoritativeSerial($fulfilment);
        if ($state === HardwareFulfilmentState::RtoReplacementClosed && $authoritative !== null) {
            $current = InventorySerialNumber::normalize(trim((string) ($order->serial_number ?? '')));
            if ($current === '' || strcasecmp($current, $authoritative) !== 0) {
                return true;
            }
        }

        $identity = $this->productIdentityFromFulfilment($fulfilment, $order);
        if (! filled(trim((string) ($order->product_name ?? ''))) && filled($identity['product_name'])) {
            return true;
        }
        if (! filled(trim((string) ($order->device_model ?? ''))) && filled($identity['device_model'])) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<array{serial_number: string, disposition: string}>  $releasedSerials
     */
    /**
     * @param  list<string>  $serialNumbers
     */
    public function recordPrePickupCancellationRemark(
        Incident $incident,
        User $actor,
        array $serialNumbers,
        string $reason,
        bool $shiprocketCancelled,
    ): void {
        if ($serialNumbers === []) {
            return;
        }

        $body = 'Cancel before pickup. ';
        $body .= $shiprocketCancelled
            ? 'Shiprocket order cancelled. '
            : 'No live Shiprocket cancel was required. ';
        $body .= 'Returned serial'.(count($serialNumbers) > 1 ? 's' : '').' '
            .implode(', ', $serialNumbers).'.';
        $actorName = trim((string) ($actor->name ?? ''));
        if ($actorName !== '') {
            $body .= ' By '.$actorName.'.';
        }
        $cleanReason = trim($reason);
        if ($cleanReason !== '') {
            $body .= ' Reason: '.$cleanReason;
        }

        $this->createDedupedSystemRemark(
            incident: $incident,
            actor: $actor,
            body: $body,
            systemSource: 'hardware_pre_pickup_cancellation',
        );
    }

    /**
     * @param  list<array{serial_number: string, disposition: string}>  $releasedSerials
     */
    public function recordReturnSerialReleasedRemark(
        Incident $incident,
        User $actor,
        array $releasedSerials,
        ?string $note,
        bool $isRto,
    ): void {
        if ($releasedSerials === []) {
            return;
        }

        $parts = [];
        foreach ($releasedSerials as $row) {
            $serial = trim((string) ($row['serial_number'] ?? ''));
            $disposition = trim((string) ($row['disposition'] ?? ''));
            if ($serial === '') {
                continue;
            }
            $parts[] = $disposition !== ''
                ? "{$serial} -> {$disposition}"
                : $serial;
        }
        if ($parts === []) {
            return;
        }

        $prefix = $isRto ? 'RTO return received.' : 'Return received.';
        $body = $prefix.' Released serial'.(count($parts) > 1 ? 's' : '').' '.implode(', ', $parts).'.';
        $actorName = trim((string) ($actor->name ?? ''));
        if ($actorName !== '') {
            $body .= ' By '.$actorName.'.';
        }
        $cleanNote = trim((string) $note);
        if ($cleanNote !== '') {
            $body .= ' Note: '.$cleanNote;
        }

        $this->createDedupedSystemRemark(
            incident: $incident,
            actor: $actor,
            body: $body,
            systemSource: 'hardware_return_serial_released',
        );
    }

    public function recordPostRtoNoReshipCloseRemark(
        Incident $incident,
        User $actor,
        string $closeReason,
    ): void {
        $reason = trim($closeReason);
        $body = 'RTO closed without reship'.($reason !== '' ? ': '.$reason : '').'.';
        $actorName = trim((string) ($actor->name ?? ''));
        if ($actorName !== '') {
            $body .= ' By '.$actorName.'.';
        }

        $this->createDedupedSystemRemark(
            incident: $incident,
            actor: $actor,
            body: $body,
            systemSource: 'hardware_post_rto_no_reship',
        );
    }

    public function recordPostRtoReplacementRemark(
        Incident $incident,
        User $actor,
        string $replacementSerial,
        ?string $previousSerial,
    ): void {
        $body = $previousSerial !== null && $previousSerial !== ''
            ? "Post-RTO replacement serial {$replacementSerial} allocated (replaced RTO serial {$previousSerial})"
            : "Post-RTO replacement serial {$replacementSerial} allocated";

        $this->createDedupedSystemRemark(
            incident: $incident,
            actor: $actor,
            body: $body,
            systemSource: 'hardware_post_rto_replacement',
        );
    }

    private function createDedupedSystemRemark(
        Incident $incident,
        User $actor,
        string $body,
        string $systemSource,
    ): void {
        $exists = Remark::query()
            ->where('remarkable_type', $incident->getMorphClass())
            ->where('remarkable_id', $incident->id)
            ->where('body', $body)
            ->exists();

        if ($exists) {
            return;
        }

        $this->remarkService->createForRemarkable(
            remarkable: $incident,
            actor: $actor,
            body: $body,
            origin: RemarkOrigin::System,
            systemSource: $systemSource,
        );
    }
}
