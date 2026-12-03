<?php

namespace App\Console\Commands;

use App\Services\Cases\ServiceCaseAutoCloseEngine;
use Illuminate\Console\Command;

class AutoCloseAgentMissCommand extends Command
{
    protected $signature = 'cases:auto-close-agent-miss {--limit= : Maximum closures this run}';

    protected $description = 'Auto-close eligible Open cases for overdue appointments or 7-day inactivity. No-op unless the engine flag is enabled.';

    public function handle(ServiceCaseAutoCloseEngine $engine): int
    {
        $limit = $this->option('limit');
        $report = $engine->run(
            limit: $limit === null || $limit === '' ? null : max(1, (int) $limit),
        );

        if (! $report->enabled) {
            $this->info('Agent-miss auto-close is disabled. No cases were examined.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'examined=%d closed_overdue=%d closed_idle=%d protected=%d unreliable=%d not_eligible=%d skipped_not_open=%d',
            $report->examined,
            $report->closedOverdue,
            $report->closedIdle,
            $report->protected,
            $report->unreliable,
            $report->notEligible,
            $report->skippedNotOpen,
        ));

        return self::SUCCESS;
    }
}
