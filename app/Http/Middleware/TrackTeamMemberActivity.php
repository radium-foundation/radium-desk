<?php

namespace App\Http\Middleware;

use App\Enums\PresenceActivityType;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\IraAssignmentTelegramBatchService;
use App\Services\Operations\MobileDeskUsageService;
use App\Services\Operations\OperationsRoleService;
use App\Services\Operations\PresenceEngineService;
use App\Services\Operations\TeamMemberActivityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackTeamMemberActivity
{
    public function __construct(
        private readonly TeamMemberActivityService $activityService,
        private readonly PresenceEngineService $presenceEngine,
        private readonly OperationsRoleService $roleService,
        private readonly IraAssignmentTelegramBatchService $iraAssignmentTelegramBatchService,
        private readonly HumanInactivityService $humanInactivity,
        private readonly MobileDeskUsageService $mobileUsage,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $skipPresenceSideEffects = $request->routeIs('logout')
            || $this->humanInactivity->isBackgroundRoute($request);
        $countsAsDeskPresence = $this->humanInactivity->countsAsDeskPresence($request);

        if ($user !== null && $countsAsDeskPresence && $this->roleService->isTeamMember($user)) {
            if (
                ! $request->routeIs('logout')
                && $this->presenceEngine->shouldForceLogout($user)
            ) {
                $this->presenceEngine->forceLogoutUser($user, $request);

                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'Your session ended due to inactivity.',
                        'logout' => true,
                    ], 401);
                }

                return redirect()
                    ->guest(route('login'))
                    ->withErrors(['email' => 'Your session ended due to inactivity. Please sign in again.']);
            }
        }

        $response = $next($request);

        if (
            $user !== null
            && ! $countsAsDeskPresence
            && ! $skipPresenceSideEffects
            && $this->roleService->isTeamMember($user)
        ) {
            $this->mobileUsage->recordRequest($user, $request);
        }

        if ($user !== null && $countsAsDeskPresence && ! $skipPresenceSideEffects) {
            $this->activityService->recordSystemActivity($user);
            $this->presenceEngine->recordActivity(
                $user,
                PresenceActivityType::System,
                createIfMissing: true,
            );
        }

        if (
            $user !== null
            && ! $skipPresenceSideEffects
            && $this->roleService->isTeamMember($user)
        ) {
            $this->iraAssignmentTelegramBatchService->flushForUserIfPending($user);
        }

        return $response;
    }
}
