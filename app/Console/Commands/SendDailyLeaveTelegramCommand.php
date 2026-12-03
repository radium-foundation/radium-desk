<?php

namespace App\Console\Commands;

use App\Services\Operations\TeamBroadcast\DailyLeaveTelegramService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SendDailyLeaveTelegramCommand extends Command
{
    protected $signature = 'operations:send-daily-leave-telegram
        {--date= : IST calendar date YYYY-MM-DD}
        {--dry-run : Render the message without sending or writing receipts}';

    protected $description = 'Send the approved-leave list to the common Telegram group. Dry-run writes nothing.';

    public function handle(DailyLeaveTelegramService $leave): int
    {
        $date = $this->option('date');
        $date = $date === null || $date === '' ? null : (string) $date;

        try {
            $result = $leave->run($date, (bool) $this->option('dry-run'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($result['status'] === 'dry_run') {
            foreach ($result['messages'] as $index => $message) {
                $this->line('Daily Leave Broadcast '.($index + 1).'/'.count($result['messages']));
                $this->line($message);
            }

            if ($result['reason'] !== null) {
                $this->info($result['reason']);
            }

            $this->info('Dry-run only. No Telegram messages were sent and no receipts were written.');

            return self::SUCCESS;
        }

        if (in_array($result['status'], ['disabled', 'silent', 'skipped', 'sent'], true)) {
            $this->info($result['reason'] ?? 'Daily leave Telegram '.$result['status'].'.');

            return self::SUCCESS;
        }

        $this->error($result['reason'] ?? 'Daily leave Telegram was not sent.');

        return self::FAILURE;
    }
}
