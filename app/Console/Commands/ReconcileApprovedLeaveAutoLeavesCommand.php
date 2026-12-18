<?php

namespace App\Console\Commands;

use App\Services\Workforce\ApprovedLeaveAutoLeaveReversal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('workforce:reconcile-approved-leave-auto-leaves {--dry-run : Report overlapping Auto Leave without writing} {--apply : Reverse matching incidents and reconcile attendance} {--user= : Limit to a users.id} {--date= : Limit to one work date (Y-m-d)}')]
#[Description('Reverse active Auto Leave that overlaps an already approved leave request.')]
class ReconcileApprovedLeaveAutoLeavesCommand extends Command
{
    public function handle(ApprovedLeaveAutoLeaveReversal $reversal): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run');

        if ($apply && $dryRun) {
            $this->error('Pass either --dry-run or --apply, not both.');

            return self::FAILURE;
        }

        $userOption = trim((string) $this->option('user'));
        $dateOption = trim((string) $this->option('date'));
        $userId = $userOption === '' ? null : (int) $userOption;

        if ($userOption !== '' && $userId < 1) {
            $this->error('--user must be a positive user id.');

            return self::FAILURE;
        }

        if ($dateOption !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOption) !== 1) {
            $this->error('--date must be Y-m-d.');

            return self::FAILURE;
        }

        $matches = $reversal->unreversedOverlaps($userId, $dateOption === '' ? null : $dateOption);

        $this->line('Mode: '.($apply ? 'apply' : 'dry-run'));
        $this->line('Matches: '.count($matches));

        foreach ($matches as $match) {
            $incident = $match['incident'];
            $leave = $match['leave'];
            $this->line(sprintf(
                'incident_id=%d user_id=%d work_date=%s leave_request_id=%d',
                $incident->id,
                $incident->user_id,
                $incident->work_date?->toDateString() ?? '',
                $leave->id,
            ));
        }

        if (! $apply) {
            $this->comment('Dry run only. No rows were written. Pass --apply to reverse the matches above.');

            return self::SUCCESS;
        }

        $reversed = 0;

        DB::transaction(function () use ($matches, $reversal, &$reversed): void {
            foreach ($matches as $match) {
                if ($reversal->reverseOne((int) $match['incident']->id, (int) $match['leave']->id, null)) {
                    $reversed++;
                }
            }
        });

        $this->info('Reversed: '.$reversed);

        $remaining = $reversal->unreversedOverlaps($userId, $dateOption === '' ? null : $dateOption);
        $this->line('Remaining matches: '.count($remaining));

        return self::SUCCESS;
    }
}
