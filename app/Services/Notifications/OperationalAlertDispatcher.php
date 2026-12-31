<?php

namespace App\Services\Notifications;

use App\Enums\OperationalAlertType;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class OperationalAlertDispatcher
{
    public function __construct(
        private readonly NotificationRecipientResolver $recipientResolver,
    ) {}

    /**
     * @param  class-string<Notification>  $notificationClass
     */
    public function dispatch(
        OperationalAlertType $type,
        Notification $notification,
        string $dedupeKey,
        string $notificationClass,
        ?int $actorUserId = null,
        ?Collection $forcedRecipients = null,
    ): void {
        if ($dedupeKey === '') {
            return;
        }

        $cooldownHours = (int) config(
            'operational_role_alerts.cooldown_hours.'.$type->value,
            12,
        );
        $cooldownSeconds = max(1, $cooldownHours) * 3600;

        if (! $this->claimGlobalCooldown($type, $dedupeKey, $cooldownSeconds)) {
            return;
        }

        $recipients = $forcedRecipients ?? $this->resolveRecipients($type, $actorUserId);

        if ($recipients->isEmpty()) {
            return;
        }

        $now = now();

        foreach ($recipients as $recipient) {
            if ($this->hasUnreadDuplicate($recipient, $notificationClass, $dedupeKey, $now, $cooldownHours)) {
                continue;
            }

            $recipient->notify($notification);
        }
    }

    /**
     * @return Collection<int, User>
     */
    public function resolveRecipients(OperationalAlertType $type, ?int $actorUserId = null): Collection
    {
        $routingConfigKey = config('desk_notification_routing.operational_alerts.'.$type->value);
        if (is_string($routingConfigKey) && $routingConfigKey !== '') {
            $routed = $this->recipientResolver->activeUsersForEmails(config($routingConfigKey, []));
            if ($routed->isNotEmpty()) {
                return $this->filterActorFromRecipients($routed, $type, $actorUserId);
            }
        }

        $configuredRoles = config('operational_role_alerts.roles.'.$type->value, []);
        $fallbackRoles = $type === OperationalAlertType::ShiprocketException
            ? []
            : config('operational_role_alerts.fallback_roles', []);
        $roleNames = array_values(array_unique(array_merge(
            is_array($configuredRoles) ? $configuredRoles : [],
            is_array($fallbackRoles) ? $fallbackRoles : [],
        )));

        if ($roleNames === []) {
            return collect();
        }

        $excluded = config('operational_role_alerts.excluded_roles', []);

        $recipients = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $roleNames))
            ->whereDoesntHave('roles', function ($query) use ($excluded): void {
                if (is_array($excluded) && $excluded !== []) {
                    $query->whereIn('name', $excluded);
                }
            })
            ->get();

        return $this->filterActorFromRecipients($recipients, $type, $actorUserId);
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @return Collection<int, User>
     */
    private function filterActorFromRecipients(
        Collection $recipients,
        OperationalAlertType $type,
        ?int $actorUserId,
    ): Collection {
        return $recipients
            ->filter(function (User $user) use ($type, $actorUserId): bool {
                if ($actorUserId !== null && (int) $user->id === $actorUserId) {
                    return false;
                }

                if ($type === OperationalAlertType::CashEntry) {
                    return $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)
                        || $user->can(RolePermissionSeeder::PERMISSION_CASHBOOK_MANAGE)
                        || $user->can(RolePermissionSeeder::PERMISSION_FINANCE_CASH_VIEW);
                }

                return true;
            })
            ->unique(fn (User $user): int => $user->id)
            ->values();
    }

    private function claimGlobalCooldown(OperationalAlertType $type, string $dedupeKey, int $ttlSeconds): bool
    {
        return Cache::add(
            $this->globalCacheKey($type, $dedupeKey),
            true,
            $ttlSeconds,
        );
    }

    private function globalCacheKey(OperationalAlertType $type, string $dedupeKey): string
    {
        return 'operational_role_alert:'.$type->value.':'.hash('sha256', $dedupeKey);
    }

    /**
     * @param  class-string<Notification>  $notificationClass
     */
    private function hasUnreadDuplicate(
        User $recipient,
        string $notificationClass,
        string $dedupeKey,
        Carbon $now,
        int $cooldownHours,
    ): bool {
        return DatabaseNotification::query()
            ->where('notifiable_type', $recipient::class)
            ->where('notifiable_id', $recipient->getKey())
            ->where('type', $notificationClass)
            ->whereNull('read_at')
            ->where('created_at', '>=', $now->copy()->subHours($cooldownHours))
            ->where('data->dedupe_key', $dedupeKey)
            ->exists();
    }

    public function dispatchSafely(
        OperationalAlertType $type,
        Notification $notification,
        string $dedupeKey,
        string $notificationClass,
        ?int $actorUserId = null,
        ?Collection $forcedRecipients = null,
    ): void {
        try {
            $this->dispatch($type, $notification, $dedupeKey, $notificationClass, $actorUserId, $forcedRecipients);
        } catch (\Throwable $exception) {
            Log::warning('operational_role_alert.dispatch_failed', [
                'alert_type' => $type->value,
                'dedupe_key' => $dedupeKey,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
