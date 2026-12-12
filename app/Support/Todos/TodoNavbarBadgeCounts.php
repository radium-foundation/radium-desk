<?php

namespace App\Support\Todos;

use App\Enums\TodoStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TodoNavbarBadgeCounts
{
    /**
     * @return array{open_count: int, overdue_count: int}
     */
    public static function forUser(User $user): array
    {
        $now = now()->toDateTimeString();

        $row = DB::table('todos')
            ->selectRaw(
                'COUNT(*) AS open_count, SUM(CASE WHEN due_at IS NOT NULL AND due_at < ? THEN 1 ELSE 0 END) AS overdue_count',
                [$now],
            )
            ->where('assigned_to', $user->id)
            ->where('status', TodoStatus::Open->value)
            ->first();

        return [
            'open_count' => (int) ($row->open_count ?? 0),
            'overdue_count' => (int) ($row->overdue_count ?? 0),
        ];
    }
}