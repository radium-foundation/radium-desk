<?php

namespace App\Services\Cases;

use App\Enums\IncidentStatus;
use App\Enums\ServiceCaseClosureSource;
use App\Models\Incident;
use App\Models\User;
use App\Services\AutomationIdentityService;
use App\Services\ServiceCaseStatusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LegacyBacklogCleanupService
{
    public function __construct(
        private readonly AutomationIdentityService $automationIdentity,
        private readonly ServiceCaseAutoCloseProtectionService $protection,
        private readonly ServiceCaseClosureAttributionService $attributions,
        private readonly ServiceCaseStatusService $statusService,
    ) {}

    public function run(bool $apply, int $minAgeDays = 30, ?int $limit = null, ?Carbon $at = null): LegacyBacklogCleanupResult
    {
        $at ??= now();
        $minAgeDays = max(0, $minAgeDays);
        $applyAllowed = $apply && (bool) config('case_auto_close.legacy_cleanup_apply_enabled', false);
        $cutoff = $at->copy()->subSeconds($minAgeDays * 86400);

        $eligible = 0;
        $closed = 0;
        $protected = 0;
        $unreliable = 0;
        $unassignedEligible = 0;
        $belowMinimumAge = 0;
        $lastId = 0;
        $actor = $applyAllowed ? $this->automationIdentity->systemUser() : null;

        while (true) {
            $chunk = Incident::query()
                ->where('status', IncidentStatus::Open)
                ->whereNull('deleted_at')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(100)
                ->get(['id', 'created_at', 'assigned_to_user_id', 'order_id', 'order_record_id', 'status', 'deleted_at']);

            if ($chunk->isEmpty()) {
                break;
            }

            foreach ($chunk as $incident) {
                $lastId = (int) $incident->id;

                if ($incident->created_at === null || $incident->created_at->gt($cutoff)) {
                    $belowMinimumAge++;

                    continue;
                }

                if ($applyAllowed && $limit !== null && $closed >= $limit) {
                    break 2;
                }

                if (! $applyAllowed) {
                    $decision = $this->protection->evaluate($incident, lock: false);

                    if (! $decision->reliable) {
                        $unreliable++;
                        $this->logSkip($incident->id, $decision->diagnostic ?? 'unreliable');

                        continue;
                    }

                    if (! $decision->allowsClose()) {
                        $protected++;

                        continue;
                    }

                    if ($limit !== null && $eligible >= $limit) {
                        continue;
                    }

                    $eligible++;

                    if ($incident->assigned_to_user_id === null) {
                        $unassignedEligible++;
                    }

                    continue;
                }

                $outcome = $this->closeOne((int) $incident->id, $cutoff, $actor);

                match ($outcome) {
                    'closed', 'closed_unassigned' => $this->countClose($eligible, $closed, $unassignedEligible, $outcome),
                    'protected' => $protected++,
                    'below_age' => $belowMinimumAge++,
                    'unreliable' => $unreliable++,
                    default => null,
                };
            }
        }

        return new LegacyBacklogCleanupResult(
            dryRun: ! $applyAllowed,
            applyBlockedByFlag: $apply && ! $applyAllowed,
            minAgeDays: $minAgeDays,
            eligible: $eligible,
            closed: $closed,
            protected: $protected,
            unreliable: $unreliable,
            unassignedEligible: $unassignedEligible,
            belowMinimumAge: $belowMinimumAge,
        );
    }

    private function countClose(int &$eligible, int &$closed, int &$unassignedEligible, string $outcome): void
    {
        $eligible++;
        $closed++;

        if ($outcome === 'closed_unassigned') {
            $unassignedEligible++;
        }
    }

    private function closeOne(int $incidentId, Carbon $cutoff, ?User $actor): string
    {
        if ($actor === null) {
            return 'unreliable';
        }

        try {
            return DB::transaction(function () use ($incidentId, $cutoff, $actor): string {
                $incident = Incident::query()->whereKey($incidentId)->lockForUpdate()->first();

                if ($incident === null || $incident->status !== IncidentStatus::Open || $incident->deleted_at !== null) {
                    return 'not_open';
                }

                if ($incident->created_at === null || $incident->created_at->gt($cutoff)) {
                    return 'below_age';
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

                $unassigned = $incident->assigned_to_user_id === null;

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
                    source: ServiceCaseClosureSource::LegacyBacklogCleanup,
                    ruleCode: null,
                    closedAt: $closed->updated_at,
                );

                return $unassigned ? 'closed_unassigned' : 'closed';
            });
        } catch (Throwable $exception) {
            Log::warning('legacy_backlog_cleanup.close_failed', [
                'incident_id' => $incidentId,
                'diagnostic' => $exception::class,
            ]);

            return 'unreliable';
        }
    }

    /**
     * @param  list<string>  $blockers
     */
    private function logSkip(int $incidentId, string $reason, array $blockers = []): void
    {
        Log::info('legacy_backlog_cleanup.skipped', [
            'incident_id' => $incidentId,
            'reason' => $reason,
            'blockers' => $blockers,
        ]);
    }
}
