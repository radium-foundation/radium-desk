@extends('layouts.app')

@section('title', 'Attendance')

@section('content')
    @php
        /** @var \App\Data\Workforce\AttendanceMatrixReport $report */
        /** @var \App\Data\Workforce\PayrollMonthLockStatus $payrollLock */
        $lateLoginBlocks = $lateLoginBlocks ?? collect();
        $autoLeaveRows = $autoLeaveRows ?? collect();
        $showActionStrip = ($showShortAttendanceMorningReminder ?? false)
            || (($canOverrideAutoLeave ?? false) && $autoLeaveRows->isNotEmpty())
            || (($canUnblockLateLogin ?? false) && $lateLoginBlocks->isNotEmpty());
    @endphp

    <div class="workforce-management-page workforce-management-page--compact" data-workforce-management-attendance>
        @include('navigation.control-and-admin-workspace-nav', ['active' => 'attendance'])

        <header class="wm-page-header">
            <div class="wm-page-header__eyebrow">Workforce Management</div>
            <h1 class="wm-page-header__title">Attendance</h1>
            <p class="wm-page-header__subtitle">{{ $report->monthLabel }} · team register overview</p>
        </header>

        @include('workforce-management.partials.workspace-nav', ['active' => 'attendance'])

        @error('month')
            <div class="alert alert-danger" role="alert">{{ $message }}</div>
        @enderror

        @error('auto_leave')
            <div class="alert alert-danger" role="alert">{{ $message }}</div>
        @enderror

        @if (session('status') === 'auto-leave-marked-present')
            <div class="alert alert-success" role="status">Marked Present. The Auto Leave override was recorded.</div>
        @endif

        @if ($showActionStrip)
            <section class="wm-action-strip" aria-label="Attendance actions needing attention">
                @if ($showShortAttendanceMorningReminder ?? false)
                    <a
                        href="{{ route('workforce-management.short-attendance.index', ['period' => 'yesterday', 'status' => 'pending']) }}"
                        class="wm-action-strip__pill"
                    >Short Attendance: Yesterday pending →</a>
                @endif

                @if (($canOverrideAutoLeave ?? false) && $autoLeaveRows->isNotEmpty())
                    <details class="wm-action-strip__details">
                        <summary class="wm-action-strip__pill wm-action-strip__pill--toggle">
                            Auto Leave: {{ $autoLeaveRows->count() }} unresolved ▾
                        </summary>
                        <div class="wm-action-strip__panel">
                            <table class="table table-sm wm-auto-leave-table mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Employee</th>
                                        <th scope="col">Date</th>
                                        <th scope="col">Explanation</th>
                                        <th scope="col">Informed manager</th>
                                        <th scope="col" class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($autoLeaveRows as $autoLeave)
                                        <tr>
                                            <td>
                                                {{ $autoLeave->user?->name }}
                                                @php
                                                    $repeatLabel = \App\Services\Workforce\AutoLeaveRepeatAbsence::label((int) ($autoLeaveRepeatCounts[$autoLeave->user_id] ?? 0));
                                                @endphp
                                                @if($repeatLabel)
                                                    <div class="small text-secondary" data-repeat-unplanned-absence>{{ $repeatLabel }}</div>
                                                @endif
                                            </td>
                                            <td>{{ $autoLeave->work_date->format('j M Y') }}</td>
                                            <td>
                                                @if($autoLeave->explanation_submitted_at)
                                                    <div>{{ \App\Enums\AutoLeaveExplanationCategory::tryFrom((string) $autoLeave->explanation_category)?->label() }}</div>
                                                    <div class="small text-muted">{{ \Illuminate\Support\Str::limit((string) $autoLeave->explanation_text, 80) }}</div>
                                                @else
                                                    <span class="text-muted">Pending</span>
                                                @endif
                                            </td>
                                            <td>
                                                @if($autoLeave->explanation_submitted_at)
                                                    {{ $autoLeave->informed_manager ? 'Yes' : 'No' }}
                                                    @if($autoLeave->informed_manager && $autoLeave->informed_manager_name)
                                                        <span class="text-muted">· {{ $autoLeave->informed_manager_name }}</span>
                                                    @endif
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                            <td class="text-end">
                                                <form
                                                    method="POST"
                                                    action="{{ route('workforce-management.attendance.auto-leave-present') }}"
                                                    class="d-flex flex-wrap gap-2 align-items-center justify-content-end"
                                                    data-auto-leave-override
                                                >
                                                    @csrf
                                                    <input type="hidden" name="user_id" value="{{ $autoLeave->user_id }}">
                                                    <input type="hidden" name="work_date" value="{{ $autoLeave->work_date->toDateString() }}">
                                                    <input type="hidden" name="month" value="{{ $monthValue }}">
                                                    <input
                                                        type="text"
                                                        name="reason"
                                                        class="form-control form-control-sm"
                                                        style="max-width: 14rem"
                                                        placeholder="Reason (optional)"
                                                        maxlength="500"
                                                        aria-label="Override reason for {{ $autoLeave->user?->name }}"
                                                    >
                                                    <button type="submit" class="btn btn-sm btn-primary">
                                                        Mark Present (Override Auto Leave)
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif

                @if (($canUnblockLateLogin ?? false) && $lateLoginBlocks->isNotEmpty())
                    <details class="wm-action-strip__details">
                        <summary class="wm-action-strip__pill wm-action-strip__pill--toggle">
                            Late-Login Blocks (Today): {{ $lateLoginBlocks->count() }} blocked ▾
                        </summary>
                        <div class="wm-action-strip__panel">
                            @include('workforce-management.late-login-blocks.panel', [
                                'blocks' => $lateLoginBlocks,
                                'compact' => true,
                                'embedded' => true,
                            ])
                        </div>
                    </details>
                @endif
            </section>
        @endif

        <section
            @class([
                'wm-summary-strip',
                'wm-summary-strip--six' => $shortAttendanceTodayPendingCount !== null,
            ])
            data-attendance-team-summary
            aria-label="Month attendance totals"
        >
            <div class="wm-summary-strip__heading">
                <span class="wm-toolbar__label">Month totals</span>
                <span class="wm-summary-strip__hint">Person-days for {{ $report->monthLabel }}</span>
            </div>
            @if ($shortAttendanceTodayPendingCount !== null)
                <a
                    href="{{ route('workforce-management.short-attendance.index', ['period' => 'today', 'status' => 'pending']) }}"
                    class="wm-summary-card wm-summary-card--absent text-decoration-none"
                >
                    <div class="wm-summary-card__label">Today's SA</div>
                    <div class="wm-summary-card__value" data-summary="sa-pending-today">{{ $shortAttendanceTodayPendingCount }}</div>
                    <div class="wm-summary-card__meta">Pending review</div>
                </a>
            @endif
            <article class="wm-summary-card wm-summary-card--present">
                <div class="wm-summary-card__label">Present</div>
                <div class="wm-summary-card__value" data-summary="present">{{ $report->teamSummary->present }}</div>
                <div class="wm-summary-card__meta">Month total</div>
            </article>
            <article class="wm-summary-card wm-summary-card--absent">
                <div class="wm-summary-card__label">Absent</div>
                <div class="wm-summary-card__value" data-summary="absent">{{ $report->teamSummary->absent }}</div>
                <div class="wm-summary-card__meta">Month total</div>
            </article>
            <article class="wm-summary-card wm-summary-card--leave">
                <div class="wm-summary-card__label">Leave</div>
                <div class="wm-summary-card__value" data-summary="leave">{{ $report->teamSummary->leave }}</div>
                <div class="wm-summary-card__meta">Month total</div>
            </article>
            <article class="wm-summary-card wm-summary-card--late">
                <div class="wm-summary-card__label">Late</div>
                <div class="wm-summary-card__value" data-summary="late">{{ $report->teamSummary->late }}</div>
                <div class="wm-summary-card__meta">Month total</div>
            </article>
            <article class="wm-summary-card wm-summary-card--holiday">
                <div class="wm-summary-card__label">Holiday</div>
                <div class="wm-summary-card__value" data-summary="holiday">{{ $report->teamSummary->holiday }}</div>
                <div class="wm-summary-card__meta">Month total</div>
            </article>
        </section>

        <div class="wm-toolbar wm-toolbar--with-payroll" role="search">
            <form method="GET" action="{{ route('workforce-management.attendance.index') }}" class="wm-toolbar__form">
                <div class="wm-toolbar__field">
                    <label for="attendance-month" class="wm-toolbar__label">Month</label>
                    <input
                        type="month"
                        id="attendance-month"
                        name="month"
                        class="form-control wm-toolbar__control"
                        value="{{ $monthValue }}"
                        required
                    >
                </div>
                <div class="wm-toolbar__divider" aria-hidden="true"></div>
                <div class="wm-toolbar__field wm-toolbar__field--grow">
                    <label for="attendance-search" class="wm-toolbar__label">Search employee</label>
                    <input
                        type="search"
                        id="attendance-search"
                        class="form-control wm-toolbar__control"
                        placeholder="Filter by name"
                        autocomplete="off"
                        data-attendance-search
                    >
                </div>
                <div class="wm-toolbar__actions">
                    <button type="submit" class="btn btn-primary wm-toolbar__submit">Apply</button>
                </div>
            </form>

            <div class="wm-toolbar__payroll wm-payroll-lock wm-payroll-lock--inline" aria-label="Payroll lock status">
                <div class="wm-payroll-lock__status">
                    <span class="wm-toolbar__label">Payroll</span>
                    @if ($payrollLock->isLocked())
                        <span class="wm-payroll-lock__badge wm-payroll-lock__badge--locked">Locked</span>
                    @else
                        <span class="wm-payroll-lock__badge wm-payroll-lock__badge--open">Open</span>
                    @endif
                </div>

                @if ($canManagePayrollLock)
                    <div class="wm-payroll-lock__actions">
                        @if ($payrollLock->isLocked())
                            <form method="POST" action="{{ route('workforce-management.attendance.payroll-unlock') }}" class="wm-payroll-lock__form">
                                @csrf
                                <input type="hidden" name="month" value="{{ $monthValue }}">
                                <input
                                    type="text"
                                    name="reason"
                                    class="form-control wm-toolbar__control"
                                    placeholder="Unlock reason (optional)"
                                    maxlength="1000"
                                >
                                <button type="submit" class="btn btn-outline-secondary btn-sm wm-toolbar__submit">Unlock</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('workforce-management.attendance.payroll-lock') }}" class="wm-payroll-lock__form">
                                @csrf
                                <input type="hidden" name="month" value="{{ $monthValue }}">
                                <input
                                    type="text"
                                    name="reason"
                                    class="form-control wm-toolbar__control"
                                    placeholder="Lock reason (optional)"
                                    maxlength="1000"
                                >
                                <button type="submit" class="btn btn-primary btn-sm wm-toolbar__submit">Lock month</button>
                            </form>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        <div class="wm-matrix-panel">
            <div class="wm-matrix-panel__meta">
                <div class="attendance-matrix-legend" aria-label="Attendance legend">
                    <span class="attendance-matrix-badge attendance-matrix-badge--success" title="Present">P · Present</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--danger" title="Absent">A · Absent</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--short" title="Short Attendance">SA · Short Attendance</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--warning" title="Late">L · Late</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--info" title="Leave">V · Leave</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--info" title="Auto Leave">AL · Auto Leave</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--half" title="Half Day">H · Half Day</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--holiday" title="Holiday">N · Holiday</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--secondary" title="Weekly Off">W · Weekly Off</span>
                    <span class="attendance-matrix-badge attendance-matrix-badge--primary" title="Extra Working">E · Extra Working</span>
                </div>
                <div class="wm-matrix-panel__note">
                    Hours from attendance register · generated {{ $report->generatedAt->format('M j, Y H:i') }}
                    @if ($payrollLock->isLocked())
                        · read-only (payroll locked)
                    @endif
                </div>
            </div>

            <div class="wm-matrix-panel__body">
                @include('workforce-management.partials.attendance-matrix', [
                    'report' => $report,
                    'autoLeaveRepeatCounts' => $autoLeaveRepeatCounts ?? [],
                ])
            </div>
        </div>

        @include('workforce-management.member-360.drawer-host')
    </div>
@endsection