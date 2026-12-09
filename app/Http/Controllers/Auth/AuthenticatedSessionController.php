<?php

namespace App\Http\Controllers\Auth;

use App\Enums\DeviceClass;
use App\Enums\WorkSessionEndReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\HumanInactivityService;
use App\Services\Operations\IraAssignmentTelegramBatchService;
use App\Services\Operations\LateLoginGateService;
use App\Services\Operations\MobileDeskUsageService;
use App\Services\Operations\OperationsRoleService;
use App\Services\Operations\PresenceEngineService;
use App\Support\Auth\SafeLocalRedirectPath;
use App\Support\Device\DeviceClassResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function __construct(
        private readonly PresenceEngineService $presenceEngine,
        private readonly OperationsRoleService $roleService,
        private readonly IraAssignmentTelegramBatchService $iraAssignmentTelegramBatchService,
        private readonly HumanInactivityService $humanInactivity,
        private readonly DeviceClassResolver $deviceClassResolver,
        private readonly MobileDeskUsageService $mobileUsage,
        private readonly LateLoginGateService $lateLoginGate,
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
        $device = $this->deviceClassResolver->resolve($request);

        $request->authenticate();

        $user = $request->user();
        $lateLogin = $user !== null ? $this->lateLoginGate->evaluate($user) : null;

        if ($lateLogin?->blocked) {
            Auth::guard('web')->logout();

            throw ValidationException::withMessages([
                'email' => (string) $lateLogin->loginMessage,
            ]);
        }

        $request->session()->regenerate();

        if ($device === DeviceClass::Mobile) {
            $request->session()->put(DeviceClassResolver::SESSION_KEY, DeviceClass::Mobile->value);
        }

        $this->humanInactivity->recordHumanInteraction($request);

        $user = $request->user();

        if ($lateLogin?->warningMessage !== null) {
            $request->session()->flash(
                LateLoginGateService::WARNING_SESSION_KEY,
                $lateLogin->warningMessage,
            );
        }

        if ($user !== null && $this->roleService->isTeamMember($user)) {
            if ($device === DeviceClass::Mobile) {
                $this->mobileUsage->recordLogin($user);
            } else {
                $this->presenceEngine->startSession($user);
            }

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
