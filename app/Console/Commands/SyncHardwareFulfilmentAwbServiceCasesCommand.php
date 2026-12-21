<?php

namespace App\Console\Commands;

use App\Services\HardwareFulfilment\HardwareFulfilmentServiceCaseSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('desk:sync-hf-awb-service-cases
    {--dry-run : Preview affected orders and incidents without writing}
    {--apply : Persist serial sync and incident status updates}')]
#[Description('Sync allocated hardware-fulfilment serials onto support orders and advance stuck awaiting_product_details service cases after AWB assignment')]
class SyncHardwareFulfilmentAwbServiceCasesCommand extends Command
{
    public function handle(HardwareFulfilmentServiceCaseSyncService $syncService): int
    {
        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');

        if ($apply) {
            $this->warn('Apply mode — matching support orders and service cases will be updated.');
        } else {
            $this->info('Dry run — no changes will be written. Pass --apply to persist serial sync and incident updates.');
        }

        $candidates = $syncService->candidateFulfilments();
        $rows = [];
        $serialCopies = 0;
        $incidentAdvances = 0;

        foreach ($candidates as $fulfilment) {
            $result = $syncService->sync($fulfilment, persist: $apply);

            if ($result['would_copy_serial'] || $result['copied_serial']) {
                $serialCopies++;
            }
            $incidentAdvances += count($result['incidents']);

            $incidentLabels = collect($result['incidents'])
                ->map(function (array $incident) use ($apply): string {
                    $reference = $incident['reference_no'] ?: ('#'.$incident['id']);

                    return $apply && $incident['advanced']
                        ? $reference.' → '.$incident['to_status']
                        : $reference.' ('.$incident['from_status'].')';
                })
                ->implode(', ');

            $rows[] = [
                $result['order_id'] ?? $result['source_id'],
                $result['state'],
                $result['serial_to_copy'] ?? '—',
                $result['copied_serial'] || $result['would_copy_serial'] ? ($apply ? 'Copied' : 'Would copy') : ($result['skipped_serial_reason'] ?? '—'),
                $incidentLabels !== '' ? $incidentLabels : '—',
            ];
        }

        if ($rows === []) {
            $this->info('No stuck hardware fulfilment service cases matched.');
        } else {
            $this->table(
                ['Order', 'HF state', 'Serial', 'Serial action', 'Incidents'],
                $rows,
            );
        }

        $this->line('Matched fulfilments: '.$candidates->count());
        $this->line(($apply ? 'Serials copied: ' : 'Serials that would be copied: ').$serialCopies);
        $this->line(($apply ? 'Incidents advanced: ' : 'Incidents that would advance: ').$incidentAdvances);
        $this->line('Writes: '.($apply ? 'applied' : '0'));

        return self::SUCCESS;
    }
}
