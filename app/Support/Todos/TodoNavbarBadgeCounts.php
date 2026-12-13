<?php

namespace App\Support\Todos;

use App\Models\Todo;
use App\Models\User;
use Illuminate\Http\Request;

class TodoNavbarBadgeCounts
{
    /**
     * Counts open / overdue tasks using the same default modal filters (Open + Mine).
     *
     * @return array{open_count: int, overdue_count: int}
     */
    public static function forUser(User $user): array
    {
        $request = Request::create('/todos', 'GET');

        $scopedQuery = TodoPanelRenderer::applyIndexScopes(
            Todo::query(),
            $request,
            $user,
        );

        $openCount = (clone $scopedQuery)->count();

        $overdueCount = (clone $scopedQuery)
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->count();

        return [
            'open_count' => $openCount,
            'overdue_count' => $overdueCount,
        ];
    }
}