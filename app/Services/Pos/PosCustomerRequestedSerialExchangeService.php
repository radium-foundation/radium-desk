<?php

namespace App\Services\Pos;

use App\Enums\InventoryMovementType;
use App\Enums\InventorySaleStatus;
use App\Enums\InventorySerialStatus;
use App\Enums\PosCustomerRequestedSerialExchangeStatus;
use App\Enums\PosCustomerRequestedSerialExchangeStatutoryTreatment;
use App\Enums\PosSerialSwapReturnedCondition;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventorySale;
use App\Models\InventorySaleSerial;
use App\Models\InventorySerial;
use App\Models\InventoryStockBalance;
use App\Models\PosCustomerRequestedSerialExchange;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Inventory\InventoryStockService;
use App\Services\ReturnExchange\ReturnExchangeCaseSerialReplacementEquivalence;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\InventorySerialNumber;
use App\Support\Inventory\PosSerialSwapAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PosCustomerRequestedSerialExchangeService
{
    public function __construct(
        private readonly InventoryStockService $stock,
        private readonly ReturnExchangeCaseSerialReplacementEquivalence $equivalence,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array{
     *     inventory_sale_id: int,
     *     original_serial_number: string,
     *     replacement_serial_number: string,
     *     idempotency_key: string,
     *     exchange_reason: string,
     *     statutory_treatment_decision: string,
     *     statutory_evidence_reference: string,
     *     statutory_notes?: string|null,
     * }  $payload
     */
    public function recordStatutoryApproval(User $actor, array $payload): PosCustomerRequestedSerialExchange
    {
        $this->assertPermission($actor, RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_STATUTORY);

        $idempotencyKey = trim((string) $payload['idempotency_key']);
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'An idempotency key is required.',
            ]);
        }

        $existing = PosCustomerRequestedSerialExchange::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing?->executed_at !== null) {
            throw ValidationException::withMessages([
                'exchange' => 'This exchange has already been executed.',
            ]);
        }
        if ($existing?->statutory_approved_at !== null) {
            return $existing->fresh([
                'sale',
                'originalSerial',
                'replacementSerial',
            ]);
        }

        $treatment = PosCustomerRequestedSerialExchangeStatutoryTreatment::tryFrom(
            trim((string) $payload['statutory_treatment_decision'])
        );
        if ($treatment === null) {
            throw ValidationException::withMessages([
                'statutory_treatment_decision' => 'Select a valid statutory treatment decision.',
            ]);
        }

        $evidence = trim((string) $payload['statutory_evidence_reference']);
        if ($evidence === '') {
            throw ValidationException::withMessages([
                'statutory_evidence_reference' => 'Statutory evidence reference is required.',
            ]);
        }

        if (! $treatment->permitsSerialOnlyExecution()) {
            throw ValidationException::withMessages([
                'statutory_treatment_decision' => $treatment->label().' This service cannot perform invoice or journal changes.',
            ]);
        }

        try {
            return DB::transaction(function () use ($actor, $payload, $idempotencyKey, $treatment, $evidence): PosCustomerRequestedSerialExchange {
                $dup = PosCustomerRequestedSerialExchange::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($dup?->statutory_approved_at !== null) {
                    return $dup;
                }

                $exchange = $dup ?? $this->createExchangeDraft($actor, $payload, $idempotencyKey);
                $exchange->loadMissing('sale');

                if (! $this->saleRequiresStatutoryGate($exchange->sale)) {
                    throw ValidationException::withMessages([
                        'statutory' => 'This sale does not have an issued statutory invoice; statutory approval is not applicable.',
                    ]);
                }

                $exchange->update([
                    'statutory_treatment_decision' => $treatment,
                    'statutory_evidence_reference' => $evidence,
                    'statutory_notes' => isset($payload['statutory_notes']) ? (string) $payload['statutory_notes'] : null,
                    'statutory_approved_by' => $actor->id,
                    'statutory_approved_at' => now(),
                    'status' => PosCustomerRequestedSerialExchangeStatus::Ready,
                ]);

                return $exchange->fresh([
                    'sale',
                    'originalSerial',
                    'replacementSerial',
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return PosCustomerRequestedSerialExchange::query()
                ->where('idempotency_key', $idempotencyKey)
                ->firstOrFail();
        }
    }

    /**
     * @param  array{
     *     idempotency_key: string,
     *     inventory_sale_id: int,
     *     original_serial_number: string,
     *     replacement_serial_number: string,
     *     exchange_reason: string,
     *     physical_receipt_attestation_reason: string,
     * }  $payload
     */
    public function execute(User $actor, array $payload): PosCustomerRequestedSerialExchange
    {
        $this->assertPermission($actor, RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE);
        $this->assertPermission($actor, RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST);

        $idempotencyKey = trim((string) $payload['idempotency_key']);
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'An idempotency key is required.',
            ]);
        }

        $attestation = trim((string) $payload['physical_receipt_attestation_reason']);
        if ($attestation === '') {
            throw ValidationException::withMessages([
                'physical_receipt_attestation_reason' => 'Confirm physical receipt and resaleable condition.',
            ]);
        }

        $existing = PosCustomerRequestedSerialExchange::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing?->executed_at !== null) {
            return $existing->load(['sale', 'originalSerial', 'replacementSerial']);
        }

        try {
            return $this->runWithInnodbDeadlockRetry(function () use ($actor, $payload, $idempotencyKey, $attestation): PosCustomerRequestedSerialExchange {
                return DB::transaction(function () use ($actor, $payload, $idempotencyKey, $attestation): PosCustomerRequestedSerialExchange {
                    $exchange = PosCustomerRequestedSerialExchange::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($exchange?->executed_at !== null) {
                        return $exchange;
                    }

                    if ($exchange === null) {
                        $exchange = $this->createExchangeDraft($actor, $payload, $idempotencyKey);
                        $exchange = PosCustomerRequestedSerialExchange::query()
                            ->whereKey($exchange->id)
                            ->lockForUpdate()
                            ->firstOrFail();
                    }

                    if ($this->saleRequiresStatutoryGate($exchange->sale) && $exchange->statutory_approved_at === null) {
                        throw ValidationException::withMessages([
                            'statutory' => 'Statutory treatment approval is required before this exchange can run.',
                        ]);
                    }

                    if ($exchange->status === PosCustomerRequestedSerialExchangeStatus::AwaitingStatutory) {
                        throw ValidationException::withMessages([
                            'statutory' => 'Statutory treatment approval is required before this exchange can run.',
                        ]);
                    }

                    return $this->commitLockedSwap(
                        actor: $actor,
                        exchange: $exchange,
                        attestation: $attestation,
                        condition: $exchange->returned_unit_condition ?? PosSerialSwapReturnedCondition::Resaleable,
                        movementIntro: 'Customer-requested serial exchange. '.$exchange->exchange_reason,
                        writeAudit: false,
                    );
                });
            });
        } catch (UniqueConstraintViolationException) {
            return PosCustomerRequestedSerialExchange::query()
                ->where('idempotency_key', $idempotencyKey)
                ->firstOrFail();
        }
    }

    /**
     * Equal-value same-SKU swap for Admin / Super Admin.
     * Stamps SerialOnlyNoInvoiceChange and does not write the statutory invoice or finance journal.
     *
     * @param  array{
     *     inventory_sale_serial_id: int,
     *     replacement_serial_number: string,
     *     returned_unit_condition: string,
     *     reason: string,
     *     idempotency_key: string,
     * }  $payload
     */
    public function swapSerial(User $actor, InventorySale $sale, array $payload): PosCustomerRequestedSerialExchange
    {
        $this->assertSwapActor($actor);

        $idempotencyKey = trim((string) ($payload['idempotency_key'] ?? ''));
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'An idempotency key is required.',
            ]);
        }

        $condition = PosSerialSwapReturnedCondition::tryFrom(trim((string) ($payload['returned_unit_condition'] ?? '')));
        if ($condition === null) {
            throw ValidationException::withMessages([
                'returned_unit_condition' => 'Select whether the returned unit is resaleable or defective.',
            ]);
        }

        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Enter a reason for the serial swap.',
            ]);
        }

        $replacementNumber = InventorySerialNumber::normalize(trim((string) ($payload['replacement_serial_number'] ?? '')));
        if ($replacementNumber === '') {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Select a replacement serial.',
            ]);
        }

        $saleSerialId = (int) ($payload['inventory_sale_serial_id'] ?? 0);
        if ($saleSerialId < 1) {
            throw ValidationException::withMessages([
                'inventory_sale_serial_id' => 'Choose the sold serial to swap.',
            ]);
        }

        $existing = PosCustomerRequestedSerialExchange::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing?->executed_at !== null) {
            $this->assertIdempotentReplay($existing, $sale, $saleSerialId, $replacementNumber, $condition);

            return $existing->load(['sale', 'originalSerial', 'replacementSerial', 'performedBy']);
        }

        try {
            return $this->runWithInnodbDeadlockRetry(function () use ($actor, $sale, $idempotencyKey, $condition, $reason, $replacementNumber, $saleSerialId): PosCustomerRequestedSerialExchange {
                return DB::transaction(function () use ($actor, $sale, $idempotencyKey, $condition, $reason, $replacementNumber, $saleSerialId): PosCustomerRequestedSerialExchange {
                    $lockedSale = InventorySale::query()
                        ->whereKey($sale->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                    InventoryBranchScope::assertCanOperate($actor, $lockedSale->branch);

                    $exchange = PosCustomerRequestedSerialExchange::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($exchange?->executed_at !== null) {
                        $this->assertIdempotentReplay($exchange, $lockedSale, $saleSerialId, $replacementNumber, $condition);

                        return $exchange->load(['sale', 'originalSerial', 'replacementSerial', 'performedBy']);
                    }

                    if ((int) $exchange?->inventory_sale_id > 0 && (int) $exchange->inventory_sale_id !== (int) $lockedSale->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'This submit was already used for a different sale.',
                        ]);
                    }

                    if ($exchange === null) {
                        $assignment = InventorySaleSerial::query()
                            ->whereKey($saleSerialId)
                            ->where('sale_id', $lockedSale->id)
                            ->lockForUpdate()
                            ->first();
                        if ($assignment === null) {
                            throw ValidationException::withMessages([
                                'inventory_sale_serial_id' => 'That serial is not on this sale.',
                            ]);
                        }

                        $assignment->loadMissing('serial');
                        $originalNumber = trim((string) $assignment->serial?->serial_number);
                        if ($originalNumber === '') {
                            throw ValidationException::withMessages([
                                'inventory_sale_serial_id' => 'That sale serial has no serial number.',
                            ]);
                        }

                        $exchange = $this->createExchangeDraft($actor, [
                            'inventory_sale_id' => $lockedSale->id,
                            'original_serial_number' => $originalNumber,
                            'replacement_serial_number' => $replacementNumber,
                            'exchange_reason' => $reason,
                        ], $idempotencyKey);
                        $exchange = PosCustomerRequestedSerialExchange::query()
                            ->whereKey($exchange->id)
                            ->lockForUpdate()
                            ->firstOrFail();
                    }

                    if ((int) $exchange->inventory_sale_serial_id !== $saleSerialId) {
                        throw ValidationException::withMessages([
                            'inventory_sale_serial_id' => 'That serial is not the one prepared for this swap.',
                        ]);
                    }

                    $exchange->returned_unit_condition = $condition;
                    if ($this->saleRequiresStatutoryGate($lockedSale)) {
                        $exchange->statutory_treatment_decision = PosCustomerRequestedSerialExchangeStatutoryTreatment::SerialOnlyNoInvoiceChange;
                        $exchange->statutory_evidence_reference = 'Admin POS serial swap. Issued GST invoice preserved. '.$reason;
                        $exchange->statutory_notes = 'SerialOnlyNoInvoiceChange. Statutory invoice and finance journal were not modified.';
                        $exchange->statutory_approved_by = $actor->id;
                        $exchange->statutory_approved_at = $exchange->statutory_approved_at ?? now();
                        $exchange->status = PosCustomerRequestedSerialExchangeStatus::Ready;
                    }

                    $exchange->save();

                    return $this->commitLockedSwap(
                        actor: $actor,
                        exchange: $exchange,
                        attestation: $condition->label().'. '.$reason,
                        condition: $condition,
                        movementIntro: 'Admin POS serial swap ('.$condition->value.'). '.$reason,
                        writeAudit: true,
                    );
                });
            });
        } catch (UniqueConstraintViolationException) {
            $replay = PosCustomerRequestedSerialExchange::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($replay?->executed_at !== null) {
                $this->assertIdempotentReplay($replay, $sale, $saleSerialId, $replacementNumber, $condition);

                return $replay->load(['sale', 'originalSerial', 'replacementSerial', 'performedBy']);
            }

            throw ValidationException::withMessages([
                'idempotency_key' => 'This serial swap is already in progress.',
            ]);
        }
    }

    /**
     * @return list<array{id: int, serial_number: string, sku: ?string, product: string, branch: ?string}>
     */
    public function searchReplacementSerials(User $actor, InventorySale $sale, int $saleSerialId, string $query): array
    {
        $this->assertSwapActor($actor);
        $sale->loadMissing('branch');
        InventoryBranchScope::assertCanOperate($actor, $sale->branch);

        if ($sale->status !== InventorySaleStatus::Completed) {
            throw ValidationException::withMessages([
                'sale' => 'Only completed POS sales can swap serials.',
            ]);
        }

        $assignment = InventorySaleSerial::query()
            ->whereKey($saleSerialId)
            ->where('sale_id', $sale->id)
            ->with(['serial', 'line.product', 'line.variant'])
            ->first();

        if ($assignment === null || $assignment->line === null) {
            throw ValidationException::withMessages([
                'sale_serial_id' => 'That serial is not on this sale.',
            ]);
        }

        if ($assignment->serial?->status !== InventorySerialStatus::Sold) {
            throw ValidationException::withMessages([
                'sale_serial_id' => 'Only a sold serial on this sale can be swapped.',
            ]);
        }

        $line = $assignment->line;
        $term = str_replace(['%', '_'], '', trim($query));

        $candidates = InventorySerial::query()
            ->where('branch_id', $sale->branch_id)
            ->where('product_id', $line->product_id)
            ->when(
                $line->variant_id === null,
                fn ($builder) => $builder->whereNull('variant_id'),
                fn ($builder) => $builder->where('variant_id', $line->variant_id),
            )
            ->where('status', InventorySerialStatus::Available)
            ->whereNull('reserved_reservation_id')
            ->when($term !== '', fn ($builder) => $builder->where('serial_number', 'like', '%'.$term.'%'))
            ->orderBy('serial_number')
            ->limit(20)
            ->get(['id', 'serial_number']);

        return $candidates->map(fn (InventorySerial $serial): array => [
            'id' => $serial->id,
            'serial_number' => $serial->serial_number,
            'sku' => $line->product?->sku,
            'product' => $line->catalogLabel(),
            'branch' => $sale->branch?->name,
        ])->all();
    }

    /**
     * @param  array{
     *     inventory_sale_id: int,
     *     original_serial_number: string,
     *     replacement_serial_number: string,
     *     exchange_reason: string,
     * }  $payload
     */
    private function createExchangeDraft(User $actor, array $payload, string $idempotencyKey): PosCustomerRequestedSerialExchange
    {
        $saleId = (int) $payload['inventory_sale_id'];
        $reason = trim((string) $payload['exchange_reason']);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'exchange_reason' => 'Enter the exchange reason.',
            ]);
        }

        $sale = InventorySale::query()
            ->whereKey($saleId)
            ->lockForUpdate()
            ->with(['branch'])
            ->firstOrFail();

        InventoryBranchScope::assertCanOperate($actor, $sale->branch);

        if ($sale->status !== InventorySaleStatus::Completed) {
            throw ValidationException::withMessages([
                'inventory_sale_id' => 'Only completed POS sales support customer-requested serial exchange.',
            ]);
        }

        $originalNumber = InventorySerialNumber::normalize(trim((string) $payload['original_serial_number']));
        $replacementNumber = InventorySerialNumber::normalize(trim((string) $payload['replacement_serial_number']));

        if ($originalNumber === '' || $replacementNumber === '') {
            throw ValidationException::withMessages([
                'serial' => 'Original and replacement serial numbers are required.',
            ]);
        }

        if ($originalNumber === $replacementNumber) {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Replacement serial must differ from the original.',
            ]);
        }

        $original = $this->stock->lockSerialByNumber($originalNumber);
        $original = InventorySerial::query()->lockForUpdate()->findOrFail($original->id);
        $replacement = $this->stock->lockSerialByNumber($replacementNumber);
        $replacement = InventorySerial::query()->lockForUpdate()->findOrFail($replacement->id);

        $assignment = InventorySaleSerial::query()
            ->where('sale_id', $sale->id)
            ->where('serial_id', $original->id)
            ->lockForUpdate()
            ->first();

        if ($assignment === null) {
            throw ValidationException::withMessages([
                'original_serial_number' => 'Original serial is not assigned to this sale.',
            ]);
        }

        if ($original->status !== InventorySerialStatus::Sold) {
            throw ValidationException::withMessages([
                'original_serial_number' => 'Original serial must currently be sold on this sale.',
            ]);
        }

        $this->assertReplacementIsAvailableAndUnreserved($replacement);

        if ((int) $original->branch_id !== (int) $sale->branch_id || (int) $replacement->branch_id !== (int) $sale->branch_id) {
            throw ValidationException::withMessages([
                'branch' => 'Serials must belong to the sale branch.',
            ]);
        }

        if (! $this->equivalence->productsMatch($original, $replacement)) {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Replacement serial is not compatible with the original product.',
            ]);
        }

        $duplicateAssignment = InventorySaleSerial::query()
            ->where('sale_id', $sale->id)
            ->where('serial_id', $replacement->id)
            ->exists();
        if ($duplicateAssignment) {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Replacement serial is already on this sale.',
            ]);
        }

        $requiresStatutory = $this->saleRequiresStatutoryGate($sale);
        $status = $requiresStatutory
            ? PosCustomerRequestedSerialExchangeStatus::AwaitingStatutory
            : PosCustomerRequestedSerialExchangeStatus::Ready;

        return PosCustomerRequestedSerialExchange::query()->create([
            'inventory_sale_id' => $sale->id,
            'inventory_branch_id' => $sale->branch_id,
            'original_inventory_serial_id' => $original->id,
            'replacement_inventory_serial_id' => $replacement->id,
            'inventory_sale_serial_id' => $assignment->id,
            'idempotency_key' => $idempotencyKey,
            'exchange_reason' => $reason,
            'status' => $status,
            'sale_total_snapshot' => $sale->total,
            'sale_serial_count_snapshot' => InventorySaleSerial::query()->where('sale_id', $sale->id)->count(),
        ]);
    }

    private function commitLockedSwap(
        User $actor,
        PosCustomerRequestedSerialExchange $exchange,
        string $attestation,
        PosSerialSwapReturnedCondition $condition,
        string $movementIntro,
        bool $writeAudit,
    ): PosCustomerRequestedSerialExchange {
        $sale = InventorySale::query()
            ->whereKey($exchange->inventory_sale_id)
            ->lockForUpdate()
            ->firstOrFail();

        $this->assertSaleUnchanged($sale, $exchange);

        if ($sale->status !== InventorySaleStatus::Completed) {
            throw ValidationException::withMessages([
                'inventory_sale_id' => 'Only completed POS sales support a serial swap.',
            ]);
        }

        $assignment = InventorySaleSerial::query()
            ->whereKey($exchange->inventory_sale_serial_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $assignment->serial_id !== (int) $exchange->original_inventory_serial_id) {
            throw ValidationException::withMessages([
                'original_serial_number' => 'The original serial is no longer assigned to this sale.',
            ]);
        }

        $original = InventorySerial::query()->lockForUpdate()->findOrFail($exchange->original_inventory_serial_id);
        $replacement = InventorySerial::query()->lockForUpdate()->findOrFail($exchange->replacement_inventory_serial_id);
        $original->load(['product', 'variant']);
        $replacement->load(['product', 'variant']);

        $branch = $exchange->branch;
        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch' => 'Sale branch is missing.',
            ]);
        }

        if ($original->status !== InventorySerialStatus::Sold) {
            throw ValidationException::withMessages([
                'original_serial_number' => 'Original serial is not in sold status.',
            ]);
        }

        $this->assertReplacementIsAvailableAndUnreserved($replacement);

        if ((int) $original->branch_id !== (int) $branch->id || (int) $replacement->branch_id !== (int) $branch->id) {
            throw ValidationException::withMessages([
                'branch' => 'Both serials must be at the sale branch.',
            ]);
        }

        if (! $this->equivalence->productsMatch($original, $replacement)) {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Replacement serial is not compatible with the original product.',
            ]);
        }

        $assignment->loadMissing('line');
        $line = $assignment->line;
        if ($line !== null && (
            (int) $replacement->product_id !== (int) $line->product_id
            || (int) ($replacement->variant_id ?? 0) !== (int) ($line->variant_id ?? 0)
        )) {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Replacement serial must match this sale line product and variant.',
            ]);
        }

        InventoryStockBalance::query()
            ->where('balance_key', InventoryStockBalance::keyFor((int) $original->product_id, $original->variant_id, (int) $branch->id))
            ->lockForUpdate()
            ->first();

        $fromStatus = $original->status;
        if ($condition === PosSerialSwapReturnedCondition::Resaleable) {
            $this->stock->restoreSerialFromSale($original, $branch);
            $originalQty = 1;
            $originalNote = $movementIntro.' Original restored to available inventory.';
        } else {
            $this->stock->quarantineSoldSerialAsDamaged($original);
            $originalQty = 0;
            $originalNote = $movementIntro.' Original quarantined as damaged.';
        }
        $original->refresh();

        $this->stock->recordMovement(
            type: InventoryMovementType::PosCustomerSerialExchangeRestore,
            product: $original->product,
            branch: $branch,
            qty: $originalQty,
            actor: $actor,
            variant: $original->variant,
            serial: $original,
            sale: $sale,
            fromStatus: $fromStatus,
            toStatus: $condition->serialStatus(),
            notes: $originalNote,
        );

        $replacementFrom = $replacement->status;
        $this->stock->markSerialSold($replacement, $branch);
        $replacement->refresh();
        $this->stock->recordMovement(
            type: InventoryMovementType::PosCustomerSerialExchangeAssign,
            product: $replacement->product,
            branch: $branch,
            qty: -1,
            actor: $actor,
            variant: $replacement->variant,
            serial: $replacement,
            sale: $sale,
            fromStatus: $replacementFrom,
            toStatus: InventorySerialStatus::Sold,
            notes: $movementIntro.' Replacement assigned to existing sale.',
        );

        $assignment->update(['serial_id' => $replacement->id]);

        $exchange->update([
            'returned_unit_condition' => $condition,
            'physical_receipt_attestation_reason' => $attestation,
            'physical_receipt_attested_by' => $actor->id,
            'physical_receipt_attested_at' => now(),
            'performed_by' => $actor->id,
            'executed_at' => now(),
            'status' => PosCustomerRequestedSerialExchangeStatus::Executed,
        ]);

        if ($writeAudit) {
            $this->audit->log(
                userId: $actor->id,
                event: 'pos.sale.serial_swapped',
                auditable: $sale,
                oldValues: [
                    'sale_serial_id' => $assignment->id,
                    'serial_number' => $original->serial_number,
                    'status' => $fromStatus->value,
                ],
                newValues: [
                    'sale_serial_id' => $assignment->id,
                    'returned_serial_number' => $original->serial_number,
                    'returned_status' => $condition->serialStatus()->value,
                    'replacement_serial_number' => $replacement->serial_number,
                    'condition' => $condition->value,
                    'reason' => $exchange->exchange_reason,
                    'statutory_treatment' => PosCustomerRequestedSerialExchangeStatutoryTreatment::SerialOnlyNoInvoiceChange->value,
                    'performed_by' => $actor->id,
                ],
            );
        }

        return $exchange->fresh([
            'sale',
            'originalSerial',
            'replacementSerial',
            'saleSerialAssignment',
            'performedBy',
        ]);
    }

    private function assertReplacementIsAvailableAndUnreserved(InventorySerial $replacement): void
    {
        if ($replacement->status !== InventorySerialStatus::Available || $replacement->reserved_reservation_id !== null) {
            throw ValidationException::withMessages([
                'replacement_serial_number' => 'Replacement serial must be available and unreserved.',
            ]);
        }
    }

    private function assertIdempotentReplay(
        PosCustomerRequestedSerialExchange $existing,
        InventorySale $sale,
        int $saleSerialId,
        string $replacementNumber,
        PosSerialSwapReturnedCondition $condition,
    ): void {
        $existing->loadMissing('replacementSerial');
        $sameSale = (int) $existing->inventory_sale_id === (int) $sale->id;
        $sameAssignment = (int) $existing->inventory_sale_serial_id === $saleSerialId;
        $sameReplacement = InventorySerialNumber::normalize((string) $existing->replacementSerial?->serial_number) === $replacementNumber;
        $sameCondition = ($existing->returned_unit_condition ?? PosSerialSwapReturnedCondition::Resaleable) === $condition;

        if (! $sameSale || ! $sameAssignment || ! $sameReplacement || ! $sameCondition) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This submit was already used for a different serial swap.',
            ]);
        }
    }

    private function assertSwapActor(User $actor): void
    {
        if (! PosSerialSwapAccess::allows($actor)) {
            throw new AuthorizationException('Only Admin and Super Admin can swap POS serials.');
        }
    }

    private function saleRequiresStatutoryGate(InventorySale $sale): bool
    {
        return StatutoryInvoice::query()
            ->where('inventory_sale_id', $sale->id)
            ->where('document_type', StatutoryInvoiceDocumentType::TaxInvoice)
            ->where('status', StatutoryInvoiceStatus::Issued)
            ->exists();
    }

    private function assertSaleUnchanged(InventorySale $sale, PosCustomerRequestedSerialExchange $exchange): void
    {
        if (bccomp((string) $sale->total, (string) $exchange->sale_total_snapshot, 2) !== 0) {
            throw ValidationException::withMessages([
                'sale' => 'Sale total changed since exchange was prepared.',
            ]);
        }

        $count = InventorySaleSerial::query()->where('sale_id', $sale->id)->count();
        if ($count !== (int) $exchange->sale_serial_count_snapshot) {
            throw ValidationException::withMessages([
                'sale' => 'Sale serial count changed since exchange was prepared.',
            ]);
        }
    }

    private function assertPermission(User $actor, string $permission): void
    {
        if (! $actor->can($permission)) {
            throw ValidationException::withMessages([
                'authorization' => 'You are not allowed to perform this action.',
            ]);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runWithInnodbDeadlockRetry(callable $callback): mixed
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                return $callback();
            } catch (QueryException $exception) {
                if ($attempt < 5 && $this->isInnodbDeadlock($exception)) {
                    usleep(25_000 * $attempt);

                    continue;
                }

                throw $exception;
            }
        }

        throw new \RuntimeException('InnoDB deadlock retry loop exhausted.');
    }

    private function isInnodbDeadlock(Throwable $exception): bool
    {
        if (! $exception instanceof QueryException) {
            return false;
        }

        $code = (int) $exception->getCode();
        if ($code === 1213 || $code === 1205) {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'deadlock') || str_contains($message, 'lock wait');
    }
}
