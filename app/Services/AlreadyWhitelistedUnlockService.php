<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\Operations\OperationsRoleService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class AlreadyWhitelistedUnlockService
{
    public const AW_UNLOCKED_FOR_RD_EVENT = 'service_case.aw_unlocked_for_rd';

    public const TRIGGER_EXPLICIT = 'explicit_unlock';

    public const TRIGGER_ASSIGNED_TO_RD_ADMIN = 'assigned_to_rd_admin';

    /** @var array<int, bool> */
    private array $unlockMemo = [];

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly OperationsRoleService $operationsRoleService,
        private readonly DashboardSnapshotStore $dashboardSnapshotStore,
    ) {}

    /**
     * RD reference-entry operators: Admin, Operations Admin (Shipra), Super Admin.
     * Support-queue roles such as agent / support specialist are excluded.
     */
    public function isRdReferenceOperator(?User $user): bool
    {
        return $user !== null && $this->operationsRoleService->usesAdminQueues($user);
    }

    public function canActorUnlock(?User $actor): bool
    {
        return $this->isRdReferenceOperator($actor);
    }

    public function isUnlockedForFreshRd(Incident $incident): bool
    {
        $incidentId = (int) $incident->id;

        if ($incidentId > 0 && array_key_exists($incidentId, $this->unlockMemo)) {
            return $this->unlockMemo[$incidentId];
        }

        $incident->loadMissing('order');

        $unlocked = $this->computeUnlocked($incident);

        if ($incidentId > 0) {
            $this->unlockMemo[$incidentId] = $unlocked;
        }

        return $unlocked;
    }

    public function isOrderUnlockedForFreshRd(Order $order, ?Incident $incident = null): bool
    {
        if (! $order->isAlreadyWhitelistedRef()) {
            return false;
        }

        if ($incident !== null) {
            return $this->isUnlockedForFreshRd($incident);
        }

        $openIncident = Incident::query()
            ->where('order_id', $order->id)
            ->whereIn('status', IncidentStatus::operationallyActive())
            ->orderByDesc('id')
            ->first();

        return $openIncident !== null && $this->isUnlockedForFreshRd($openIncident);
    }

    public function canAssignFreshServiceReference(Order $order, ?Incident $incident = null): bool
    {
        if (! $order->isTransactionLocked()) {
            return true;
        }

        return $this->isOrderUnlockedForFreshRd($order, $incident);
    }

    public function appearsCompleted(Order $order, ?Incident $incident = null): bool
    {
        if (! $order->isTransactionLocked()) {
            return false;
        }

        if ($incident !== null) {
            return ! $this->isUnlockedForFreshRd($incident);
        }

        return ! $this->isOrderUnlockedForFreshRd($order);
    }

    public function canUnlock(Incident $incident, ?User $actor): bool
    {
        if (! $this->canActorUnlock($actor)) {
            return false;
        }

        $incident->loadMissing('order');

        if (! $incident->isActive() || $incident->order === null) {
            return false;
        }

        if (! $incident->order->isAlreadyWhitelistedRef()) {
            return false;
        }

        return ! $this->isUnlockedForFreshRd($incident);
    }

    public function unlock(Incident $incident, User $actor, string $trigger = self::TRIGGER_EXPLICIT): void
    {
        if (! $this->canActorUnlock($actor) && $trigger === self::TRIGGER_EXPLICIT) {
            throw ValidationException::withMessages([
                'incident' => 'Only Admin / RD operators can unlock an Already Whitelisted order for fresh RD.',
            ]);
        }

        $incident = $incident->fresh(['order']) ?? $incident;
        $incident->loadMissing('order');

        if (! $incident->isActive()) {
            throw ValidationException::withMessages([
                'incident' => 'Only an open service case can be unlocked for fresh RD.',
            ]);
        }

        $order = $incident->order;

        if ($order === null || ! $order->isAlreadyWhitelistedRef()) {
            throw ValidationException::withMessages([
                'incident' => 'This order does not have an Already Whitelisted (AW-*) reference.',
            ]);
        }

        if ($this->isUnlockedForFreshRd($incident)) {
            return;
        }

        $priorTransactionId = trim((string) $order->transaction_id);

        $this->auditLogService->log(
            userId: $actor->id,
            event: self::AW_UNLOCKED_FOR_RD_EVENT,
            auditable: $incident,
            oldValues: [
                'transaction_id' => $priorTransactionId,
            ],
            newValues: [
                'prior_transaction_id' => $priorTransactionId,
                'actor_id' => $actor->id,
                'incident_id' => $incident->id,
                'order_id' => $order->id,
                'trigger' => $trigger,
            ],
        );

        $this->forgetIncident((int) $incident->id);
        $this->dashboardSnapshotStore->forget();
    }

    public function maybeUnlockAfterAssignment(Incident $incident, User $assignee, User $actor): void
    {
        if (! $this->isRdReferenceOperator($assignee)) {
            return;
        }

        $incident->loadMissing('order');

        if (! $incident->isActive() || $incident->order === null || ! $incident->order->isAlreadyWhitelistedRef()) {
            return;
        }

        if ($this->isUnlockedForFreshRd($incident)) {
            return;
        }

        $this->unlock($incident, $actor, self::TRIGGER_ASSIGNED_TO_RD_ADMIN);
    }

    /**
     * @param  iterable<int, Incident>  $incidents
     */
    public function prefetch(iterable $incidents): void
    {
        /** @var array<int, Incident> $candidates */
        $candidates = [];

        foreach ($incidents as $incident) {
            $incidentId = (int) $incident->id;

            if ($incidentId <= 0 || array_key_exists($incidentId, $this->unlockMemo)) {
                continue;
            }

            $incident->loadMissing('order');

            if (! $incident->isActive() || $incident->order === null || ! $incident->order->isAlreadyWhitelistedRef()) {
                $this->unlockMemo[$incidentId] = false;

                continue;
            }

            $candidates[$incidentId] = $incident;
        }

        if ($candidates === []) {
            return;
        }

        $morphClass = reset($candidates)->getMorphClass();

        $unlockRows = AuditLog::query()
            ->select(['auditable_id', 'created_at'])
            ->where('auditable_type', $morphClass)
            ->whereIn('auditable_id', array_keys($candidates))
            ->where('event', self::AW_UNLOCKED_FOR_RD_EVENT)
            ->orderBy('id')
            ->get();

        /** @var array<int, Carbon|null> $latestUnlockAt */
        $latestUnlockAt = [];

        foreach ($unlockRows as $row) {
            $latestUnlockAt[(int) $row->auditable_id] = $row->created_at;
        }

        foreach ($candidates as $incidentId => $incident) {
            $this->unlockMemo[$incidentId] = $this->unlockTimestampIsCurrent(
                $incident,
                $latestUnlockAt[$incidentId] ?? null,
            );
        }
    }

    public function forgetIncident(int $incidentId): void
    {
        unset($this->unlockMemo[$incidentId]);
    }

    public function forget(): void
    {
        $this->unlockMemo = [];
    }

    private function computeUnlocked(Incident $incident): bool
    {
        if (! $incident->isActive() || $incident->order === null || ! $incident->order->isAlreadyWhitelistedRef()) {
            return false;
        }

        $unlockAt = AuditLog::query()
            ->where('auditable_type', $incident->getMorphClass())
            ->where('auditable_id', $incident->id)
            ->where('event', self::AW_UNLOCKED_FOR_RD_EVENT)
            ->orderByDesc('id')
            ->value('created_at');

        return $this->unlockTimestampIsCurrent(
            $incident,
            $unlockAt !== null ? Carbon::parse($unlockAt) : null,
        );
    }

    private function unlockTimestampIsCurrent(Incident $incident, mixed $unlockAt): bool
    {
        if ($unlockAt === null) {
            return false;
        }

        $unlockAt = $unlockAt instanceof Carbon ? $unlockAt : Carbon::parse((string) $unlockAt);
        $assignedAt = $this->awAssignedAt($incident->order);

        if ($assignedAt === null) {
            return true;
        }

        return $unlockAt->greaterThanOrEqualTo($assignedAt);
    }

    private function awAssignedAt(?Order $order): ?Carbon
    {
        if ($order === null) {
            return null;
        }

        if ($order->completed_at !== null) {
            return $order->completed_at;
        }

        if (! array_key_exists('completed_at', $order->getAttributes()) && $order->exists) {
            $completedAt = Order::query()->whereKey($order->id)->value('completed_at');

            return $completedAt !== null ? Carbon::parse($completedAt) : null;
        }

        return null;
    }
}
