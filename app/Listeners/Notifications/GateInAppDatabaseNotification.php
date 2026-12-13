<?php

namespace App\Listeners\Notifications;

use App\Models\User;
use App\Support\Notifications\InAppNotificationPolicy;
use Illuminate\Notifications\Events\NotificationSending;

class GateInAppDatabaseNotification
{
    public function __construct(
        private readonly InAppNotificationPolicy $policy,
    ) {}

    public function handle(NotificationSending $event): bool
    {
        if ($event->channel !== 'database') {
            return true;
        }

        $notifiable = $event->notifiable;

        if (! $notifiable instanceof User) {
            return true;
        }

        return $this->policy->shouldSendInApp($notifiable, $event->notification);
    }
}
