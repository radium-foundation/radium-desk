<?php

namespace App\Console\Commands;

use App\Services\Watchdog\OrderVolumeWatchdogService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class WatchdogCheckOrdersCommand extends Command
{
    protected $signature = 'watchdog:check-orders
        {--dry-run : Evaluate windows and print alerts without sending Telegram or writing cache}
        {--date= : IST date YYYY-MM-DD to replay}
        {--window= : Window end HH:MM (08:00, 10:00, 12:00, 14:00, 17:00, 20:00)}';

    protected $description = 'Silent-unless-urgent order volume watchdog for the owner.';

    public function handle(OrderVolumeWatchdogService $watchdog): int
    {
        $date = $this->option('date');
        $window = $this->option('window');
        $dryRun = (bool) $this->option('dry-run');

        if (is_string($date) && $date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            $this->error('Invalid --date. Use YYYY-MM-DD.');

            return self::FAILURE;
        }

        if (is_string($window) && $window !== '' && $watchdog->normalizeWindow($window) === null) {
            $this->error('Invalid --window. Use 08:00, 10:00, 12:00, 14:00, 17:00, or 20:00.');

            return self::FAILURE;
        }

        try {
            $result = $watchdog->run(
                $dryRun,
                is_string($date) && $date !== '' ? $date : null,
                is_string($window) && $window !== '' ? $window : null,
            );
        } catch (InvalidArgumentException) {
            $this->error('Invalid --date. Use YYYY-MM-DD.');

            return self::FAILURE;
        }

        if ($result['status'] === 'skipped') {
            return self::SUCCESS;
        }

        foreach ($result['messages'] as $message) {
            $this->line($message);
            $this->newLine();
        }

        if ($dryRun) {
            if ($result['messages'] === []) {
                $this->info('No watchdog alerts.');
            }
            $this->info('Dry-run only. No Telegram messages were sent.');

            return self::SUCCESS;
        }

        return self::SUCCESS;
    }
}
