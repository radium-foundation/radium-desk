<?php

namespace App\Support\Todos;

use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Support\Carbon;

class TodoDashboardActionStrip
{
    /**
     * @return array{
     *     overdue_count: int,
     *     due_today_count: int,
     *     top_tasks: \Illuminate\Support\Collection<int, Todo>
     * }|null
     */
    public static function forUser(User $user): ?array
    {
        if (! $user->can('viewAny', Todo::class)) {
            return null;
        }

        $timezone = (string) config('app.timezone');
        $start = Carbon::now($timezone)->startOfDay();
        $end = Carbon::now($timezone)->endOfDay();

        $base = Todo::query()
            ->where('assigned_to', $user->id)
            ->whereIn('status', TodoStatus::activeValues());

        $overdueCount = (clone $base)
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->count();

        $dueTodayCount = (clone $base)
            ->whereNotNull('due_at')
            ->whereBetween('due_at', [$start, $end])
            ->count();

        if ($overdueCount === 0 && $dueTodayCount === 0) {
            return null;
        }

        $topTasks = (clone $base)
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($overdue): void {
                    $overdue->whereNotNull('due_at')->where('due_at', '<', now());
                })->orWhereBetween('due_at', [$start, $end]);
            })
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_at')
            ->limit(2)
            ->get(['id', 'title', 'due_at', 'status', 'priority']);

        return [
            'overdue_count' => $overdueCount,
            'due_today_count' => $dueTodayCount,
            'top_tasks' => $topTasks,
        ];
    }
}