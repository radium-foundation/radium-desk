<?php

namespace App\Notifications;

use App\Models\Todo;
use App\Notifications\Concerns\DeliversTodoTelegram;
use App\Support\Todos\TodoTelegramFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TodoEscalatedNotification extends Notification
{
    use DeliversTodoTelegram;
    use Queueable;

    public const TYPE = 'todo.escalated';

    public function __construct(
        private readonly Todo $todo,
        private readonly string $reason,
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
        $formatter = app(TodoTelegramFormatter::class);

        return [
            'title' => 'To-Do Escalated',
            'message' => $this->todo->title,
            'url' => route('todos.show', $this->todo),
            'type' => self::TYPE,
            'todo_id' => $this->todo->id,
            'reason' => $this->reason,
            'due_line' => $formatter->formatDueLine($this->todo),
        ];
    }

    public function toUserTelegram(object $notifiable): string
    {
        $formatter = app(TodoTelegramFormatter::class);

        return implode("\n", [
            'To-Do escalated',
            $this->todo->title,
            $this->reason,
            $formatter->formatDueLine($this->todo),
            $formatter->absoluteTodoUrl($this->todo),
        ]);
    }
}