<?php

namespace App\Console\Commands;

use App\Services\Cashfree\CashfreeSilentWebhookAutoHealService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cashfree:auto-heal-missing-webhooks
    {--dry-run : Report eligible orders without writing rows or sending Telegram}
    {--limit= : Max orders to consider this run, never above max_per_run}')]
#[Description('Auto-heal paid Cashfree commerce orders whose payment webhook never created a Desk order')]
class AutoHealMissingCashfreeWebhooksCommand extends Command
{
    public function __construct(
        private readonly CashfreeSilentWebhookAutoHealService $autoHealService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limitOption = $this->option('limit');
        $limit = is_numeric($limitOption) ? max(1, (int) $limitOption) : null;

        if (! $dryRun && ! (bool) config('cashfree.auto_heal_missing_webhooks.enabled', false)) {
            $this->warn('Cashfree silent webhook auto-heal is disabled (cashfree.auto_heal_missing_webhooks.enabled=false).');

            return self::SUCCESS;
        }

        $result = $this->autoHealService->run($dryRun, $limit);

        foreach ($result->lines as $line) {
            $this->line($line);
        }

        if ($result->disabled || $result->lockHeld) {
            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info('Dry run — no orders, incidents, webhook logs, or Telegram notices were written.');
        }

        $this->line('Examined: '.$result->examined);
        $this->line('Would heal: '.$result->wouldHeal);
        $this->line('Healed: '.$result->healed);
        $this->line('Skipped: '.$result->skipped);
        $this->line('Blocked: '.$result->blocked);
        $this->line('Failed: '.$result->failed);

        return $result->failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
