<?php

namespace App\Console\Commands;

use App\Services\Operations\TeamBroadcast\ShiftNoLoginTelegramService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SendShiftNoLoginTelegramCommand extends Command
{
    protected $signature = 'operations:send-shift-no-login-telegram
        {--date= : IST work date YYYY-MM-DD}
        {--now= : IST clock, for example 2026-12-03 11:00:00}
        {--dry-run : Preview the alert without sending or writing receipts}';

    protected $description = 'Mark Auto Leave and alert the common group when an Agent or Admin has no desktop login after their cutoff past shift start.';

    public function handle(ShiftNoLoginTelegramService $alerts): int
    {
        $date = $this->option('date');
        $now = $this->option('now');

        try {
            $result = $alerts->run(
                $date === null || $date === '' ? null : (string) $date,
                $now === null || $now === '' ? null : (string) $now,
                (bool) $this->option('dry-run'),
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($result['messages'] as $message) {
            $this->line($message);
        }

        if ($result['status'] === 'dry_run') {
            if ($result['reason'] !== null) {
                $this->info($result['reason']);
            }

            $this->info('Dry-run only. No Telegram messages were sent and no receipts were written.');

            return self::SUCCESS;
        }

        if (in_array($result['status'], ['disabled', 'skipped', 'sent'], true)) {
            $this->info($result['reason'] ?? 'Shift no-login Telegram '.$result['status'].'.');

            return self::SUCCESS;
        }

        $this->error($result['reason'] ?? 'Shift no-login Telegram was not sent.');

        return self::FAILURE;
    }
}
