<?php

namespace App\Notifications;

use App\Notifications\Concerns\DeliversTodoTelegram;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TodoDigestNotification extends Notification
{
    use DeliversTodoTelegram;
    use Queueable;

    public const TYPE = 'todo.digest';

    /**
     * @param  list<array{title: string, due_line: string}>  $topTasks
     */
    public function __construct(
        private readonly int $overdueCount,
        private readonly int $dueTodayCount,
        private readonly array $topTasks,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->todoNotificationChannels();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'To-Do Digest',
            'message' => $this->summaryLine(),
            'url' => route('todos.index'),
            'type' => self::TYPE,
            'overdue_count' => $this->overdueCount,
            'due_today_count' => $this->dueTodayCount,
            'top_tasks' => $this->topTasks,
        ];
    }

    public function toUserTelegram(object $notifiable): string
    {
        $lines = [
            'To-Do digest',
            $this->summaryLine(),
        ];

        foreach ($this->topTasks as $task) {
            $lines[] = '• '.$task['title'].' — '.$task['due_line'];
        }

        $lines[] = url(route('todos.index', [], false));

        return implode("\n", $lines);
    }

    private function summaryLine(): string
    {
        return sprintf(
            '%d overdue · %d due today',
            $this->overdueCount,
            $this->dueTodayCount,
        );
    }
}