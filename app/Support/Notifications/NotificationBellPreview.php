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
    public static function latestForUser(User $user, int $limit = 15): Collection
    {
        return $user->unreadNotifications()
            ->latest()
            ->limit($limit)
            ->get();
    }
}