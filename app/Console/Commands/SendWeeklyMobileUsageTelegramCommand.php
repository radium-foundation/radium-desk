<?php

namespace App\Console\Commands;

use App\Services\Operations\MobileDeskUsageService;
use App\Services\Operations\WeeklyMobileUsageTelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class SendWeeklyMobileUsageTelegramCommand extends Command
{
    protected $signature = 'operations:send-weekly-mobile-usage-telegram
        {--dry-run : Preview the owner DM without sending or writing receipts}
        {--now= : IST clock, for example 2026-12-07 09:30:00}';

    protected $description = 'DM the previous Mon–Sun mobile usage summary privately to the Super Admin owner.';

    public function handle(WeeklyMobileUsageTelegramService $digest): int
    {
        $nowOption = $this->option('now');

        try {
            $now = $nowOption === null || $nowOption === ''
                ? null
                : Carbon::parse((string) $nowOption, MobileDeskUsageService::TIMEZONE);
        } catch (InvalidArgumentException) {
            $this->error('Invalid --now value. Use an IST timestamp such as 2026-12-07 09:30:00.');

            return self::FAILURE;
        }

        $result = $digest->run((bool) $this->option('dry-run'), $now);

        foreach ($result['messages'] as $message) {
            $this->line($message);
        }

        if ($result['status'] === 'dry_run') {
            $this->info('Dry-run only. No Telegram messages were sent and no receipts were written.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'skipped' && $result['reason'] === null) {
            return self::SUCCESS;
        }

        if ($result['status'] === 'skipped') {
            $this->info($result['reason']);

            return self::SUCCESS;
        }

        if ($result['status'] === 'sent') {
            $this->info('Weekly mobile usage sent to '.$result['sent'].' superadmin recipient(s).');

            return self::SUCCESS;
        }

        $this->error($result['reason'] ?? 'Weekly mobile usage was not sent.');

        return self::FAILURE;
    }
}
