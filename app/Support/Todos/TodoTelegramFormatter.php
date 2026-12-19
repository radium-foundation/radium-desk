<?php

namespace App\Support\Todos;

use App\Enums\TodoPriority;
use App\Models\Todo;
use Illuminate\Support\Carbon;

class TodoTelegramFormatter
{
    public function formatDueLine(Todo $todo): string
    {
        if ($todo->due_at === null) {
            return 'No due date';
        }

        $formatted = display_app_datetime_24($todo->due_at);

        if ($todo->isOverdue()) {
            return 'Overdue · '.$formatted.' ('.$this->ageLabel($todo->due_at, true).')';
        }

        if ($todo->due_at->isToday()) {
            return 'Due today · '.$formatted;
        }

        return 'Due · '.$formatted;
    }

    public function formatPriority(TodoPriority $priority): string
    {
        return $priority->label();
    }

    public function ageLabel(Carbon $moment, bool $past = false): string
    {
        $diff = $past ? $moment->diffForHumans(now(), true) : now()->diffForHumans($moment, true);

        return $diff;
    }

    public function absoluteTodoUrl(Todo $todo): string
    {
        return url(route('todos.show', $todo, false));
    }
}