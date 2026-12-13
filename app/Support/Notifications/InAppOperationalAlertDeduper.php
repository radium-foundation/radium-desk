<?php

namespace App\Support\Notifications;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class InAppOperationalAlertDeduper
{
    public function shouldSend(
        User $recipient,
        string $notificationClass,
        string $dedupeKey,
        ?Carbon $now = null,
    ): bool {
        $now ??= now();

        if ($this->hasUnreadWithinCooldown($recipient, $notificationClass, $dedupeKey, $now)) {
            return false;
        }

        $cacheKey = 'notif:dedupe:'.$recipient->id.':'.$notificationClass.':'.hash('sha256', $dedupeKey);

        return Cache::add($cacheKey, 1, $now->copy()->addHours(24));
    }

    private function hasUnreadWithinCooldown(
        User $recipient,
        string $notificationClass,
        string $dedupeKey,
        Carbon $now,
    ): bool {
        return DatabaseNotification::query()
            ->where('notifiable_type', $recipient::class)
            ->where('notifiable_id', $recipient->getKey())
            ->where('type', $notificationClass)
            ->whereNull('read_at')
            ->where('created_at', '>=', $now->copy()->subHours(24))
            ->where('data->dedupe_key', $dedupeKey)
            ->exists();
    }
}
