<?php

namespace App\Console\Commands;

use App\Services\Watchdog\ReplyPendencyWatchdogService;
use Illuminate\Console\Command;

class WatchdogCheckPendenciesCommand extends Command
{
    protected $signature = 'watchdog:check-pendencies
        {--dry-run : Evaluate reply pendency and print alerts without sending Telegram or writing cache}';

    protected $description = 'Silent-unless-urgent WhatsApp and email reply pendency watchdog for the owner.';

    public function handle(ReplyPendencyWatchdogService $watchdog): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $watchdog->run($dryRun);

        if ($result['status'] === 'skipped') {
            return self::SUCCESS;
        }

        foreach ($result['channels'] as $channel) {
            $this->line(
                $channel['channel']
                .' pending '.$channel['count']
                .' oldest '.$channel['oldest_minutes'].'m'
                .($channel['level'] !== null ? ' '.$channel['level'] : ' ok'),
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
