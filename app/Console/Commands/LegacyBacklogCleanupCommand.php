<?php

namespace App\Console\Commands;

use App\Services\Cases\LegacyBacklogCleanupService;
use Illuminate\Console\Command;

class LegacyBacklogCleanupCommand extends Command
{
    protected $signature = 'cases:legacy-backlog-cleanup
        {--dry-run : Report eligible cases without writing}
        {--apply : Close eligible cases. Requires the legacy cleanup apply flag}
        {--min-age-days=30 : Minimum case age in rolling days}
        {--limit= : Maximum cases to close, or to include in the dry-run eligible count}';

    protected $description = 'Dry-run or apply a one-time legacy Open-case cleanup. Dry-run is the default and writes nothing.';

    public function handle(LegacyBacklogCleanupService $cleanup): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $limitOption = $this->option('limit');

        $result = $cleanup->run(
            apply: $apply && ! $dryRun,
            minAgeDays: (int) $this->option('min-age-days'),
            limit: $limitOption === null || $limitOption === '' ? null : max(0, (int) $limitOption),
        );

        if ($result->applyBlockedByFlag) {
            $this->warn('Legacy backlog cleanup apply is disabled. No cases were closed.');
        } elseif ($result->dryRun) {
            $this->info('Legacy backlog cleanup dry-run. No cases were closed.');
        } else {
            $this->info('Legacy backlog cleanup apply completed.');
        }

        $this->info(sprintf(
            'min_age_days=%d eligible=%d closed=%d protected=%d unreliable=%d unassigned_eligible=%d below_minimum_age=%d',
            $result->minAgeDays,
            $result->eligible,
            $result->closed,
            $result->protected,
            $result->unreliable,
            $result->unassignedEligible,
            $result->belowMinimumAge,
        ));

        return self::SUCCESS;
    }
}
