<?php

namespace App\Services\Operations;

use App\Enums\IncidentStatus;
use App\Enums\OperationQueue;
use App\Enums\ServiceCaseAutomationStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\AlreadyWhitelistedUnlockService;
use App\Services\ServiceCaseAssignmentEligibilityService;
use App\Services\ServiceCaseAutomationStatusService;

class OperationsQueueClassifier
{
    private bool $rememberClassifications = false;

    /** @var array<int, OperationQueue> */
    private array $classificationMemo = [];

    private int $classificationComputeCount = 0;

    public function __construct(
        private readonly ServiceCaseAutomationStatusService $automationStatusService,
    ) {}

    /**
     * Enable request-scoped memoization of classify() results.
     *
     * Used by the dashboard snapshot path so each incident is classified once
     * while filter/queue counts scan the same collection repeatedly.
     * Disabled by default so workflow code that mutates incidents mid-request
     * continues to see fresh classifications.
     */
    public function rememberClassifications(bool $enabled = true): self
    {
        $this->rememberClassifications = $enabled;

        if (! $enabled) {
            $this->classificationMemo = [];
        }

        return $this;
    }

    public function forgetClassifications(): void
    {
        $this->classificationMemo = [];
        $this->classificationComputeCount = 0;
    }

    public function classificationComputeCount(): int
    {
        return $this->classificationComputeCount;
    }

    public function classify(Incident $incident): OperationQueue
    {
        $incidentId = $incident->id;

        if ($this->rememberClassifications && $incidentId !== null && array_key_exists($incidentId, $this->classificationMemo)) {
            return $this->classificationMemo[$incidentId];
        }

        $this->classificationComputeCount++;
        $queue = $this->computeClassification($incident);

        if ($this->rememberClassifications && $incidentId !== null) {
            $this->classificationMemo[$incidentId] = $queue;
        }

        return $queue;
    }

    private function computeClassification(Incident $incident): OperationQueue
    {
        if ($this->isCompleted($incident)) {
            return OperationQueue::Completed;
        }

        if ($this->isHardware($incident)) {
            return OperationQueue::Hardware;
        }

        if ($this->isBusinessHold($incident)) {
            return OperationQueue::BusinessHold;
        }

        if ($this->isWaitingCustomer($incident)) {
            return OperationQueue::WaitingCustomer;
        }

        if ($this->isScheduled($incident)) {
            return OperationQueue::Scheduled;
        }

        if ($this->isReadyForReferenceEntry($incident)) {
            return OperationQueue::ActionRequired;
        }

        if ($this->isAttention($incident)) {
            return OperationQueue::Attention;
        }

        if ($this->isPendingReview($incident)) {
            return OperationQueue::PendingReview;
        }

        return OperationQueue::PendingReview;
    }

    public function matchesQueue(Incident $incident, OperationQueue|string $queue, ?User $scopeUser = null): bool
    {
        $queueValue = $queue instanceof OperationQueue ? $queue->value : $queue;

        if ($queueValue === OperationQueue::MyWork->value) {
            return $this->matchesMyWork($incident, $scopeUser);
        }

        if ($scopeUser !== null && $queueValue === OperationQueue::Completed->value) {
            return $this->classify($incident)->value === $queueValue
                && $incident->assigned_to_user_id === $scopeUser->id;
        }

        if ($scopeUser !== null && $queueValue === OperationQueue::WaitingCustomer->value) {
            return $this->classify($incident)->value === $queueValue
                && $this->isAssignedWaitingCustomer($incident, $scopeUser);
        }

        // Primary queue only. Ready-for-Service-Reference overlay membership is owned by
        // DashboardSnapshot worklist building, not by the classifier.
        return $this->classify($incident)->value === $queueValue;
    }

    public function matchesMyWork(Incident $incident, ?User $scopeUser): bool
    {
        if ($scopeUser === null || $incident->assigned_to_user_id !== $scopeUser->id) {
            return false;
        }

        if ($this->isCompleted($incident)) {
            return false;
        }

        if ($this->hasTodaysScheduledAppointment($incident)) {
            return true;
        }

        $queue = $this->classify($incident);

        if ($queue === OperationQueue::WaitingCustomer) {
            return true;
        }

        if ($queue === OperationQueue::Hardware) {
            return true;
        }

        return in_array($queue, [
            OperationQueue::ActionRequired,
            OperationQueue::Scheduled,
            OperationQueue::Attention,
            OperationQueue::BusinessHold,
        ], true)
            || $this->matchesAssignedInProgressWork($incident, $scopeUser);
    }

    private function matchesAssignedInProgressWork(Incident $incident, ?User $scopeUser): bool
    {
        if ($scopeUser === null || $incident->assigned_to_user_id !== $scopeUser->id) {
            return false;
        }

        if ($this->isCompleted($incident) || $this->isHardware($incident) || ! $incident->isPendingAdmin()) {
            return false;
        }

        $order = $incident->order;

        if ($order === null) {
            return true;
        }

        return ! $this->assignmentEligibility()->isReadyForReferenceEntry($order, $incident);
    }

    public function isReadyForReferenceEntry(Incident $incident): bool
    {
        $order = $incident->order;

        if ($order === null) {
            return false;
        }

        return $this->assignmentEligibility()->isReadyForReferenceEntry($order, $incident);
    }

    public function shouldMirrorInAdminReadyQueue(Incident $incident, OperationQueue $primaryQueue): bool
    {
        if ($this->isWaitingCustomer($incident) || $this->isHardware($incident)) {
            return false;
        }

        if ($primaryQueue === OperationQueue::ActionRequired) {
            return false;
        }

        // Scheduled cases stay primary in Scheduled, but Ready-eligible work must
        // still appear in the Admin Ready overlay (dual membership).
        if ($primaryQueue === OperationQueue::Scheduled) {
            return $this->isReadyForReferenceEntry($incident);
        }

        if (in_array($primaryQueue, [
            OperationQueue::WaitingCustomer,
            OperationQueue::Hardware,
            OperationQueue::Completed,
            OperationQueue::BusinessHold,
        ], true)) {
            return false;
        }

        return $this->isReadyForReferenceEntry($incident);
    }

    private function assignmentEligibility(): ServiceCaseAssignmentEligibilityService
    {
        return app(ServiceCaseAssignmentEligibilityService::class);
    }

    public function isWaitingFollowUpDue(Incident $incident): bool
    {
        if (! $this->isWaitingCustomer($incident)) {
            return false;
        }

        $waitingState = $incident->relationLoaded('activeWaitingState')
            ? $incident->activeWaitingState
            : $incident->activeWaitingState()->first();

        if ($waitingState === null || ! $waitingState->isActive()) {
            return false;
        }

        return $waitingState->next_action_at !== null
            && $waitingState->next_action_at->lessThanOrEqualTo(now());
    }

    public function isAssignedWaitingCustomer(Incident $incident, ?User $scopeUser = null): bool
    {
        if (! $this->isWaitingCustomer($incident)) {
            return false;
        }

        if ($scopeUser === null) {
            return true;
        }

        return $incident->assigned_to_user_id === $scopeUser->id;
    }

    public function hasTodaysScheduledAppointment(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        $appointments = $incident->relationLoaded('supportAppointments')
            ? $incident->supportAppointments
            : $incident->supportAppointments()->get();

        if ($appointments->isEmpty()) {
            return false;
        }

        $today = now()->startOfDay();

        return $appointments->contains(
            fn ($appointment): bool => $appointment->isScheduled()
                && $appointment->preferred_date !== null
                && $appointment->preferred_date->isSameDay($today),
        );
    }

    public function isCompleted(Incident $incident): bool
    {
        if (! $incident->isActive()) {
            return true;
        }

        if ($incident->order === null || ! $incident->order->isTransactionLocked()) {
            return false;
        }

        return ! app(AlreadyWhitelistedUnlockService::class)->isUnlockedForFreshRd($incident);
    }

    public function isHardware(Incident $incident): bool
    {
        return Order::isHardwareOrderId($incident->order?->order_id);
    }

    public function isBusinessHold(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        $hold = $incident->relationLoaded('activeBusinessHold')
            ? $incident->activeBusinessHold
            : $incident->activeBusinessHold()->first();

        return $hold !== null && $hold->isActive();
    }

    public function isWaitingCustomer(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        $waitingState = $incident->relationLoaded('activeWaitingState')
            ? $incident->activeWaitingState
            : $incident->activeWaitingState()->first();

        if ($waitingState !== null && $waitingState->isActive()) {
            return true;
        }

        if ($incident->order === null) {
            return false;
        }

        if ($incident->hasActiveSupportAppointment()) {
            return false;
        }

        // Do not treat identity-resolved orders as waiting-customer when automation
        // status was memoized before serial/model correction in the same request.
        if (! $this->assignmentEligibility()->isWaitingForCustomerSerial($incident->order)) {
            return false;
        }

        return $this->automationStatusService->statusFor($incident) === ServiceCaseAutomationStatus::WaitingForCustomerSerial;
    }

    public function isScheduled(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        $appointments = $incident->relationLoaded('supportAppointments')
            ? $incident->supportAppointments
            : $incident->supportAppointments()->get();

        if ($appointments->isEmpty()) {
            return false;
        }

        $today = now()->startOfDay();

        return $appointments->contains(
            fn ($appointment): bool => $appointment->isScheduled()
                && $appointment->preferred_date !== null
                && $appointment->preferred_date->greaterThanOrEqualTo($today),
        );
    }

    /**
     * Exceptions / blocked work only.
     *
     * SLA Warning/Overdue is a priority overlay and must not move cases out of
     * their workflow queue (e.g. Ready Queue).
     */
    public function isAttention(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        if ($this->isWaitingCustomer($incident)) {
            return false;
        }

        $automationStatus = $this->automationStatusService->statusFor($incident);

        if ($incident->assigned_to_user_id === null) {
            if (in_array($automationStatus, [
                ServiceCaseAutomationStatus::ValidationFailed,
                ServiceCaseAutomationStatus::AutomationPending,
            ], true)) {
                return true;
            }

            if ($incident->high_priority) {
                return true;
            }
        }

        if ($automationStatus === ServiceCaseAutomationStatus::ValidationFailed) {
            return true;
        }

        return false;
    }

    public function isActionRequired(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        if ($this->isHardware($incident)
            || $this->isWaitingCustomer($incident)
            || $this->isScheduled($incident)
            || $this->isAttention($incident)) {
            return false;
        }

        if ($incident->assigned_to_user_id !== null) {
            return true;
        }

        if (in_array($incident->status, [
            IncidentStatus::AwaitingProductDetails,
            IncidentStatus::InProgress,
        ], true)) {
            return true;
        }

        return ! $this->isStaleBacklog($incident);
    }

    public function isPendingReview(Incident $incident): bool
    {
        if (! $incident->isPendingAdmin()) {
            return false;
        }

        if ($this->isHardware($incident)
            || $this->isWaitingCustomer($incident)
            || $this->isScheduled($incident)
            || $this->isAttention($incident)
            || $this->isReadyForReferenceEntry($incident)) {
            return false;
        }

        return $this->isStaleBacklog($incident);
    }

    public function isStaleBacklog(Incident $incident): bool
    {
        if ($incident->assigned_to_user_id !== null || $incident->created_at === null) {
            return false;
        }

        $thresholdHours = max(1, (int) config('operations.backlog_stale_hours', 72));

        return $incident->created_at->lte(now()->subHours($thresholdHours));
    }
}
