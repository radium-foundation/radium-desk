<?php

use App\Models\User;
use App\Services\DashboardChannelAuthorization;
use App\Services\IncomingEmail\EmailInboxService;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function (User $user, $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('dashboard.{userId}', function (User $user, $userId): bool {
    return DashboardChannelAuthorization::canSubscribeToDashboard($user, $userId);
});

Broadcast::channel('notifications.{userId}', function (User $user, $userId): bool {
    return DashboardChannelAuthorization::canSubscribeToNotifications($user, $userId);
});

Broadcast::channel('email-inbox', function (User $user): bool {
    return app(EmailInboxService::class)->userCanAccessInbox($user);
});

Broadcast::channel('whatsapp-inbox', function (User $user): bool {
    if (! config('whatsapp_cloud.enabled')) {
        return false;
    }

    return $user->is_active && $user->deleted_at === null;
});

Broadcast::channel('dashboard.incident.{incidentId}', function (User $user, $incidentId): bool {
    return DashboardChannelAuthorization::canSubscribeToIncident($user, $incidentId);
});
