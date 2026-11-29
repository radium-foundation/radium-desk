<?php

namespace App\Http\Middleware;

use App\Services\Auth\HumanInactivityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceHumanInactivityTimeout
{
    public function __construct(
        private readonly HumanInactivityService $humanInactivity,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user !== null && ! $request->routeIs('logout')) {
            $this->humanInactivity->initializeLegacyHumanInteractionIfMissing($request);

            if ($this->humanInactivity->isExpired($user, $request)) {
                $this->humanInactivity->terminateExpiredSession($user, $request);

                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'Your session expired due to inactivity.',
                        'logout' => true,
                    ], 401);
                }

                return redirect()
                    ->guest(route('login'))
                    ->withErrors(['email' => 'Your session expired due to inactivity. Please sign in again.']);
            }
        }

        $response = $next($request);

        if ($user !== null && $this->humanInactivity->shouldAdvanceHumanClockFromRequest($request)) {
            $this->humanInactivity->recordHumanInteraction($request);
        }

        return $response;
    }
}
