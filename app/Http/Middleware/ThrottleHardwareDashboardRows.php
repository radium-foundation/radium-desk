<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stops one tab from stacking /dashboard/hardware/rows work on the PHP pool.
 * Overlapping calls return immediately. A per-user ceiling remains after that.
 */
class ThrottleHardwareDashboardRows
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = self::actor($request);
        $maxAttempts = max(1, (int) config('dashboard.hardware_rows_rate_limit_per_minute', 40));

        if (RateLimiter::tooManyAttempts(self::rateKey($actor), $maxAttempts)) {
            return self::tooMany(RateLimiter::availableIn(self::rateKey($actor)));
        }

        $lockKey = self::lockKey($actor);
        $lockTtl = max(5, (int) config('dashboard.hardware_rows_inflight_ttl_seconds', 30));
        if (! Cache::add($lockKey, 1, $lockTtl)) {
            return self::tooMany(1);
        }

        RateLimiter::hit(self::rateKey($actor), 60);

        try {
            return $next($request);
        } finally {
            Cache::forget($lockKey);
        }
    }

    public static function actor(Request $request): string
    {
        $userId = $request->user()?->getAuthIdentifier();

        return $userId !== null ? 'user:'.$userId : 'ip:'.$request->ip();
    }

    public static function rateKey(string $actor): string
    {
        return 'hardware-rows:'.$actor;
    }

    public static function lockKey(string $actor): string
    {
        return 'hardware-rows-inflight:'.$actor;
    }

    private static function tooMany(int $retryAfter): Response
    {
        $retryAfter = max(1, $retryAfter);

        return response()->json([
            'message' => 'Too many hardware queue refreshes. Please wait a moment.',
        ], 429)->header('Retry-After', (string) $retryAfter);
    }
}
