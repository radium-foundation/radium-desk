<?php

namespace App\Http\Middleware;

use App\Support\Workforce\MobileLeaveOnlyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictMobileToLeaveRequests
{
    public function __construct(
        private readonly MobileLeaveOnlyAccess $mobileLeaveOnlyAccess,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->mobileLeaveOnlyAccess->applies($request)) {
            return $next($request);
        }

        if ($this->isAllowedRoute($request)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return redirect()->route('leave-requests.index');
    }

    private function isAllowedRoute(Request $request): bool
    {
        if ($request->is('up')) {
            return true;
        }

        return $request->routeIs(
            'logout',
            'password.*',
            'verification.*',
            'session.status',
            'session.human-activity',
            'leave-requests.index',
            'leave-requests.create',
            'leave-requests.store',
            'leave-requests.show',
            'leave-requests.edit',
            'leave-requests.update',
            'leave-requests.destroy',
            'leave-requests.amendments.store',
            'workforce.absence-explanation',
            'workforce.absence-explanation.store',
        );
    }
}