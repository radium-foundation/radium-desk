<?php

namespace App\Services\Workforce;

use App\Data\Workforce\AutoLeaveRedistributionResult;
use App\Enums\AssignmentOrigin;
use App\Enums\IncidentStatus;
use App\Enums\SupportAppointmentStatus;
use App\Models\Incident;
use App\Models\SupportAppointment;
use App\Models\User;
use App\Services\Assignment\ReadyQueueAdminAssignmentService;
use App\Services\AutomationIdentityService;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\Operations\WorkforceAuthorityService;
use App\Services\ServiceCaseAssignmentService;
use Illuminate\Support\Carbon;

/**
 * Moves only today's actionable work off an agent who was just marked Auto Leave.
 * Waiting Customer, Business Hold, and closed work stay put. Nothing is unassigned.
 */
final class AutoLeaveCaseRedistributionService
{
    public const REASON = 'auto_leave_reassignment';

    public function __construct(
        private readonly ServiceCaseAssignmentService $assignments,
        private readonly ReadyQueueAdminAssignmentService $readyQueueAdmins,
        private readonly WorkforceAuthorityService $workforceAuthority,
        private readonly AutoLeaveAssignmentGuard $guard,
        private readonly OperationsQueueClassifier $queues,
        private readonly AutomationIdentityService $automationIdentity,
    ) {}

    public function redistribute(int $userId, ?Carbon $at = null): AutoLeaveRedistributionResult
    {
        if (! (bool) config('workforce.auto_leave_reassign.enabled', false)) {
            return AutoLeaveRedistributionResult::disabled();
        }

        $absent = User::query()->find($userId);

        if ($absent === null) {
            return new AutoLeaveRedistributionResult(enabled: true, reassigned: 0, leftInPlace: 0);
        }

        $at ??= now();
        $today = $this->guard->workDate($at);
        $reassigned = 0;
        $leftInPlace = 0;

        $incidents = Incident::query()
            ->where('assigned_to_user_id', $absent->id)
            ->whereNotIn('status', [IncidentStatus::Closed->value, IncidentStatus::Resolved->value])
            ->with(['order', 'assignee', 'activeWaitingState', 'activeBusinessHold', 'supportAppointments'])
            ->orderBy('id')
            ->get();

        foreach ($incidents as $incident) {
            if (! $this->shouldReassign($incident, $today)) {
                $leftInPlace++;

                continue;
            }

            $assignee = $this->nextAssignee($incident, $absent, $at);

            if ($assignee === null) {
                $leftInPlace++;

                continue;
            }

            $this->assignments->assignWithAuditContext(
                incident: $incident,
                assignee: $assignee,
                actor: $this->automationIdentity->systemUser(),
                auditContext: [
                    'reason' => self::REASON,
                    'timeline_summary' => self::timelineSummary((string) $absent->name, (string) $assignee->name),
                    'previous_assigned_to_user_id' => $absent->id,
                    'auto_leave_reassignment' => true,
                ],
                event: 'service_case.reassigned',
                assignmentOrigin: AssignmentOrigin::Support,
            );

            $reassigned++;
        }

        return new AutoLeaveRedistributionResult(
            enabled: true,
            reassigned: $reassigned,
            leftInPlace: $leftInPlace,
        );
    }

    public static function timelineSummary(string $absentName, string $newName): string
    {
        return 'System · Auto-reassigned from '.$absentName.' (Auto Leave) -> '.$newName;
    }

    private function shouldReassign(Incident $incident, string $today): bool
    {
        if (in_array($incident->status, [IncidentStatus::Closed, IncidentStatus::Resolved], true)) {
            return false;
        }

        if ($this->queues->isBusinessHold($incident) || $this->queues->isWaitingCustomer($incident)) {
            return false;
        }

        if ($this->hasAppointmentOn($incident, $today)) {
            return true;
        }

        return $this->queues->isActionRequired($incident);
    }

    private function hasAppointmentOn(Incident $incident, string $today): bool
    {
        $appointments = $incident->relationLoaded('supportAppointments')
            ? $incident->supportAppointments
            : $incident->supportAppointments()->get();

        return $appointments->contains(function (SupportAppointment $appointment) use ($today): bool {
            return $appointment->status === SupportAppointmentStatus::Scheduled
                && $appointment->preferred_date !== null
                && $appointment->preferred_date->toDateString() === $today;
        });
    }

    private function nextAssignee(Incident $incident, User $absent, Carbon $at): ?User
    {
        $assignee = $this->assignments->isSupportAgent($absent)
            ? $this->assignments->resolveSupportAgentViaRoundRobin($at, $incident->order)
            : $this->nextLoggedInReadyAdmin($absent, $at);

        if ($assignee === null || (int) $assignee->id === (int) $absent->id) {
            return null;
        }

        if ($this->guard->blocks($assignee, $at) || ! $assignee->is_active || $assignee->trashed()) {
            return null;
        }

        return $assignee;
    }

    private function nextLoggedInReadyAdmin(User $absent, Carbon $at): ?User
    {
        foreach ($this->assignments->assigneeCandidateUserIds($at) as $userId) {
            if ((int) $userId === (int) $absent->id) {
                continue;
            }

            $candidate = User::query()->find((int) $userId);

            if ($candidate === null || ! $this->readyQueueAdmins->isEligibleReadyQueueAdmin($candidate, $at)) {
                continue;
            }

            if (! $this->workforceAuthority->isPresent($candidate, $at)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }
}
