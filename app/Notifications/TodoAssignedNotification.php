<?php

namespace App\Notifications;

use App\Models\Todo;
use App\Models\User;
use App\Notifications\Concerns\DeliversTodoTelegram;
use App\Support\Todos\TodoTelegramFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TodoAssignedNotification extends Notification
{
    use DeliversTodoTelegram;
    use Queueable;

    public const TYPE = 'todo.assigned';

    public function __construct(
        private readonly Todo $todo,
        private readonly User $assignedBy,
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
            'title' => 'To-Do Assigned',
            'message' => $this->todo->title,
            'url' => route('todos.show', $this->todo),
            'type' => self::TYPE,
            'todo_id' => $this->todo->id,
            'assigned_by_name' => $this->assignedBy->name,
            'priority' => $formatter->formatPriority($this->todo->priority),
            'due_line' => $formatter->formatDueLine($this->todo),
        ];
    }

    public function toUserTelegram(object $notifiable): string
    {
        $this->todo->loadMissing(['assignee']);
        $formatter = app(TodoTelegramFormatter::class);
        $url = $formatter->absoluteTodoUrl($this->todo);

        return implode("\n", [
            'To-Do assigned',
            $this->todo->title,
            'Priority: '.$formatter->formatPriority($this->todo->priority),
            $formatter->formatDueLine($this->todo),
            'By: '.$this->assignedBy->name,
            $url,
        ]);
    }
}