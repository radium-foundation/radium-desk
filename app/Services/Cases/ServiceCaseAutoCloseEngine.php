<?php

namespace App\Services\Cases;

use App\Enums\IncidentStatus;
use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\ServiceCaseClosureSource;
use App\Enums\SupportAppointmentStatus;
use App\Models\Incident;
use App\Models\SupportAppointment;
use App\Models\User;
use App\Services\AutomationIdentityService;
use App\Services\ServiceCaseStatusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ServiceCaseAutoCloseEngine
{
    public function __construct(
        private readonly AutomationIdentityService $automationIdentity,
        private readonly ServiceCaseAutoCloseEligibility $eligibility,
        private readonly ServiceCaseAutoCloseProtectionService $protection,
        private readonly ServiceCaseMeaningfulActivityClock $activityClock,
        private readonly ServiceCaseClosureAttributionService $attributions,
        private readonly ServiceCaseStatusService $statusService,
    ) {}

    public function run(?Carbon $at = null, ?int $limit = null): ServiceCaseAutoCloseRunReport
    {
        if (! (bool) config('case_auto_close.engine_enabled', false)) {
            return ServiceCaseAutoCloseRunReport::disabled();
        }

        $at ??= now();
        $closeLimit = max(1, $limit ?? (int) config('case_auto_close.batch_limit', 100));
        $examineLimit = max($closeLimit, (int) config('case_auto_close.examine_limit', 500));

        $examined = 0;
        $closedOverdue = 0;
        $closedIdle = 0;
        $protected = 0;
        $unreliable = 0;
        $notEligible = 0;
        $skippedNotOpen = 0;
        $lastId = 0;
        $actor = $this->automationIdentity->systemUser();

        while ($examined < $examineLimit && ($closedOverdue + $closedIdle) < $closeLimit) {
            $chunk = Incident::query()
                ->where('status', IncidentStatus::Open)
                ->whereNull('deleted_at')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(min(100, $examineLimit - $examined))
                ->get(['id', 'created_at', 'assigned_to_user_id', 'order_id', 'order_record_id', 'status', 'deleted_at']);

            if ($chunk->isEmpty()) {
                break;
            }

            $ids = $chunk->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            try {
                $activity = $this->activityClock->latestFor($ids);
                $appointments = $this->scheduledAppointments($ids);
            } catch (Throwable $exception) {
                Log::warning('case_auto_close.chunk_unreliable', [
                    'diagnostic' => $exception::class,
                    'incident_ids' => $ids,
                ]);
                $unreliable += count($ids);
                $examined += count($ids);
                $lastId = (int) $chunk->last()->id;

                continue;
            }

            foreach ($chunk as $incident) {
                $examined++;
                $lastId = (int) $incident->id;

                if ($incident->created_at === null && ($activity[$incident->id] ?? null) === null) {
                    $unreliable++;
                    $this->logSkip($incident->id, 'missing_activity_anchor');

                    continue;
                }

                $rule = $this->eligibility->matchingRule(
                    $incident,
                    $at,
                    $activity[$incident->id] ?? null,
                    $appointments[$incident->id] ?? null,
                );

                if ($rule === null) {
                    $notEligible++;

                    continue;
                }

                $outcome = $this->closeOne($incident->id, $at, $actor);

                match ($outcome) {
                    'overdue' => $closedOverdue++,
                    'idle' => $closedIdle++,
                    'protected' => $protected++,
                    'unreliable' => $unreliable++,
                    'not_open' => $skippedNotOpen++,
                    default => $notEligible++,
                };

                if (($closedOverdue + $closedIdle) >= $closeLimit || $examined >= $examineLimit) {
                    break;
                }
            }
        }

        return new ServiceCaseAutoCloseRunReport(
            enabled: true,
            examined: $examined,
            closedOverdue: $closedOverdue,
            closedIdle: $closedIdle,
            protected: $protected,
            unreliable: $unreliable,
            notEligible: $notEligible,
            skippedNotOpen: $skippedNotOpen,
        );
    }

    private function closeOne(int $incidentId, Carbon $at, User $actor): string
    {
        try {
            return DB::transaction(function () use ($incidentId, $at, $actor): string {
                $incident = Incident::query()->whereKey($incidentId)->lockForUpdate()->first();

                if ($incident === null || $incident->status !== IncidentStatus::Open || $incident->deleted_at !== null) {
                    return 'not_open';
                }

                $decision = $this->protection->evaluate($incident, lock: true);

                if (! $decision->reliable) {
                    $this->logSkip($incidentId, $decision->diagnostic ?? 'unreliable');

                    return 'unreliable';
                }

                if (! $decision->allowsClose()) {
                    $this->logSkip($incidentId, 'protected', $decision->blockers);

                    return 'protected';
                }

                $appointment = SupportAppointment::query()
                    ->where('incident_id', $incident->id)
                    ->where('status', SupportAppointmentStatus::Scheduled)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                $activity = $this->activityClock->latestForIncident($incident);

                if ($activity === null && $incident->created_at === null) {
                    $this->logSkip($incidentId, 'missing_activity_anchor');

                    return 'unreliable';
                }

                $rule = $this->eligibility->matchingRule($incident, $at, $activity, $appointment);

                if ($rule === null) {
                    return 'not_eligible';
                }

                $closed = $this->statusService->updateStatus(
                    incident: $incident,
                    status: IncidentStatus::Closed,
                    actor: $actor,
                    broadcast: false,
                    issueStatutoryInvoice: false,
                );

                $this->attributions->record(
                    incident: $closed,
                    actor: $actor,
                    source: ServiceCaseClosureSource::AutoClosedAgentMiss,
                    ruleCode: $rule,
                    closedAt: $closed->updated_at,
                );

                return $rule === ServiceCaseAutoCloseRule::OverdueAppointment3d ? 'overdue' : 'idle';
            });
        } catch (Throwable $exception) {
            Log::warning('case_auto_close.close_failed', [
                'incident_id' => $incidentId,
                'diagnostic' => $exception::class,
            ]);

            return 'unreliable';
        }
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array<int, SupportAppointment>
     */
    private function scheduledAppointments(array $incidentIds): array
    {
        return SupportAppointment::query()
            ->whereIn('incident_id', $incidentIds)
            ->where('status', SupportAppointmentStatus::Scheduled)
            ->orderBy('id')
            ->get()
            ->keyBy('incident_id')
            ->all();
    }

    /**
     * @param  list<string>  $blockers
     */
    private function logSkip(int $incidentId, string $reason, array $blockers = []): void
    {
        Log::info('case_auto_close.skipped', [
            'incident_id' => $incidentId,
            'reason' => $reason,
            'blockers' => $blockers,
        ]);
    }
}
