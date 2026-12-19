<?php

namespace App\Notifications;

use App\Models\Reminder;
use App\Models\Todo;
use App\Notifications\Concerns\DeliversTodoTelegram;
use App\Support\Todos\TodoTelegramFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TodoReminderDueNotification extends Notification
{
    use DeliversTodoTelegram;
    use Queueable;

    public const TYPE = 'todo.reminder';

    public function __construct(
        private readonly Todo $todo,
        private readonly Reminder $reminder,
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
        $title = $this->todo->isOverdue() ? 'To-Do Overdue' : 'To-Do Reminder';

        return [
            'title' => $title,
            'message' => $this->todo->title,
            'url' => route('todos.show', $this->todo),
            'type' => self::TYPE,
            'todo_id' => $this->todo->id,
            'reminder_id' => $this->reminder->id,
            'idempotency_key' => $this->reminder->idempotency_key,
            'due_line' => $formatter->formatDueLine($this->todo),
            'priority' => $formatter->formatPriority($this->todo->priority),
        ];
    }

    public function toUserTelegram(object $notifiable): string
    {
        $formatter = app(TodoTelegramFormatter::class);
        $headline = $this->todo->isOverdue() ? 'To-Do overdue' : 'To-Do reminder';

        return implode("\n", [
            $headline,
            $this->todo->title,
            'Priority: '.$formatter->formatPriority($this->todo->priority),
            $formatter->formatDueLine($this->todo),
            $formatter->absoluteTodoUrl($this->todo),
        ]);
    }
}