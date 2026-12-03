<?php

namespace App\Console\Commands;

use App\Services\Operations\TeamBroadcast\BirthdayTelegramService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SendBirthdayTelegramCommand extends Command
{
    protected $signature = 'operations:send-birthday-telegram
        {--date= : IST calendar date YYYY-MM-DD}
        {--dry-run : Render the messages without sending or writing receipts}';

    protected $description = 'Send birthday wishes to the common Telegram group. Dry-run writes nothing.';

    public function handle(BirthdayTelegramService $birthdays): int
    {
        $date = $this->option('date');
        $date = $date === null || $date === '' ? null : (string) $date;

        try {
            $result = $birthdays->run($date, (bool) $this->option('dry-run'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($result['status'] === 'dry_run') {
            foreach ($result['messages'] as $index => $message) {
                $this->line('Birthday Wish Broadcast '.($index + 1).'/'.count($result['messages']));
                $this->line($message);
            }

            if ($result['reason'] !== null) {
                $this->info($result['reason']);
            }

            $this->info('Dry-run only. No Telegram messages were sent and no receipts were written.');

            return self::SUCCESS;
        }

        if (in_array($result['status'], ['disabled', 'silent', 'skipped', 'sent'], true)) {
            $this->info($result['reason'] ?? sprintf(
                'Birthday Telegram %s sent=%d skipped=%d failed=%d',
                $result['status'],
                $result['sent'],
                $result['skipped'],
                $result['failed'],
            ));

            return self::SUCCESS;
        }

        $this->error($result['reason'] ?? 'Birthday Telegram was not sent.');

        return self::FAILURE;
    }
}
