<?php

namespace App\Console\Commands;

use App\Jobs\Shipping\RefreshShipmentProviderTrackJob;
use App\Services\Shipping\ShipmentTrackingBatchSelector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('desk:sync-shipment-tracking
    {--batch= : Override batch size}
    {--dry-run : List shipment ids without dispatching jobs}')]
#[Description('P-30-71: queue stale-first Shiprocket shipment tracking refreshes.')]
class SyncStaleShipmentTrackingCommand extends Command
{
    public function handle(ShipmentTrackingBatchSelector $selector): int
    {
        if (! (bool) config('hardware_shipment_tracking.enabled', true)) {
            $this->info('Shipment tracking sync is disabled.');

            return self::SUCCESS;
        }

        $lockKey = (string) config('hardware_shipment_tracking.batch_lock_key', 'hardware.shipment_tracking.batch');
        $lockSeconds = (int) config('hardware_shipment_tracking.batch_lock_seconds', 300);
        $lock = Cache::lock($lockKey, $lockSeconds);

        if (! $lock->get()) {
            $this->warn('Another tracking batch is in progress.');

            return self::SUCCESS;
        }

        $metrics = [
            'attempted' => 0,
            'dispatched' => 0,
            'dry_run' => (bool) $this->option('dry-run'),
        ];

        try {
            $batch = (int) ($this->option('batch') ?? config('hardware_shipment_tracking.batch_size', 50));
            $ids = $selector->staleShipmentIds(max(1, $batch));
            $metrics['attempted'] = count($ids);

            foreach ($ids as $shipmentId) {
                if ($this->option('dry-run')) {
                    $this->line((string) $shipmentId);

                    continue;
                }

                RefreshShipmentProviderTrackJob::dispatch($shipmentId);
                $metrics['dispatched']++;
            }

            Log::info('shipment_tracking.batch_dispatch', $metrics);
            $this->info(sprintf(
                'Tracking batch complete. attempted=%d dispatched=%d',
                $metrics['attempted'],
                $metrics['dispatched'],
            ));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::warning('shipment_tracking.batch_failed', [
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Best-effort lock release.
            }
        }
    }
}
