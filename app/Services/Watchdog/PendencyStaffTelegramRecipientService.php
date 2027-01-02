<?php

namespace App\Services\Watchdog;

use App\Enums\WorkCalendarDayStatus;
use App\Models\User;
use App\Services\Operations\WorkCalendarService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PendencyStaffTelegramRecipientService
{
    public function __construct(
        private readonly WorkCalendarService $workCalendar,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function eligibleRecipients(?Carbon $now = null): Collection
    {
        $now = ($now ?? now())->copy()->timezone(WatchdogBusinessHours::timezone());
        $names = $this->configuredStaffNames();
        if ($names === []) {
            return collect();
        }

        $windowMinutes = max(1, (int) config('watchdog.pendency_staff_session_window_minutes', 30));
        $sessionCutoff = $now->copy()->subMinutes($windowMinutes)->getTimestamp();
        $activeUserIds = DB::table('sessions')
            ->where('last_activity', '>=', $sessionCutoff)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($activeUserIds === []) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $activeUserIds)
            ->where('is_active', true)
            ->whereNotNull('telegram_chat_id')
            ->where(function ($query): void {
                $query->where('telegram_notifications_enabled', true)
                    ->orWhereNull('telegram_notifications_enabled');
            })
            ->get()
            ->filter(fn (User $user): bool => $this->matchesStaffName($user, $names))
            ->filter(fn (User $user): bool => $this->withinWorkingHours($user, $now))
            ->values();
    }

    /**
     * @return list<string>
     */
    private function configuredStaffNames(): array
    {
        $names = config('watchdog.pendency_staff_names', []);
        if (! is_array($names)) {
            return [];
        }

        $normalized = [];
        foreach ($names as $name) {
            if (! is_string($name) && ! is_int($name)) {
                continue;
            }
            $token = strtolower(trim((string) $name));
            if ($token !== '') {
                $normalized[$token] = $token;
            }
        }

        return array_values($normalized);
    }

    /**
     * @param  list<string>  $configuredNames lower-cased tokens
     */
    private function matchesStaffName(User $user, array $configuredNames): bool
    {
        $firstName = strtolower(trim((string) ($user->first_name ?? '')));
        if ($firstName !== '' && in_array($firstName, $configuredNames, true)) {
            return true;
        }

        $parts = preg_split('/\s+/u', trim((string) ($user->name ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $firstToken = strtolower(trim((string) ($parts[0] ?? '')));

        return $firstToken !== '' && in_array($firstToken, $configuredNames, true);
    }

    private function withinWorkingHours(User $user, Carbon $now): bool
    {
        $snapshot = $this->workCalendar->todayStatusFor($user, $now);
        $status = WorkCalendarDayStatus::tryFrom((string) ($snapshot['status'] ?? ''));

        if (in_array($status, [WorkCalendarDayStatus::Working, WorkCalendarDayStatus::Lunch], true)) {
            return true;
        }

        if ($status === WorkCalendarDayStatus::NoSchedule) {
            $endHm = (string) config('watchdog.pendency_business_hours_end', '19:30');

            return WatchdogBusinessHours::isOpen($now, $endHm);
        }

        return false;
    }
}