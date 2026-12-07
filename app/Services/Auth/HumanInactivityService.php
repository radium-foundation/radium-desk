<?php

namespace App\Services\Auth;

use App\Enums\WorkSessionEndReason;
use App\Models\User;
use App\Services\Operations\PresenceEngineService;
use App\Support\Device\DeviceClassResolver;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class HumanInactivityService
{
    public const SESSION_KEY = 'human_last_interaction_at';

    public const STAFF_TIMEOUT_MINUTES = 15;

    public const SUPER_ADMIN_TIMEOUT_MINUTES = 60;

    /** Server freshness window for attendance side-effects tied to human signals. */
    public const PRESENCE_HUMAN_FRESHNESS_MINUTES = 5;

    /**
     * Polls, probes, and realtime auth. These must not advance the human
     * inactivity clock or be recorded as desk presence.
     *
     * @var list<string>
     */
    private const BACKGROUND_ROUTE_NAMES = [
        'session.status',
        'session.human-activity',
        'presence.heartbeat',
        'dashboard.live',
        'dashboard.live.counts',
        'dashboard.live.rows',
        'dashboard.live.hardware',
        'dashboard.hardware.rows',
        'dashboard.hardware.counts',
        'dashboard.hardware.shiprocket-balance',
        'dashboard.hardware.stuck-summary',
        'notifications.poll',
        'dashboard.realtime.connection-status',
        'broadcasting.auth',
    ];

    /**
     * Laravel registers broadcasting/auth with a generated route name, so the
     * path is the stable check. Named matches above still apply when present.
     *
     * @var list<string>
     */
    private const BACKGROUND_PATHS = [
        'broadcasting/auth',
    ];

    public function __construct(
        private readonly PresenceEngineService $presenceEngine,
        private readonly DeviceClassResolver $deviceClassResolver,
    ) {}

    public function timeoutMinutes(User $user): int
    {
        if ($user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return self::SUPER_ADMIN_TIMEOUT_MINUTES;
        }

        return self::STAFF_TIMEOUT_MINUTES;
    }

    public function recordHumanInteraction(Request $request, ?Carbon $at = null): void
    {
        $at ??= now();
        $request->session()->put(self::SESSION_KEY, $at->getTimestamp());
    }

    public function initializeLegacyHumanInteractionIfMissing(Request $request, ?Carbon $at = null): bool
    {
        if (! $request->hasSession() || ! $request->session()->missing(self::SESSION_KEY)) {
            return false;
        }

        $this->recordHumanInteraction($request, $at);

        return true;
    }

    public function presenceHumanFreshnessMinutes(): int
    {
        $configured = (int) config('presence.active_threshold_minutes', self::PRESENCE_HUMAN_FRESHNESS_MINUTES);

        return max(1, $configured);
    }

    public function lastHumanInteractionAt(Request $request): ?Carbon
    {
        $value = $request->session()->get(self::SESSION_KEY);

        if (! is_int($value) && ! is_numeric($value)) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $value);
    }

    public function isExpired(User $user, Request $request, ?Carbon $at = null): bool
    {
        $at ??= now();
        $last = $this->lastHumanInteractionAt($request);

        if ($last === null) {
            return false;
        }

        return $last->diffInMinutes($at) >= $this->timeoutMinutes($user);
    }

    public function hasFreshHumanInteraction(Request $request, ?Carbon $at = null, ?int $withinMinutes = null): bool
    {
        $at ??= now();
        $withinMinutes ??= $this->presenceHumanFreshnessMinutes();
        $last = $this->lastHumanInteractionAt($request);

        if ($last === null) {
            return false;
        }

        return $last->diffInMinutes($at) < max(1, $withinMinutes);
    }

    /**
     * Named polls/probes plus broadcasting/auth. Safe page navigations are not
     * included: those still count as presence. The human clock treats every
     * safe method as non-interactive via isBackgroundInteractionRoute().
     */
    public function isBackgroundRoute(Request $request): bool
    {
        if ($request->routeIs(self::BACKGROUND_ROUTE_NAMES)) {
            return true;
        }

        foreach (self::BACKGROUND_PATHS as $path) {
            if ($request->is($path)) {
                return true;
            }
        }

        $uri = $request->route()?->uri();

        return is_string($uri) && in_array(trim($uri, '/'), self::BACKGROUND_PATHS, true);
    }

    public function isBackgroundInteractionRoute(Request $request): bool
    {
        if ($this->isBackgroundRoute($request)) {
            return true;
        }

        if ($request->isMethodSafe()) {
            return true;
        }

        return false;
    }

    public function shouldAdvanceHumanClockFromRequest(Request $request): bool
    {
        if ($request->user() === null) {
            return false;
        }

        if ($this->isBackgroundInteractionRoute($request)) {
            return false;
        }

        return true;
    }

    /**
     * Mobile use keeps its own inactivity clock, but it is not desk presence.
     * Callers must not start a shift, mark attendance, or add active work time
     * when this returns false.
     */
    public function countsAsDeskPresence(Request $request): bool
    {
        return ! $this->deviceClassResolver->isMobile($request);
    }

    public function terminateExpiredSession(User $user, Request $request): void
    {
        $at = now();
        $last = $this->lastHumanInteractionAt($request);
        $inactivitySeconds = $last === null ? null : max(0, (int) $last->diffInSeconds($at));
        $reason = $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)
            ? WorkSessionEndReason::HumanInactivitySuperAdmin
            : WorkSessionEndReason::HumanInactivityStaff;

        $this->presenceEngine->closeForHumanInactivity($user, $reason, $inactivitySeconds, $at);

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        DB::table('sessions')->where('user_id', $user->id)->delete();
    }
}
