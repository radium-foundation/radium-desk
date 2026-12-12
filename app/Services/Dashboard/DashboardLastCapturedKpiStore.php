<?php

namespace App\Services\Dashboard;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Per-user last successful dashboard KPI numbers.
 *
 * The hardware workspace shell does not recompute the service-case strip.
 * This store lets that first paint reuse the previous capture instead of
 * rendering an em dash. Redis (or the configured cache store) holds it.
 */
final class DashboardLastCapturedKpiStore
{
    /**
     * @return array<string, mixed>|null
     */
    public function get(int $userId): ?array
    {
        $cached = Cache::get($this->key($userId));

        return is_array($cached) ? $cached : null;
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    public function capture(User $user, array $stats): void
    {
        if ((bool) ($stats['kpi_strip_pending'] ?? false)) {
            return;
        }

        $snapshot = [
            'open_cases' => (int) ($stats['open_cases'] ?? $stats['open_incidents'] ?? 0),
            'overdue_cases' => (int) ($stats['overdue_cases'] ?? 0),
            'waiting_cases' => (int) ($stats['waiting_cases'] ?? 0),
            'total_active_cases' => array_key_exists('total_active_cases', $stats)
                ? (int) $stats['total_active_cases']
                : null,
            'pending_refunds' => array_key_exists('pending_refunds', $stats)
                ? (int) $stats['pending_refunds']
                : null,
            'email_intake_widget' => $this->jsonArray($stats['email_intake_widget'] ?? null),
            'todo_widget' => $this->jsonArray($stats['todo_widget'] ?? null),
            'whatsapp_inbox_widget' => $this->jsonArray($stats['whatsapp_inbox_widget'] ?? null),
            'hardware_stuck_orders' => $this->jsonArray($stats['hardware_stuck_orders'] ?? null),
            'hardware_stuck_orders_meta' => $this->jsonArray($stats['hardware_stuck_orders_meta'] ?? null),
            'captured_at' => now()->toIso8601String(),
        ];

        Cache::put($this->key($user->id), $snapshot, now()->addSeconds($this->ttlSeconds()));
    }

    public function forget(int $userId): void
    {
        Cache::forget($this->key($userId));
    }

    /**
     * @param  array<string, mixed>|null  $captured
     */
    public function isFresh(?array $captured): bool
    {
        if ($captured === null) {
            return false;
        }

        $capturedAt = $captured['captured_at'] ?? null;
        if (! is_string($capturedAt) || $capturedAt === '') {
            return false;
        }

        try {
            $instant = \Illuminate\Support\Carbon::parse($capturedAt);
        } catch (\Throwable) {
            return false;
        }

        return $instant->greaterThanOrEqualTo(now()->subSeconds($this->freshWindowSeconds()));
    }

    public function freshWindowSeconds(): int
    {
        return max(15, min(300, (int) config('dashboard.kpi_fresh_window_seconds', 60)));
    }

    public function ttlSeconds(): int
    {
        return max(900, min(1800, (int) config('dashboard.kpi_last_captured_ttl_seconds', 1200)));
    }

    private function key(int $userId): string
    {
        return 'dashboard.kpi.last_captured.user.'.$userId;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonArray(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $encoded = json_encode($value);
        if ($encoded === false) {
            return null;
        }

        $decoded = json_decode($encoded, true);

        return is_array($decoded) ? $decoded : null;
    }
}
