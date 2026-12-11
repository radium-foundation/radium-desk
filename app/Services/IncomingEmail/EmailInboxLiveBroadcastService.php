<?php

namespace App\Services\IncomingEmail;

use App\Broadcasting\ResilientRealtimeBroadcaster;
use App\Events\Dashboard\EmailInboxUpdated;
use App\Models\IncomingEmailMessage;
use App\Models\User;
use App\Services\Realtime\RealtimeRuntimeConfig;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Builder;

class EmailInboxLiveBroadcastService
{
    public function __construct(
        private readonly EmailInboxService $inboxService,
        private readonly ResilientRealtimeBroadcaster $realtimeBroadcaster,
        private readonly RealtimeRuntimeConfig $realtimeRuntime,
    ) {}

    public function notifyIncomingMessageStored(IncomingEmailMessage $message): void
    {
        if (! $this->inboxService->inboxActive() || $this->inboxService->inboxCutoff() === null) {
            return;
        }

        if (! $this->realtimeRuntime->shouldInitializeEcho()) {
            return;
        }

        $cutoff = $this->inboxService->inboxCutoff();
        if ($cutoff !== null && $message->received_at !== null && $message->received_at->lt($cutoff)) {
            return;
        }

        $this->inboxService->forgetNeedsReplyCache();
        $signature = $this->inboxService->inboxLiveSignature();

        User::query()
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereHas('roles.permissions', static function (Builder $query): void {
                $query->where('name', RolePermissionSeeder::PERMISSION_EMAIL_REPLY);
            })
            ->select(['id'])
            ->chunkById(100, function ($users) use ($signature): void {
                foreach ($users as $user) {
                    $this->realtimeBroadcaster->dispatch(new EmailInboxUpdated($user, $signature));
                }
            });
    }
}