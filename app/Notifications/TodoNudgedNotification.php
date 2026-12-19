<?php

namespace App\Notifications;

use App\Models\Todo;
use App\Models\User;
use App\Notifications\Concerns\DeliversTodoTelegram;
use App\Support\Todos\TodoTelegramFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TodoNudgedNotification extends Notification
{
    use DeliversTodoTelegram;
    use Queueable;

    public const TYPE = 'todo.nudged';

    public function __construct(
        private readonly Todo $todo,
        private readonly User $nudgedBy,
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
            'title' => 'To-Do Nudge',
            'message' => $this->todo->title,
            'url' => route('todos.show', $this->todo),
            'type' => self::TYPE,
            'todo_id' => $this->todo->id,
            'nudged_by_name' => $this->nudgedBy->name,
            'due_line' => $formatter->formatDueLine($this->todo),
        ];
    }

    public function toUserTelegram(object $notifiable): string
    {
        $formatter = app(TodoTelegramFormatter::class);

        return implode("\n", [
            'To-Do nudge',
            $this->todo->title,
            $formatter->formatDueLine($this->todo),
            'From: '.$this->nudgedBy->name,
            $formatter->absoluteTodoUrl($this->todo),
        ]);
    }
}