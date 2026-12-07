<?php

namespace App\Services\Operations;

use App\Enums\WorkSessionEndReason;
use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionTimeoutEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WorkSessionTimeoutTelemetry
{
    public const RACE_WINDOW_SECONDS = 30;

    /**
     * A browser return after the desk session was already closed by an
     * inactivity timeout is session eviction, not a second auto-logout.
     * Applies only when no newer work session exists.
     */
    public function suppressesOrphanAfterTimedOutSession(User $user, WorkSessionEndReason $reason): bool
    {
        return $this->orphanWouldDuplicateTimedOutSession($user, $reason, lock: false);
    }

    public function record(
        User $user,
        WorkSessionEndReason $reason,
        Carbon $occurredAt,
        ?int $inactivitySeconds,
        ?int $workSessionId,
    ): ?WorkSessionTimeoutEvent {
        return DB::transaction(function () use ($user, $reason, $occurredAt, $inactivitySeconds, $workSessionId): ?WorkSessionTimeoutEvent {
            if ($workSessionId !== null) {
                $existing = WorkSessionTimeoutEvent::query()
                    ->where('work_session_id', $workSessionId)
                    ->where('reason', $reason->value)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            if ($workSessionId === null && $this->orphanWouldDuplicateTimedOutSession($user, $reason, lock: true)) {
                return null;
            }

            if ($reason->isInactivityTimeout()) {
                $recent = WorkSessionTimeoutEvent::query()
                    ->where('user_id', $user->id)
                    ->where('occurred_at', '>=', $occurredAt->copy()->subSeconds(self::RACE_WINDOW_SECONDS))
                    ->whereIn('reason', [
                        WorkSessionEndReason::AwayTimeout->value,
                        WorkSessionEndReason::HumanInactivityStaff->value,
                        WorkSessionEndReason::HumanInactivitySuperAdmin->value,
                    ])
                    ->lockForUpdate()
                    ->exists();

                if ($recent) {
                    return null;
                }
            }

            return WorkSessionTimeoutEvent::query()->create([
                'user_id' => $user->id,
                'occurred_at' => $occurredAt,
                'reason' => $reason,
                'role_snapshot' => $this->roleSnapshot($user),
                'inactivity_seconds' => $inactivitySeconds,
                'work_session_id' => $workSessionId,
            ]);
        });
    }

    private function orphanWouldDuplicateTimedOutSession(User $user, WorkSessionEndReason $reason, bool $lock): bool
    {
        if (! $reason->isInactivityTimeout()) {
            return false;
        }

        return $this->latestSessionEndedByInactivityTimeout($user, $lock);
    }

    private function latestSessionEndedByInactivityTimeout(User $user, bool $lock = false): bool
    {
        $query = WorkSession::query()
            ->where('user_id', $user->id)
            ->orderByDesc('login_at')
            ->orderByDesc('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $latest = $query->first();

        return $latest?->ended_reason?->isInactivityTimeout() === true;
    }

    private function roleSnapshot(User $user): string
    {
        $roles = $user->getRoleNames()->sort()->values()->implode(',');

        if ($roles === '') {
            $roles = 'none';
        }

        return mb_substr($roles, 0, 191);
    }
}
