<?php

namespace App\Console\Commands;

use App\Services\Operations\AgentPerformance\AgentPerformanceTelegramService;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SendAgentPerformanceTelegramCommand extends Command
{
    protected $signature = 'operations:send-agent-performance-telegram
        {--period=daily : daily, weekly, monthly, or fy}
        {--date= : IST calendar date YYYY-MM-DD}
        {--audience=all : all, group, or superadmin}
        {--dry-run : Render messages without sending or writing receipts}';

    protected $description = 'Render or send agent performance Telegram reports. Dry-run writes nothing. Live delivery is flag-gated.';

    public function handle(AgentPerformanceTelegramService $reports): int
    {
        $period = (string) $this->option('period');
        $audience = (string) $this->option('audience');
        $date = $this->option('date');
        $date = $date === null || $date === '' ? null : (string) $date;
        $dryRun = (bool) $this->option('dry-run');

        if (! in_array($period, AgentPerformanceWindowResolver::PERIODS, true)) {
            $this->error('Unsupported period. Use daily, weekly, monthly, or fy.');

            return self::FAILURE;
        }

        if (! in_array($audience, AgentPerformanceTelegramService::AUDIENCES, true)) {
            $this->error('Unsupported audience. Use all, group, or superadmin.');

            return self::FAILURE;
        }

        try {
            $result = $reports->run($period, $date, $audience, $dryRun);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->printChunks('Sunday Duty', $result['sunday_duty_messages'] ?? []);
            $this->printChunks('Common Group Leaderboard', $result['group_messages']);
            $this->printChunks('Super Admin Detailed Report', $result['superadmin_messages']);
            $this->info('Dry-run only. No Telegram messages were sent and no receipts were written.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'disabled') {
            $this->info($result['reason'] ?? 'Agent performance Telegram is disabled.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'blocked') {
            $this->error($result['reason'] ?? 'Agent performance Telegram was not sent.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Agent performance Telegram period=%s window=%s sent=%d skipped=%d failed=%d',
            $result['period'],
            $result['window_key'],
            $result['sent'],
            $result['skipped'],
            $result['failed'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>  $chunks
     */
    private function printChunks(string $title, array $chunks): void
    {
        if ($chunks === []) {
            return;
        }

        $total = count($chunks);

        foreach ($chunks as $index => $chunk) {
            $this->line($title.' '.($index + 1).'/'.$total);
            $this->line($chunk);
            $this->newLine();
        }
    }
}
