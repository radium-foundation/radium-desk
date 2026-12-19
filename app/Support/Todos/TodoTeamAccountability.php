<?php

namespace App\Support\Todos;

use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TodoTeamAccountability
{
    /**
     * @return Collection<int, array{
     *     user: User,
     *     open: int,
     *     in_progress: int,
     *     overdue: int,
     *     completed_7d: int
     * }>
     */
    public static function rows(): Collection
    {
        $users = User::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $sevenDaysAgo = Carbon::now()->subDays(7);

        return $users->map(function (User $user) use ($sevenDaysAgo): array {
            $assigned = Todo::query()->where('assigned_to', $user->id);

            $open = (clone $assigned)->where('status', TodoStatus::Open->value)->count();
            $inProgress = (clone $assigned)->where('status', TodoStatus::InProgress->value)->count();
            $overdue = (clone $assigned)
                ->whereIn('status', TodoStatus::activeValues())
                ->whereNotNull('due_at')
                ->where('due_at', '<', now())
                ->count();
            $completed7d = (clone $assigned)
                ->where('status', TodoStatus::Completed->value)
                ->where('completed_at', '>=', $sevenDaysAgo)
                ->count();

            return [
                'user' => $user,
                'open' => $open,
                'in_progress' => $inProgress,
                'overdue' => $overdue,
                'completed_7d' => $completed7d,
            ];
        })->filter(fn (array $row): bool => ($row['open'] + $row['in_progress'] + $row['overdue'] + $row['completed_7d']) > 0);
    }
}