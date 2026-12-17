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
        $this->raiseCliMemoryCeiling();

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
     * KVM8 lsphp84 CLI defaults to 128M. Raise a positive ceiling that is still
     * under 512M. Leave an unlimited (-1) or already-larger limit unchanged.
     */
    private function raiseCliMemoryCeiling(): void
    {
        $current = ini_get('memory_limit');

        if (! is_string($current) || $current === '' || $current === '-1') {
            return;
        }

        $bytes = $this->memoryLimitInBytes($current);
        $floor = 512 * 1024 * 1024;

        if ($bytes > 0 && $bytes < $floor) {
            ini_set('memory_limit', '512M');
        }
    }

    private function memoryLimitInBytes(string $limit): int
    {
        $trimmed = trim($limit);

        if ($trimmed === '-1') {
            return -1;
        }

        if (preg_match('/^(-?\d+)([KMG])?$/i', $trimmed, $matches) !== 1) {
            return 0;
        }

        $number = (int) $matches[1];

        return match (strtoupper($matches[2] ?? '')) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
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
