<?php

namespace App\Services\Operations;

use App\Models\StaffMobileUsageDay;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MobileDeskUsageService
{
    public const TIMEZONE = 'Asia/Kolkata';

    public function recordLogin(User $user, ?Carbon $at = null): void
    {
        $this->touch($user, $at ?? now(), login: true, action: false);
    }

    public function recordHeartbeat(User $user, ?Carbon $at = null): void
    {
        $this->touch($user, $at ?? now(), login: false, action: false);
    }

    public function recordAction(User $user, ?Carbon $at = null): void
    {
        $this->touch($user, $at ?? now(), login: false, action: true);
    }

    public function recordRequest(User $user, Request $request, ?Carbon $at = null): void
    {
        $this->touch($user, $at ?? now(), login: false, action: ! $request->isMethodSafe());
    }

    /**
     * Previous completed Monday–Sunday in Asia/Kolkata.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function previousCompletedWeek(Carbon $now): array
    {
        $now = $now->copy()->timezone(self::TIMEZONE);
        $thisMonday = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $start = $thisMonday->copy()->subWeek();
        $end = $thisMonday->copy()->subDay()->startOfDay();

        return [$start, $end];
    }

    /**
     * @return list<array{user_id: int, name: string, logins: int, active_seconds: int, actions: int}>
     */
    public function summaryBetween(Carbon $start, Carbon $end): array
    {
        $startDate = $start->copy()->timezone(self::TIMEZONE)->toDateString();
        $endDate = $end->copy()->timezone(self::TIMEZONE)->toDateString();

        $totals = StaffMobileUsageDay::query()
            ->select('user_id')
            ->selectRaw('SUM(login_count) as login_count')
            ->selectRaw('SUM(active_seconds) as active_seconds')
            ->selectRaw('SUM(action_count) as action_count')
            ->whereDate('usage_date', '>=', $startDate)
            ->whereDate('usage_date', '<=', $endDate)
            ->groupBy('user_id')
            ->get();

        if ($totals->isEmpty()) {
            return [];
        }

        $users = User::query()
            ->whereIn('id', $totals->pluck('user_id'))
            ->get()
            ->keyBy('id');
        $rows = [];

        foreach ($totals as $total) {
            $logins = (int) $total->login_count;
            $seconds = (int) $total->active_seconds;
            $actions = (int) $total->action_count;

            if ($logins === 0 && $seconds === 0 && $actions === 0) {
                continue;
            }

            $user = $users->get($total->user_id);

            if ($user === null) {
                continue;
            }

            $rows[] = [
                'user_id' => (int) $user->id,
                'name' => $this->displayName($user),
                'logins' => $logins,
                'active_seconds' => $seconds,
                'actions' => $actions,
            ];
        }

        usort($rows, function (array $left, array $right): int {
            return [
                $right['active_seconds'],
                $left['name'],
                $left['user_id'],
            ] <=> [
                $left['active_seconds'],
                $right['name'],
                $right['user_id'],
            ];
        });

        return $rows;
    }

    public function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return sprintf('%d:%02d', $hours, $minutes);
    }

    private function touch(User $user, Carbon $at, bool $login, bool $action): void
    {
        $at = $at->copy()->timezone(self::TIMEZONE);
        $date = $at->toDateString();

        DB::transaction(function () use ($user, $at, $date, $login, $action): void {
            $row = StaffMobileUsageDay::query()
                ->where('user_id', $user->id)
                ->whereDate('usage_date', $date)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                StaffMobileUsageDay::query()->create([
                    'user_id' => $user->id,
                    'usage_date' => $date,
                    'login_count' => $login ? 1 : 0,
                    'active_seconds' => 0,
                    'action_count' => $action ? 1 : 0,
                    'last_signal_at' => $at,
                ]);

                return;
            }

            $gap = 0;

            if ($row->last_signal_at !== null) {
                $seconds = $at->getTimestamp() - $row->last_signal_at->getTimestamp();

                if ($seconds > 0 && $seconds <= $this->activeGapCapSeconds()) {
                    $gap = $seconds;
                }
            }

            $row->active_seconds = (int) $row->active_seconds + $gap;

            if ($login) {
                $row->login_count = (int) $row->login_count + 1;
            }

            if ($action) {
                $row->action_count = (int) $row->action_count + 1;
            }

            $row->last_signal_at = $at;
            $row->save();
        });
    }

    private function activeGapCapSeconds(): int
    {
        return max(1, (int) config('presence.active_threshold_minutes', 5)) * 60;
    }

    private function displayName(User $user): string
    {
        $name = trim((string) $user->name);
        $name = str_replace(["\r", "\n", '|'], ' ', $name);
        $name = preg_replace('/\s+/', ' ', $name) ?? $name;

        return $name !== '' ? $name : 'Staff';
    }
}
