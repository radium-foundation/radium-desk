<?php

namespace App\Console\Commands;

use App\Services\Watchdog\SiteHealthWatchdogService;
use Illuminate\Console\Command;

class WatchdogCheckSitesCommand extends Command
{
    protected $signature = 'watchdog:check-sites
        {--dry-run : Ping sites and print alerts without sending Telegram or writing cache}';

    protected $description = 'Silent-unless-urgent checkout/site health ping for the owner.';

    public function handle(SiteHealthWatchdogService $watchdog): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $watchdog->run($dryRun);

        if ($result['status'] === 'skipped') {
            return self::SUCCESS;
        }

        foreach ($result['checks'] as $check) {
            $state = $check['ok'] ? 'up' : 'down';
            $code = $check['status'] === null ? 'timeout' : (string) $check['status'];
            $this->line($check['name'].' '.$state.' '.$code);
        }

        foreach ($result['messages'] as $message) {
            $this->newLine();
            $this->line($message);
        }

        if ($dryRun) {
            if ($result['messages'] === []) {
                $this->info('No watchdog alerts.');
            }
            $this->info('Dry-run only. No Telegram messages were sent.');
        }

        return self::SUCCESS;
    }
}
