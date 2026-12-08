<?php

namespace App\Console\Commands;

use App\Services\Shipping\MisnormalizedShiprocketTrackReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Command;

#[Description('Re-normalize shipments stored as delivered while the raw status or scan says undelivered or RTO')]
class ReconcileMisnormalizedShiprocketTracksCommand extends Command
{
    protected $signature = 'shipping:reconcile-misnormalized-tracks
        {--dry-run : Report matching rows without writing (default)}
        {--apply : Rewrite provider_track_normalized for matching rows}';

    public function handle(MisnormalizedShiprocketTrackReconciler $reconciler): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;

        if ($apply && $this->option('dry-run')) {
            $this->warn('Both --apply and --dry-run were set. Dry-run wins; nothing will be written.');
            $dryRun = true;
        }

        $this->info($dryRun
            ? 'Misnormalized Shiprocket tracks: DRY-RUN (no writes).'
            : 'Misnormalized Shiprocket tracks: APPLY.');

        $summary = $reconciler->reconcile(! $dryRun);

        foreach ($summary['rows'] as $row) {
            $awb = $row['awb'] !== null && $row['awb'] !== '' ? $row['awb'] : '—';
            $this->line(sprintf(
                '%s shipment %d awb %s %s -> %s (%s)',
                $dryRun ? 'dry-run' : 'updated',
                $row['shipment_id'],
                $awb,
                $row['from'],
                $row['to'],
                $row['provider_track_status'],
            ));
        }

        $this->line(sprintf('matched=%d updated=%d', $summary['matched'], $summary['updated']));

        return self::SUCCESS;
    }
}
