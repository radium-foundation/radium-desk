<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Http\Requests\LockPayrollMonthRequest;
use App\Http\Requests\MarkAutoLeavePresentRequest;
use App\Http\Requests\UnlockPayrollMonthRequest;
use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Operations\LateLoginGateService;
use App\Services\Workforce\AutoLeavePresentOverrideService;
use App\Services\Workforce\AutoLeaveRepeatAbsence;
use App\Services\Workforce\DailyWorkforceEngine;
use App\Services\Workforce\PayrollMonthLockService;
use App\Services\Workforce\ShortAttendance\ShortAttendanceReviewService;
use App\Support\Workforce\AttendanceManagementAccess;
use App\Support\Workforce\AutoLeaveOverrideAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class MonthlyAttendanceController extends Controller
{
    public function __construct(
        private readonly DailyWorkforceEngine $workforceEngine,
        private readonly PayrollMonthLockService $payrollMonthLockService,
        private readonly ShortAttendanceReviewService $shortAttendanceReviewService,
        private readonly LateLoginGateService $lateLoginGate,
    ) {
        $this->middleware(function ($request, $next) {
            // Temporary payroll lock: team-performance.view + allowlist.
            abort_unless(AttendanceManagementAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $month = $this->resolveMonth($request->query('month'));
        $user = $request->user();
        $canOverrideAutoLeave = AutoLeaveOverrideAccess::allows($user);
        $canUnblockLateLogin = $this->lateLoginGate->canUnblock($user);

        return view('workforce-management.attendance.index', [
            'report' => $this->workforceEngine->matrix($month),
            'monthValue' => $month->format('Y-m'),
            'payrollLock' => $this->payrollMonthLockService->statusForMonth($month),
            'canManagePayrollLock' => $user?->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN) ?? false,
            'canOverrideAutoLeave' => $canOverrideAutoLeave,
            'autoLeaveRows' => $canOverrideAutoLeave ? $this->openAutoLeaveRows($month) : collect(),
            'autoLeaveRepeatCounts' => AutoLeaveRepeatAbsence::unreversedCountsForMonth($month),
            'shortAttendanceTodayPendingCount' => $this->resolveShortAttendanceTodayPendingCount($user),
            'showShortAttendanceMorningReminder' => $this->shortAttendanceReviewService->canView($user)
                && $this->shortAttendanceReviewService->hasYesterdayPendingReminder(),
            'canUnblockLateLogin' => $canUnblockLateLogin,
            'lateLoginBlocks' => $canUnblockLateLogin ? $this->lateLoginGate->todayBlocked() : collect(),
        ]);
    }

    public function lock(LockPayrollMonthRequest $request): RedirectResponse
    {
        $month = $this->resolveMonth($request->validated('month'));

        $this->payrollMonthLockService->lock(
            month: $month,
            actor: $request->user(),
            reason: $request->validated('reason'),
        );

        return redirect()
            ->route('workforce-management.attendance.index', ['month' => $month->format('Y-m')])
            ->with('status', 'payroll-month-locked');
    }

    public function markAutoLeavePresent(
        MarkAutoLeavePresentRequest $request,
        AutoLeavePresentOverrideService $overrides,
    ): RedirectResponse {
        $workDate = (string) $request->validated('work_date');
        $month = $request->validated('month');
        $monthValue = is_string($month) && $month !== ''
            ? $month
            : Carbon::parse($workDate)->format('Y-m');

        $overrides->markPresent(
            actor: $request->user(),
            userId: (int) $request->validated('user_id'),
            workDate: $workDate,
            reason: $request->validated('reason'),
        );

        return redirect()
            ->route('workforce-management.attendance.index', ['month' => $monthValue])
            ->with('status', 'auto-leave-marked-present');
    }

    public function unlock(UnlockPayrollMonthRequest $request): RedirectResponse
    {
        $month = $this->resolveMonth($request->validated('month'));

        $this->payrollMonthLockService->unlock(
            month: $month,
            actor: $request->user(),
            reason: $request->validated('reason'),
        );

        return redirect()
            ->route('workforce-management.attendance.index', ['month' => $month->format('Y-m')])
            ->with('status', 'payroll-month-unlocked');
    }

    /**
     * @return Collection<int, WorkforceAutoLeaveIncident>
     */
    private function openAutoLeaveRows(Carbon $month): Collection
    {
        return WorkforceAutoLeaveIncident::query()
            ->with('user')
            ->whereNull('reversed_at')
            ->whereDate('work_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('work_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->orderBy('work_date')
            ->orderBy('user_id')
            ->get();
    }

    private function resolveMonth(mixed $month): Carbon
    {
        if (is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            return Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        }

        return now()->copy()->startOfMonth();
    }

    private function resolveShortAttendanceTodayPendingCount(?User $user): ?int
    {
        if (! $this->shortAttendanceReviewService->canView($user)) {
            return null;
        }

        return $this->shortAttendanceReviewService->dashboardPendingCounts()['today'];
    }
}
