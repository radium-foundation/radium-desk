<?php

namespace App\Console\Commands;

use App\Services\Watchdog\ChannelSilenceWatchdogService;
use Illuminate\Console\Command;

class WatchdogCheckChannelsCommand extends Command
{
    protected $signature = 'watchdog:check-channels
        {--dry-run : Evaluate channel silence and print alerts without sending Telegram or writing cache}';

    protected $description = 'Silent-unless-urgent inbound channel silence watchdog for the owner.';

    public function handle(ChannelSilenceWatchdogService $watchdog): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $watchdog->run($dryRun);

        if ($result['status'] === 'skipped') {
            return self::SUCCESS;
        }

        foreach ($result['channels'] as $channel) {
            $this->line(
                $channel['channel']
                .' now '.$channel['current']
                .' baseline '.$channel['baseline']
                .($channel['silent'] ? ' silent' : ' ok'),
            );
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
