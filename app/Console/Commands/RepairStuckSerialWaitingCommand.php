<?php

namespace App\Console\Commands;

use App\Services\StuckSerialWaitingRepairService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('desk:repair-stuck-serial-waiting {--apply : Clear eligible stuck serial waiting states (dry-run by default)}')]
#[Description('Clear serial_number waiting states whose orders already have a valid local serial and model identity')]
class RepairStuckSerialWaitingCommand extends Command
{
    public function __construct(
        private readonly StuckSerialWaitingRepairService $repairService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $this->info('Dry run — no changes will be written. Pass --apply to repair.');
        }

        $summary = $this->repairService->repair(apply: $apply);

        if ($summary['configuration_error'] !== null) {
            $this->error($summary['configuration_error']);

            return self::FAILURE;
        }

        $this->info(sprintf('scanned: %d', $summary['scanned']));
        $this->info(sprintf('eligible: %d', $summary['eligible']));
        $this->info(sprintf('repaired: %d', $summary['repaired']));
        $this->info(sprintf('skipped: %d', $summary['skipped']));

        if ($summary['order_ids'] !== []) {
            $this->info('order_ids: '.implode(', ', $summary['order_ids']));
        }

        if (! $apply) {
            $this->comment('Dry-run complete. Re-run with --apply to clear the listed waiting states.');
        }

        return self::SUCCESS;
    }
}
