<?php

namespace App\Support\Todos;

use App\Models\Todo;
use Illuminate\Support\Carbon;

class TodoListFormat
{
    /**
     * @return array{short: string, title: string}
     */
    public static function overdueCompact(Carbon $dueAt): array
    {
        $full = $dueAt->diffForHumans(now(), true);

        return [
            'short' => self::compactDuration($dueAt, now()),
            'title' => 'Overdue '.$full,
        ];
    }

    public static function assignmentLine(Todo $todo): string
    {
        $creatorId = $todo->created_by;
        $assigneeId = $todo->assigned_to;

        if ($creatorId !== null && $assigneeId !== null && (int) $creatorId === (int) $assigneeId) {
            return 'Self';
        }

        $creator = self::shortDisplayName($todo->creator?->name);
        $assignee = self::shortDisplayName($todo->assignee?->name ?? 'Unassigned');

        return $creator.' → '.$assignee;
    }

    public static function shortDisplayName(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return 'Unknown';
        }

        $parts = preg_split('/\s+/', trim($name), 2);

        return $parts[0] ?? 'Unknown';
    }

    private static function compactDuration(Carbon $from, Carbon $to): string
    {
        if ($to->lessThan($from)) {
            return '0m';
        }

        $diff = $from->diff($to);

        if ($diff->y > 0 || $diff->m > 0) {
            $months = ($diff->y * 12) + $diff->m;

            return max(1, $months).' mo';
        }

        if ($diff->d > 0) {
            return $diff->d.'d';
        }

        if ($diff->h > 0) {
            return $diff->h.'h';
        }

        if ($diff->i > 0) {
            return $diff->i.'m';
        }

        return '1m';
    }
}