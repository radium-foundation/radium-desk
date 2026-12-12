<?php

namespace App\Console\Commands;

use App\Enums\ShiprocketTrackNormalized;
use App\Models\Shipment;
use App\Services\HardwareFulfilment\DeliveredHardwareIncidentAutoCloseService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('desk:close-delivered-hardware-cases {--days=30 : Lookback days for delivered shipments} {--apply : Persist changes (dry-run by default)}')]
#[Description('Close eligible open hardware service cases on delivered shipments')]
class CloseDeliveredHardwareCasesCommand extends Command
{
    public function __construct(
        private readonly DeliveredHardwareIncidentAutoCloseService $autoClose,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $days = max(1, (int) $this->option('days'));
        $since = Carbon::now()->subDays($days);

        if (! $apply) {
            $this->info('Dry run — no changes will be written.');
        }

        $listed = 0;
        $closed = 0;

        Shipment::query()
            ->with(['hardwareFulfilment.supportOrder', 'commerceOrder'])
            ->whereRaw('LOWER(TRIM(COALESCE(provider_track_normalized, \'\'))) = ?', [ShiprocketTrackNormalized::Delivered->value])
            ->where(function ($query) use ($since): void {
                $query->where('provider_delivered_at', '>=', $since)
                    ->orWhere('provider_tracked_at', '>=', $since);
            })
            ->orderBy('id')
            ->lazyById()
            ->each(function (Shipment $shipment) use ($apply, &$listed, &$closed): void {
                $eligible = $this->autoClose->eligibleIncidents($shipment);
                if ($eligible->isEmpty()) {
                    return;
                }

                foreach ($eligible as $incident) {
                    $listed++;
                    $reference = trim((string) $incident->display_reference);
                    $label = $reference === '' ? '#'.$incident->id : (str_starts_with($reference, '#') ? $reference : '#'.$reference);
                    $this->line(sprintf(
                        '%s  order %s  awb %s',
                        $label,
                        $shipment->hardwareFulfilment?->supportOrder?->order_id
                            ?? $shipment->commerceOrder?->source_id
                            ?? '—',
                        $shipment->awb ?: '—',
                    ));
                }

                if ($apply) {
                    $closed += $this->autoClose->closeEligibleForShipment($shipment);
                }
            });

        if ($listed === 0) {
            $this->info('No eligible open hardware cases on delivered shipments.');

            return self::SUCCESS;
        }

        $this->info($apply
            ? sprintf('Closed %d service case(s).', $closed)
            : sprintf('Would close %d service case(s).', $listed));

        return self::SUCCESS;
    }
}
