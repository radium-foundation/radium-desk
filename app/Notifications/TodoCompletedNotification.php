<?php

namespace App\Notifications;

use App\Models\Todo;
use App\Models\User;
use App\Notifications\Concerns\DeliversTodoTelegram;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TodoCompletedNotification extends Notification
{
    use DeliversTodoTelegram;
    use Queueable;

    public const TYPE = 'todo.completed_notice';

    public function __construct(
        private readonly Todo $todo,
        private readonly User $completedBy,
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
        $note = trim((string) ($this->todo->completion_note ?? ''));

        return [
            'title' => 'To-Do Completed',
            'message' => $this->todo->title,
            'url' => route('todos.show', $this->todo),
            'type' => self::TYPE,
            'todo_id' => $this->todo->id,
            'completed_by_name' => $this->completedBy->name,
            'completion_note' => $note !== '' ? $note : null,
        ];
    }

    public function userTelegramParseMode(): string
    {
        return 'HTML';
    }

    public function toUserTelegram(object $notifiable): string
    {
        $escapedTitle = e($this->todo->title);
        $escapedName = e($this->completedBy->name);
        $escapedUrl = e(url(route('todos.show', $this->todo, false)));

        $lines = [
            '✅ <b>To-Do Completed</b> · #'.$this->todo->id,
            '',
            "<b>{$escapedTitle}</b>",
            '',
            "👤 <b>By:</b> {$escapedName}",
        ];

        $note = trim((string) ($this->todo->completion_note ?? ''));
        if ($note !== '') {
            $lines[] = '📝 <b>Note:</b> '.e($note);
        }

        $lines[] = '';
        $lines[] = "<a href=\"{$escapedUrl}\">Open To-Do →</a>";

        return implode("\n", $lines);
    }
}
