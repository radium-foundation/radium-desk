<?php

namespace App\Jobs\Shipping;

use App\Models\Shipment;
use App\Services\Shipping\ShipmentProviderTrackRefreshService;
use App\Services\Shipping\ShiprocketNonRetryableException;
use App\Services\Shipping\ShiprocketRetryableException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshShipmentProviderTrackJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $shipmentId,
        public readonly bool $respectBatchCooldown = true,
    ) {}

    public function uniqueId(): string
    {
        return 'shipment-provider-track:'.$this->shipmentId;
    }

    public int $uniqueFor = 300;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(ShipmentProviderTrackRefreshService $refresh): void
    {
        $shipment = Shipment::query()->find($this->shipmentId);
        if ($shipment === null) {
            return;
        }

        try {
            $result = $refresh->refresh($shipment, respectCooldown: $this->respectBatchCooldown);
            Log::info('shipment_tracking.refresh_job', [
                'shipment_id' => $this->shipmentId,
                'result' => $result,
            ]);
        } catch (ShiprocketRetryableException $exception) {
            throw $exception;
        } catch (ShiprocketNonRetryableException $exception) {
            Log::warning('shipment_tracking.refresh_job_non_retryable', [
                'shipment_id' => $this->shipmentId,
                'message' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('shipment_tracking.refresh_job_failed', [
                'shipment_id' => $this->shipmentId,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }
}
