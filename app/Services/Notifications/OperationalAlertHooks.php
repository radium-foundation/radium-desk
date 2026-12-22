<?php

namespace App\Services\Notifications;

use App\Enums\OperationalAlertType;
use App\Models\CashBookEntry;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\OperationalAcplNotification;
use App\Notifications\OperationalCashEntryNotification;
use App\Notifications\OperationalChannelIngestRejectedNotification;
use App\Notifications\OperationalLowStockNotification;
use App\Notifications\OperationalShiprocketExceptionNotification;
use App\Services\Inventory\InventoryLowStockThresholdService;
use Closure;
use Illuminate\Support\Facades\DB;

class OperationalAlertHooks
{
    public function __construct(
        private readonly OperationalAlertDispatcher $dispatcher,
        private readonly InventoryLowStockThresholdService $lowStockThresholds,
        private readonly AcplSyncFailureAlertGate $acplSyncFailureAlertGate,
        private readonly NotificationRecipientResolver $recipientResolver,
    ) {}

    public function lowStockAfterDeduction(
        InventoryProduct $product,
        InventoryBranch $branch,
        int $availableQty,
        ?int $actorUserId = null,
    ): void {
        if (! $product->is_active || ! $product->is_serialized) {
            return;
        }

        $decision = $this->lowStockThresholds->resolve($product, $branch);
        if (! $decision['eligible'] || $availableQty > $decision['threshold']) {
            return;
        }

        $state = $availableQty <= 0 ? 'out_of_stock' : 'low';
        $dedupeKey = 'low_stock:'.$product->id.':'.$state;
        $message = $this->lowStockMessage($branch, $availableQty, $decision);

        $this->afterCommitOrNow(function () use ($product, $availableQty, $dedupeKey, $actorUserId, $message): void {
            $title = $availableQty <= 0
                ? 'Out of Stock: '.$product->sku
                : 'Low Stock: '.$product->sku;

            $this->dispatcher->dispatchSafely(
                OperationalAlertType::LowStock,
                new OperationalLowStockNotification(
                    title: $title,
                    message: $message,
                    actionUrl: route('inventory.stock.index', ['q' => $product->sku]),
                    dedupeKey: $dedupeKey,
                    priority: $availableQty <= 0 ? 'high' : 'normal',
                ),
                $dedupeKey,
                OperationalLowStockNotification::class,
                $actorUserId,
            );
        });
    }

    public function shiprocketException(
        Shipment $shipment,
        string $state,
        string $detail,
        ?User $actor = null,
    ): void {
        $fulfilmentId = $shipment->hardware_fulfilment_id;
        $actionUrl = is_numeric($fulfilmentId)
            ? route('inventory.hardware-fulfilments.show', (int) $fulfilmentId)
            : route('inventory.hardware-fulfilments.index');

        $dedupeKey = 'shiprocket:'.$shipment->id.':'.$state;

        $title = match ($state) {
            'ndr' => 'Shiprocket NDR: '.($shipment->awb ?: $shipment->shipment_no),
            'rto' => 'Shiprocket RTO: '.($shipment->awb ?: $shipment->shipment_no),
            'pickup_failed' => 'Pickup Failed: '.($shipment->awb ?: $shipment->shipment_no),
            'awb_failed', 'label_failed' => 'AWB/Label Error: '.($shipment->awb ?: $shipment->shipment_no),
            default => 'Shiprocket Exception: '.($shipment->awb ?: $shipment->shipment_no),
        };

        $this->afterCommitOrNow(function () use ($title, $detail, $actionUrl, $dedupeKey, $actor, $state): void {
            $forcedRecipients = $state === 'rto'
                ? $this->recipientResolver->shiprocketRtoRecipients()
                : null;

            $this->dispatcher->dispatchSafely(
                OperationalAlertType::ShiprocketException,
                new OperationalShiprocketExceptionNotification(
                    title: $title,
                    message: $detail,
                    actionUrl: $actionUrl,
                    dedupeKey: $dedupeKey,
                ),
                $dedupeKey,
                OperationalShiprocketExceptionNotification::class,
                $actor?->id,
                $forcedRecipients?->isNotEmpty() ? $forcedRecipients : null,
            );
        });
    }

    public function acplLowBalance(float $balance, float $threshold): void
    {
        $dedupeKey = 'acpl:wallet_low:'.number_format($threshold, 2, '.', '');

        $this->dispatcher->dispatchSafely(
            OperationalAlertType::Acpl,
            new OperationalAcplNotification(
                title: 'ACPL Wallet Low',
                message: 'Available credit ₹'.number_format($balance, 2).' is below ₹'.number_format($threshold, 2).'.',
                actionUrl: route('dashboard'),
                dedupeKey: $dedupeKey,
                kind: 'wallet_low',
            ),
            $dedupeKey,
            OperationalAcplNotification::class,
        );
    }

    public function acplApiFailure(string $operation, string $detail): void
    {
        if (! $this->acplSyncFailureAlertGate->shouldDispatchSyncFailedAlert()) {
            return;
        }

        $dedupeKey = 'acpl:api_error:'.$operation;

        $this->dispatcher->dispatchSafely(
            OperationalAlertType::Acpl,
            new OperationalAcplNotification(
                title: 'ACPL Sync Failed',
                message: $detail,
                actionUrl: route('dashboard'),
                dedupeKey: $dedupeKey,
                kind: 'api_error',
            ),
            $dedupeKey,
            OperationalAcplNotification::class,
        );
    }

    public function channelIngestRejected(string $channel, string $sourceId, string $errorSummary): void
    {
        $channel = strtolower(trim($channel));
        $sourceId = trim($sourceId);
        if ($channel === '' || $sourceId === '') {
            return;
        }

        $dedupeKey = 'channel_422:'.$channel.':'.$sourceId;
        $summary = $this->truncateOperationalSummary($errorSummary);
        $title = 'Order Sync Rejected (422) — '.$sourceId;

        $this->dispatcher->dispatchSafely(
            OperationalAlertType::ChannelIngestRejected,
            new OperationalChannelIngestRejectedNotification(
                title: $title,
                message: $channel.' · '.$summary,
                actionUrl: route('finance.invoices.pending'),
                dedupeKey: $dedupeKey,
            ),
            $dedupeKey,
            OperationalChannelIngestRejectedNotification::class,
        );
    }

    public function cashEntryPendingApproval(CashBookEntry $entry, User $actor): void
    {
        $dedupeKey = 'cash_entry:'.$entry->id;

        $this->afterCommitOrNow(function () use ($entry, $actor, $dedupeKey): void {
            $amount = number_format((float) $entry->amount, 2);
            $typeLabel = $entry->type?->value ?? (string) $entry->type;

            $this->dispatcher->dispatchSafely(
                OperationalAlertType::CashEntry,
                new OperationalCashEntryNotification(
                    title: 'Cash Entry Needs Approval ('.$entry->entry_no.')',
                    message: $actor->name.' submitted '.$typeLabel.' ₹'.$amount.' — '.$entry->categoryLabel(),
                    actionUrl: route('cash-book.index'),
                    dedupeKey: $dedupeKey,
                    entryId: (int) $entry->id,
                ),
                $dedupeKey,
                OperationalCashEntryNotification::class,
                $actor->id,
            );
        });
    }

    /**
     * @param  array{threshold: int, source: string, cover_days: int}  $decision
     */
    private function lowStockMessage(InventoryBranch $branch, int $availableQty, array $decision): string
    {
        $label = $branch->displayName();
        if ($availableQty <= 0) {
            return $label.' is out of stock ('.$availableQty.' left).';
        }

        if ($decision['source'] === 'manual') {
            return $label.' has '.$availableQty.' left (reorder level '.$decision['threshold'].').';
        }

        return $label.' has '.$availableQty.' left ('.$decision['cover_days'].'-day cover: '.$decision['threshold'].').';
    }

    private function truncateOperationalSummary(string $message, int $max = 200): string
    {
        $message = preg_replace('/\s+/', ' ', trim($message)) ?? trim($message);
        if (strlen($message) <= $max) {
            return $message;
        }

        return substr($message, 0, $max - 1).'…';
    }

    private function afterCommitOrNow(Closure $callback): void
    {
        if (DB::transactionLevel() > 0) {
            if (app()->environment('testing')) {
                $callback();

                return;
            }

            DB::afterCommit($callback);

            return;
        }

        $callback();
    }
}
