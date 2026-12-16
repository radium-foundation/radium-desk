<?php

namespace App\Http\Controllers\Workforce;

use App\Enums\AutoLeaveExplanationCategory;
use App\Enums\WorkforceAuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequirePendingAutoLeaveExplanation;
use App\Http\Requests\SubmitAutoLeaveExplanationRequest;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\AuditLogService;
use App\Services\Workforce\AutoLeaveAssignmentGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AutoLeaveExplanationController extends Controller
{
    public function __construct(
        private readonly RequirePendingAutoLeaveExplanation $gate,
        private readonly AutoLeaveAssignmentGuard $guard,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $incident = $this->oldestPending($request);

        if ($incident === null) {
            return redirect()->route('dashboard');
        }

        return view('workforce.absence-explanation', [
            'incident' => $incident,
            'categories' => AutoLeaveExplanationCategory::cases(),
        ]);
    }

    public function store(SubmitAutoLeaveExplanationRequest $request): RedirectResponse
    {
        $incident = $this->oldestPending($request);

        if ($incident === null || (int) $incident->id !== (int) $request->validated('incident_id')) {
            return redirect()
                ->route('workforce.absence-explanation')
                ->withErrors(['incident_id' => 'That absence is no longer waiting for an explanation.']);
        }

        $informed = $request->boolean('informed_manager');
        $managerName = $informed ? trim((string) $request->validated('informed_manager_name')) : null;

        $incident->forceFill([
            'explanation_category' => $request->validated('explanation_category'),
            'explanation_text' => trim((string) $request->validated('explanation_text')),
            'informed_manager' => $informed,
            'informed_manager_name' => $managerName !== '' ? $managerName : null,
            'explanation_submitted_at' => now(),
        ])->save();

        $this->auditLogService->log(
            userId: $request->user()->id,
            event: WorkforceAuditEvent::AutoLeaveExplanationSubmitted->value,
            auditable: $incident,
            oldValues: [
                'explanation_submitted_at' => null,
            ],
            newValues: [
                'user_id' => $incident->user_id,
                'work_date' => $incident->work_date?->toDateString(),
                'explanation_category' => $incident->explanation_category,
                'informed_manager' => $incident->informed_manager,
                'informed_manager_name' => $incident->informed_manager_name,
                'explanation_submitted_at' => $incident->explanation_submitted_at?->toIso8601String(),
                'attendance_status' => 'auto_leave',
                'legacy_event' => WorkforceAuditEvent::AutoLeaveExplanationSubmitted->legacyEvent(),
            ],
        );

        return redirect()
            ->route('dashboard')
            ->with('status', 'absence-explanation-submitted');
    }

    private function oldestPending(Request $request): ?WorkforceAutoLeaveIncident
    {
        $user = $request->user();

        if ($user === null || ! $this->gate->gateIsActive()) {
            return null;
        }

        $startsAt = trim((string) config('workforce.auto_leave_explanation.starts_at', ''));

        if ($startsAt === '') {
            return null;
        }

        return WorkforceAutoLeaveIncident::query()
            ->where('user_id', $user->id)
            ->whereNull('reversed_at')
            ->whereNull('explanation_submitted_at')
            ->whereDate('work_date', '<', $this->guard->workDate())
            ->whereDate('work_date', '>=', $startsAt)
            ->orderBy('work_date')
            ->orderBy('id')
            ->first();
    }
}
