<?php

namespace App\Services\Cases;

use App\Enums\IncidentStatus;
use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\ServiceCaseClosureActorClass;
use App\Enums\ServiceCaseClosureSource;
use App\Models\Incident;
use App\Models\ServiceCaseCloseOutcome;
use App\Models\ServiceCaseClosureAttribution;
use App\Models\User;
use App\Services\AutomationIdentityService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ServiceCaseClosureAttributionService
{
    public function __construct(
        private readonly AutomationIdentityService $automationIdentity,
    ) {}

    public function record(
        Incident $incident,
        User $actor,
        ServiceCaseClosureSource $source,
        ?ServiceCaseAutoCloseRule $ruleCode = null,
        ?ServiceCaseCloseOutcome $outcome = null,
        ?Carbon $closedAt = null,
    ): ServiceCaseClosureAttribution {
        return DB::transaction(function () use ($incident, $actor, $source, $ruleCode, $outcome, $closedAt): ServiceCaseClosureAttribution {
            $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== IncidentStatus::Closed) {
                throw new RuntimeException('Closure attribution can only be recorded for a closed service case.');
            }

            $closedAt ??= $locked->updated_at ?? now();

            $existing = ServiceCaseClosureAttribution::query()
                ->where('incident_id', $locked->id)
                ->where('closed_at', $closedAt)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            return ServiceCaseClosureAttribution::query()->create([
                'incident_id' => $locked->id,
                'closed_at' => $closedAt,
                'actor_user_id' => $actor->id,
                'actor_class' => $this->actorClassFor($actor),
                'source' => $source,
                'rule_code' => $ruleCode,
                'missed_by_user_id' => $locked->assigned_to_user_id,
                'close_outcome_id' => $outcome?->id,
            ]);
        });
    }

    public function actorClassFor(User $actor): ServiceCaseClosureActorClass
    {
        if ($this->automationIdentity->isAutomationActor($actor)) {
            return ServiceCaseClosureActorClass::System;
        }

        if ($actor->hasAnyRole([
            RolePermissionSeeder::ROLE_SUPERADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ])) {
            return ServiceCaseClosureActorClass::Admin;
        }

        return ServiceCaseClosureActorClass::Agent;
    }
}
