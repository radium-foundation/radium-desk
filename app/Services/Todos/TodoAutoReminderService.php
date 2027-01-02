<?php

namespace App\Services\Todos;

use Illuminate\Support\Carbon;

class TodoAutoReminderService
{
    public function resolveRemindAt(?Carbon $dueAt, ?string $duePreset = null): ?Carbon
    {
        if ($dueAt === null || $dueAt->lte(now())) {
            return null;
        }

        $timezone = (string) config('app.timezone');
        $due = $dueAt->copy()->timezone($timezone);

        if (in_array($duePreset, ['today', 'tomorrow'], true)) {
            $atTenAm = $due->copy()->setTime(10, 0, 0);

            return $atTenAm->isFuture() ? $atTenAm : now()->addMinutes(5);
        }

        $leadMinutes = max(1, (int) config('todos.auto_reminder_lead_minutes', 60));
        $candidate = $due->copy()->subMinutes($leadMinutes);

        if ($due->lte(now()->addHour())) {
            return now()->addMinutes(5);
        }

        if ($candidate->lte(now())) {
            return now()->addMinutes(5);
        }

        return $candidate;
    }

    public function resolveDueFromPreset(?string $preset): ?Carbon
    {
        if ($preset === null || $preset === '' || $preset === 'none') {
            return null;
        }

        $timezone = (string) config('app.timezone');
        $now = now($timezone);

        return match ($preset) {
            'today' => $now->copy()->setTime(18, 0, 0),
            'tomorrow' => $now->copy()->addDay()->setTime(11, 0, 0),
            'in_2h' => $now->copy()->addHours(2),
            'next_week' => $now->copy()->next(Carbon::MONDAY)->setTime(11, 0, 0),
            default => null,
        };
    }

    public function resolveSnoozeRemindAt(string $preset): Carbon
    {
        $timezone = (string) config('app.timezone');
        $now = now($timezone);

        return match ($preset) {
            '1h' => $now->copy()->addHour(),
            '3h' => $now->copy()->addHours(3),
            'tomorrow_10am' => $now->copy()->addDay()->setTime(10, 0, 0),
            default => throw new \InvalidArgumentException('Unsupported snooze preset.'),
        };
    }
}