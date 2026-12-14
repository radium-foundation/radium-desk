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
use Illuminate\Support\Facades\DB;
use Closure;

class OperationalAlertHooks
{
    public function __construct(
        private readonly OperationalAlertDispatcher $dispatcher,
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

        $threshold = (int) config('operational_role_alerts.low_stock_threshold', 10);
        if ($availableQty > $threshold) {
            return;
        }

        $state = $availableQty <= 0 ? 'out_of_stock' : 'low';
        $dedupeKey = 'low_stock:'.$product->id.':'.$state;

        $this->afterCommitOrNow(function () use ($product, $branch, $availableQty, $dedupeKey, $actorUserId, $threshold): void {
            $title = $availableQty <= 0
                ? 'Out of Stock: '.$product->sku
                : 'Low Stock: '.$product->sku;

            $this->dispatcher->dispatchSafely(
                OperationalAlertType::LowStock,
                new OperationalLowStockNotification(
                    title: $title,
                    message: $branch->code.' has '.$availableQty.' left (threshold '.$threshold.').',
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

        $this->afterCommitOrNow(function () use ($title, $detail, $actionUrl, $dedupeKey, $actor): void {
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
                actionUrl: route('oem.startek.wallet'),
                dedupeKey: $dedupeKey,
                kind: 'wallet_low',
            ),
            $dedupeKey,
            OperationalAcplNotification::class,
        );
    }

    public function acplApiFailure(string $operation, string $detail): void
    {
        $dedupeKey = 'acpl:api_error:'.$operation;

        $this->dispatcher->dispatchSafely(
            OperationalAlertType::Acpl,
            new OperationalAcplNotification(
                title: 'ACPL Sync Failed',
                message: $detail,
                actionUrl: route('oem.startek.wallet'),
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