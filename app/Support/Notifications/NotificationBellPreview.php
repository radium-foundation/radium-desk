<?php

namespace App\Support\Notifications;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;

class NotificationBellPreview
{
    /**
     * @return Collection<int, DatabaseNotification>
     */
    public static function latestForUser(User $user, int $limit = 10): Collection
    {
        return $user->notifications()
            ->orderByRaw('read_at IS NULL DESC')
            ->latest()
            ->limit($limit)
            ->get();
    }
}