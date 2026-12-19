<?php

namespace App\Console\Commands;

use App\Services\Todos\TodoDigestService;
use Illuminate\Console\Command;

class SendTodoDigestsCommand extends Command
{
    protected $signature = 'todos:send-digests';

    protected $description = 'Send overdue / due-today to-do digests via Desk and Telegram';

    public function handle(TodoDigestService $digestService): int
    {
        $result = $digestService->sendDigests();

        $this->info(sprintf(
            'Todo digests sent: %d (skipped: %d)',
            $result['sent'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}