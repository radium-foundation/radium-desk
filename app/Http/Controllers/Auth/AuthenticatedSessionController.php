<?php

namespace App\Http\Controllers\Auth;

use App\Enums\WorkSessionEndReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\IraAssignmentTelegramBatchService;
use App\Services\Operations\OperationsRoleService;
use App\Services\Operations\PresenceEngineService;
use App\Support\Auth\SafeLocalRedirectPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function __construct(
        private readonly PresenceEngineService $presenceEngine,
        private readonly OperationsRoleService $roleService,
        private readonly IraAssignmentTelegramBatchService $iraAssignmentTelegramBatchService,
        private readonly HumanInactivityService $humanInactivity,
    ) {}

    /**
     * Display the login view.
     */
    public function create(Request $request): View
    {
        if (! $request->session()->has('url.intended')) {
            $validated = SafeLocalRedirectPath::validate($request->query('intended'));

            if ($validated !== null) {
                $request->session()->put('url.intended', $validated);
            }
        }

        $sessionExpired = $request->query('expired') === '1'
            || $request->boolean('expired');

        return view('auth.login', [
            'sessionExpired' => $sessionExpired,
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $this->humanInactivity->recordHumanInteraction($request);

        $user = $request->user();

        if ($user !== null && $this->roleService->isTeamMember($user)) {
            $this->presenceEngine->startSession($user);
            $this->iraAssignmentTelegramBatchService->flushForUserIfPending($user);
        }

        $home = $user !== null && $user->can('platform-dashboard.view')
            ? route('admin.platform.index', absolute: false)
            : route('dashboard', absolute: false);

        return redirect()->intended($home);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user !== null && $this->roleService->isTeamMember($user)) {
            $this->presenceEngine->closeSession($user, WorkSessionEndReason::ManualLogout);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
