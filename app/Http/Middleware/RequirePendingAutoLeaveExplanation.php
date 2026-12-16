<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Workforce\AutoLeaveAssignmentGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class RequirePendingAutoLeaveExplanation
{
    public function __construct(
        private readonly AutoLeaveAssignmentGuard $guard,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->gateIsActive()) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || $this->bypasses($user) || $this->isExcludedRoute($request)) {
            return $next($request);
        }

        if (! $this->hasPendingExplanation($user)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'An absence explanation is required before continuing.',
            ], 423);
        }

        return redirect()->route('workforce.absence-explanation');
    }

    public function gateIsActive(): bool
    {
        if (! (bool) config('workforce.auto_leave_explanation.enabled', false)) {
            return false;
        }

        return $this->startsAt() !== null;
    }

    public function hasPendingExplanation(User $user): bool
    {
        $startsAt = $this->startsAt();

        if ($startsAt === null) {
            return false;
        }

        return WorkforceAutoLeaveIncident::query()
            ->where('user_id', $user->id)
            ->whereNull('reversed_at')
            ->whereNull('explanation_submitted_at')
            ->whereDate('work_date', '<', $this->guard->workDate())
            ->whereDate('work_date', '>=', $startsAt)
            ->exists();
    }

    private function bypasses(User $user): bool
    {
        $roles = config('workforce.auto_leave_explanation.bypass_roles', []);

        if (! is_array($roles) || $roles === []) {
            return false;
        }

        return $user->hasAnyRole($roles);
    }

    private function isExcludedRoute(Request $request): bool
    {
        return $request->routeIs(
            'logout',
            'login',
            'workforce.absence-explanation',
            'workforce.absence-explanation.store',
            'session.status',
            'session.human-activity',
        );
    }

    private function startsAt(): ?string
    {
        $raw = trim((string) config('workforce.auto_leave_explanation.starts_at', ''));

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
