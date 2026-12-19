<?php

namespace App\Console\Commands;

use App\Services\Todos\TodoEscalationService;
use Illuminate\Console\Command;

class CheckTodoEscalationsCommand extends Command
{
    protected $signature = 'todos:check-escalations';

    protected $description = 'Escalate stuck or overdue delegated to-dos';

    public function handle(TodoEscalationService $escalationService): int
    {
        $result = $escalationService->checkEscalations();

        $this->info(sprintf('Todo escalations processed: %d', $result['escalated']));

        return self::SUCCESS;
    }
}