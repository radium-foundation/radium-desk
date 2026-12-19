<?php

namespace App\Services\Todos;

use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TodoDigestNotification;
use App\Support\Todos\TodoTelegramFormatter;
use Illuminate\Support\Carbon;

class TodoDigestService
{
    public function __construct(
        private readonly TodoTelegramFormatter $formatter,
    ) {}

  /**
   * @return array{sent: int, skipped: int}
   */
    public function sendDigests(): array
    {
        if (! config('todos.digest_enabled', false) || ! config('todos.telegram_enabled', false)) {
            return ['sent' => 0, 'skipped' => 0];
        }

        $sent = 0;
        $skipped = 0;
        $timezone = (string) config('app.timezone');
        $start = Carbon::now($timezone)->startOfDay();
        $end = Carbon::now($timezone)->endOfDay();

        $assigneeIds = Todo::query()
            ->whereIn('status', TodoStatus::activeValues())
            ->where(function ($due) use ($start, $end): void {
                $due->where(function ($overdue): void {
                    $overdue->whereNotNull('due_at')->where('due_at', '<', now());
                })->orWhereBetween('due_at', [$start, $end]);
            })
            ->distinct()
            ->pluck('assigned_to');

        User::query()
            ->where('is_active', true)
            ->whereIn('id', $assigneeIds)
            ->chunkById(100, function ($users) use (&$sent, &$skipped, $start, $end): void {
                foreach ($users as $user) {
                    $payload = $this->digestPayloadForUser($user, $start, $end);

                    if ($payload === null) {
                        $skipped++;

                        continue;
                    }

                    $user->notify(new TodoDigestNotification(
                        overdueCount: $payload['overdue_count'],
                        dueTodayCount: $payload['due_today_count'],
                        topTasks: $payload['top_tasks'],
                    ));

                    $sent++;
                }
            });

        return ['sent' => $sent, 'skipped' => $skipped];
    }

    /**
     * @return array{overdue_count: int, due_today_count: int, top_tasks: list<array{title: string, due_line: string}>}|null
     */
    private function digestPayloadForUser(User $user, Carbon $start, Carbon $end): ?array
    {
        $tasks = Todo::query()
            ->where('assigned_to', $user->id)
            ->whereIn('status', TodoStatus::activeValues())
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($overdue): void {
                    $overdue->whereNotNull('due_at')->where('due_at', '<', now());
                })->orWhereBetween('due_at', [$start, $end]);
            })
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_at')
            ->limit(20)
            ->get();

        if ($tasks->isEmpty()) {
            return null;
        }

        $overdueCount = $tasks->filter(fn (Todo $todo): bool => $todo->isOverdue())->count();
        $dueTodayCount = $tasks->filter(fn (Todo $todo): bool => $todo->isDueToday())->count();

        if ($overdueCount === 0 && $dueTodayCount === 0) {
            return null;
        }

        $topTasks = $tasks
            ->take(5)
            ->map(fn (Todo $todo): array => [
                'title' => $todo->title,
                'due_line' => $this->formatter->formatDueLine($todo),
            ])
            ->values()
            ->all();

        return [
            'overdue_count' => $overdueCount,
            'due_today_count' => $dueTodayCount,
            'top_tasks' => $topTasks,
        ];
    }
}