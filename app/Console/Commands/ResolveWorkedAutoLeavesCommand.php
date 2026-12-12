<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use App\Models\WorkSession;
use App\Services\Workforce\AutoLeaveAutoResolver;
use App\Services\Workforce\PayrollMonthLockService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('desk:resolve-worked-auto-leaves {--month= : YYYY-MM, defaults to current IST month} {--apply : Persist changes (dry-run by default)}')]
#[Description('Resolve active Auto Leave days where the employee actually had a desktop work session.')]
class ResolveWorkedAutoLeavesCommand extends Command
{
    public function handle(
        AutoLeaveAutoResolver $resolver,
        PayrollMonthLockService $payrollMonthLockService,
    ): int {
        $monthInput = trim((string) $this->option('month'));
        $apply = (bool) $this->option('apply');

        $month = $monthInput === ''
            ? now(AutoLeaveAutoResolver::TIMEZONE)->copy()->startOfMonth()
            : Carbon::parse($monthInput.'-01', AutoLeaveAutoResolver::TIMEZONE)->startOfMonth();

        if ($payrollMonthLockService->isMonthLocked($month)) {
            $this->error('Month '.$month->format('Y-m').' is payroll locked. No changes will be made.');

            return self::FAILURE;
        }

        $start = $month->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();

        $incidents = WorkforceAutoLeaveIncident::query()
            ->with('user')
            ->whereNull('reversed_at')
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->orderBy('work_date')
            ->orderBy('user_id')
            ->get();

        $candidates = $incidents->filter(function (WorkforceAutoLeaveIncident $incident): bool {
            if (! $incident->user instanceof User) {
                return false;
            }

            return WorkSession::query()
                ->where('user_id', $incident->user_id)
                ->whereDate('work_date', $incident->work_date?->toDateString())
                ->exists();
        });

        $this->line('Month: '.$month->format('Y-m'));
        $this->line('Mode: '.($apply ? 'apply' : 'dry-run'));
        $this->line('Active Auto Leave incidents in month: '.$incidents->count());
        $this->line('With desktop work session (resolve candidates): '.$candidates->count());

        foreach ($candidates as $incident) {
            $user = $incident->user;
            $this->line(sprintf(
                '  • %s · %s (user_id=%d)',
                $user?->name ?: 'user#'.$incident->user_id,
                $incident->work_date?->toDateString() ?? '?',
                $incident->user_id,
            ));
        }

        if (! $apply) {
            $this->comment('Dry run only. Pass --apply to resolve listed incidents.');

            return self::SUCCESS;
        }

        $resolved = 0;

        foreach ($candidates as $incident) {
            $user = $incident->user;

            if (! $user instanceof User) {
                continue;
            }

            $workDate = Carbon::parse($incident->work_date?->toDateString(), AutoLeaveAutoResolver::TIMEZONE);
            $sessionLogin = WorkSession::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate->toDateString())
                ->orderBy('login_at')
                ->value('login_at');

            $loginAt = $sessionLogin !== null
                ? Carbon::parse($sessionLogin)->timezone(AutoLeaveAutoResolver::TIMEZONE)
                : null;

            $result = $resolver->resolveIfActive(
                $user,
                $workDate,
                'auto_resolved_bulk_command',
                null,
                $loginAt,
            );

            if ($result !== null) {
                $resolved++;
            }
        }

        $this->info('Resolved '.$resolved.' incident(s).');

        return self::SUCCESS;
    }
}