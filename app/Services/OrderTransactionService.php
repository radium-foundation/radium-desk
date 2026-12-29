<?php

namespace App\Services;

use App\Enums\CommercialAction;
use App\Enums\IncidentStatus;
use App\Enums\StatutoryInvoice\ServiceStatutoryInvoiceMintTrigger;
use App\Jobs\ProcessAssignReferenceBatchFollowUpJob;
use App\Jobs\SendServiceReferenceDriverGuideJob;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Services\AssignReference\AssignReferenceBatchFollowUpOutboxWriter;
use App\Services\Automation\AutomationOperationsSnapshotInvalidator;
use App\Services\Commercial\CommercialStateResolver;
use App\Services\Dashboard\DashboardSnapshotStore;
use App\Services\DashboardOemHandoff\ServiceReferenceOemSubscriptionExpiryPersistenceService;
use App\Services\Operations\TeamMemberActivityService;
use App\Services\SerialValidation\SerialPlaceholderService;
use App\Services\StatutoryInvoice\ServiceStatutoryInvoiceIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class OrderTransactionService
{
    public const DASHBOARD_REFRESH_WARNING = 'Reference numbers assigned successfully. Dashboard refresh failed. Please refresh the page.';

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ServiceCaseStatusService $serviceCaseStatusService,
        private readonly DashboardService $dashboardService,
        private readonly DashboardBroadcastService $dashboardBroadcastService,
        private readonly CustomerVerificationService $customerVerificationService,
        private readonly CommercialStateResolver $commercialStateResolver,
        private readonly AssignReferenceBatchCoalescer $batchCoalescer,
        private readonly DashboardSnapshotStore $dashboardSnapshotStore,
        private readonly AutomationOperationsSnapshotInvalidator $automationSnapshotInvalidator,
        private readonly SettingService $settingService,
        private readonly SerialPlaceholderService $serialPlaceholderService,
        private readonly ServiceReferenceOemSubscriptionExpiryPersistenceService $oemSubscriptionExpiryPersistence,
        private readonly AssignReferenceBatchFollowUpOutboxWriter $batchFollowUpOutboxWriter,
    ) {}

    public function assignTransactionId(
        Order $order,
        string $transactionId,
        User $actor,
        bool $broadcast = true,
    ): Order {
        $unlockService = app(AlreadyWhitelistedUnlockService::class);
        $replacingAwRef = false;

        if ($order->isTransactionLocked()) {
            if (trim($transactionId) === trim($order->transaction_id ?? '')) {
                return $order->fresh(['transactionAssigner']);
            }

            if ($unlockService->canAssignFreshServiceReference($order)) {
                $replacingAwRef = true;
            } else {
                throw ValidationException::withMessages([
                    'transaction_id' => 'This order is already completed and locked.',
                ]);
            }
        }

        if ($order->isInquiryOrder()) {
            throw ValidationException::withMessages([
                'transaction_id' => 'Inquiry cases cannot be assigned a service reference.',
            ]);
        }

        $this->assertCommercialAllowsServiceReference($order);

        $transactionId = trim($transactionId);

        if ($transactionId === '') {
            throw ValidationException::withMessages([
                'transaction_id' => 'Transaction ID is required.',
            ]);
        }

        if ($replacingAwRef && str_starts_with(strtoupper($transactionId), 'AW-')) {
            throw ValidationException::withMessages([
                'transaction_id' => 'Replace the Already Whitelisted reference with a real OEM Ref No.',
            ]);
        }

        $this->assertOrderHasValidSerialForServiceReference($order);

        $this->customerVerificationService->assertCanCompleteService($order, $actor);
        $this->assertNoActiveBusinessHoldOnOrder($order);

        $batchActive = $this->batchCoalescer->isActive();

        if (! $batchActive) {
            $this->dashboardBroadcastService->beginKpiCoalesce($actor);
        }

        try {
            $freshOrder = DB::transaction(function () use ($order, $transactionId, $actor, $broadcast, $batchActive, $replacingAwRef): Order {
                $oldValues = [
                    'transaction_id' => $order->transaction_id,
                    'completed_at' => $order->completed_at?->toIso8601String(),
                ];

                $order->update([
                    'transaction_id' => $transactionId,
                    'completed_at' => now(),
                    'transaction_assigned_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);

                $freshOrder = $order->fresh(['transactionAssigner']);

                $this->auditLogService->log(
                    userId: $actor->id,
                    event: 'service_reference.assigned',
                    auditable: $freshOrder,
                    oldValues: $oldValues,
                    newValues: [
                        'transaction_id' => $freshOrder->transaction_id,
                        'completed_at' => $freshOrder->completed_at?->toIso8601String(),
                        'old_transaction_id' => $oldValues['transaction_id'],
                        'new_transaction_id' => $freshOrder->transaction_id,
                        'replaced_aw_ref' => $replacingAwRef,
                    ],
                );

                $this->oemSubscriptionExpiryPersistence->flushQuarantinedSessionsForOrder($freshOrder, $actor);

                app(TeamMemberActivityService::class)
                    ->recordCaseAction($actor);

                if (! $batchActive) {
                    $this->scheduleServiceReferenceAssignedCommunication($freshOrder, $transactionId, $actor);
                }

                $this->auditLogService->log(
                    userId: $actor->id,
                    event: 'transaction.assigned',
                    auditable: $freshOrder,
                    oldValues: $oldValues,
                    newValues: [
                        'transaction_id' => $freshOrder->transaction_id,
                        'completed_at' => $freshOrder->completed_at?->toIso8601String(),
                        'old_transaction_id' => $oldValues['transaction_id'],
                        'new_transaction_id' => $freshOrder->transaction_id,
                        'replaced_aw_ref' => $replacingAwRef,
                    ],
                );

                // Close without per-case dashboard fan-out; a single post-commit
                // transactionAssigned broadcast + coalesced KPI refresh follows.
                $this->serviceCaseStatusService->closeActiveServiceCasesForOrder(
                    order: $freshOrder,
                    actor: $actor,
                    broadcast: false,
                );

                $orderId = $freshOrder->id;
                $actorId = $actor->id;

                if ($batchActive) {
                    // Driver guide + notifications flush once after the full batch loop.
                    return $freshOrder;
                }

                DB::afterCommit(function () use ($orderId, $transactionId, $actorId, $broadcast): void {
                    $committedOrder = Order::query()
                        ->with(['transactionAssigner'])
                        ->find($orderId);
                    $committedActor = User::query()->find($actorId);

                    if ($committedOrder === null || $committedActor === null) {
                        $this->dashboardBroadcastService->cancelKpiCoalesce();

                        return;
                    }

                    $this->notifyTransactionCompleted($committedOrder, $transactionId, $committedActor);

                    if ($broadcast) {
                        Incident::query()
                            ->with(['order.transactionAssigner', 'creator', 'assignee'])
                            ->where('order_id', $committedOrder->id)
                            ->get()
                            ->each(fn (Incident $incident) => $this->dashboardBroadcastService->transactionAssigned(
                                $incident,
                                $committedActor,
                            ));
                    }

                    $this->dashboardBroadcastService->flushKpiCoalesce();
                });

                return $freshOrder;
            });
        } catch (Throwable $exception) {
            if (! $batchActive) {
                $this->dashboardBroadcastService->cancelKpiCoalesce();
            }

            throw $exception;
        }

        if ($batchActive) {
            // Only after the per-order transaction has committed successfully.
            $this->batchCoalescer->deferDriverGuide($freshOrder->id, $transactionId, $actor->id);
            $this->batchCoalescer->deferNotification($freshOrder->id, $transactionId, $actor->id);
        }

        app(ServiceStatutoryInvoiceIssuer::class)
            ->issueAfterWorkflowCommit(
                $freshOrder,
                $actor,
                ServiceStatutoryInvoiceMintTrigger::ServiceReferenceCompleted,
            );

        return $freshOrder;
    }

    /**
     * Dashboard inline assign: persist reference + closure, enqueue durable operational follow-up (P-17-28).
     *
     * @param  list<int>  $succeededIncidentIds
     * @return array{order: Order, follow_up: array<string, mixed>|null}
     */
    public function assignTransactionIdWithDeferredDashboardFollowUp(
        Order $order,
        string $transactionId,
        User $actor,
        array $succeededIncidentIds,
    ): array {
        $batchId = (string) Str::uuid();

        $this->batchCoalescer->begin();
        $this->dashboardBroadcastService->beginKpiCoalesce($actor);

        try {
            $freshOrder = $this->assignTransactionId(
                order: $order,
                transactionId: $transactionId,
                actor: $actor,
                broadcast: false,
            );

            $this->batchCoalescer->flushInvalidations(
                $this->dashboardSnapshotStore,
                $this->automationSnapshotInvalidator,
            );

            $followUpOutbox = null;

            if ($succeededIncidentIds !== []) {
                try {
                    $this->dashboardBroadcastService->transactionsAssigned($succeededIncidentIds, $actor);
                } catch (Throwable $exception) {
                    $this->logPostProcessingFailure($batchId, 'transactionsAssigned', $exception);
                }

                $communications = $this->batchCoalescer->communicationsSnapshot();

                $followUpOutbox = $this->batchFollowUpOutboxWriter->enqueue(
                    batchId: $batchId,
                    actorId: $actor->id,
                    pendingNotifications: $communications['pending_notifications'],
                    pendingDriverGuides: $communications['pending_driver_guides'],
                    succeededIncidentIds: $succeededIncidentIds,
                );

                try {
                    ProcessAssignReferenceBatchFollowUpJob::dispatch($followUpOutbox->id);
                } catch (Throwable $exception) {
                    Log::error('inline_assign.follow_up.dispatch_failed', [
                        'batch_id' => $batchId,
                        'outbox_event_id' => $followUpOutbox->id,
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                }

                $this->dashboardBroadcastService->cancelKpiCoalesce();
            } else {
                $this->dashboardBroadcastService->cancelKpiCoalesce();
            }

            return [
                'order' => $freshOrder,
                'follow_up' => $this->followUpStatusPayload($batchId, $followUpOutbox, $succeededIncidentIds),
            ];
        } catch (Throwable $exception) {
            $this->dashboardBroadcastService->cancelKpiCoalesce();

            throw $exception;
        } finally {
            $this->batchCoalescer->end();
        }
    }

    private function scheduleServiceReferenceAssignedCommunication(
        Order $order,
        string $serviceReference,
        User $actor,
    ): void {
        $orderId = $order->id;
        $actorId = $actor->id;

        DB::afterCommit(function () use ($orderId, $serviceReference, $actorId): void {
            SendServiceReferenceDriverGuideJob::dispatch($orderId, $serviceReference, $actorId)
                ->afterCommit();
        });
    }

    private function notifyTransactionCompleted(Order $order, string $transactionId, User $actor): void
    {
        // In-app "Transaction ID Added" notifications are intentionally not dispatched (P14).
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array{
     *     count: int,
     *     transaction_id: string,
     *     batch_id: string,
     *     rows: array<int, array{incident_id: int, html: string}>,
     *     succeeded_incident_ids: list<int>,
     *     failed_incidents: list<array{incident_id: int, message: string}>,
     *     post_processing_warnings: list<string>
     * }
     */
    public function assignTransactionIdToIncidents(array $incidentIds, string $transactionId, User $actor): array
    {
        $transactionId = trim($transactionId);

        if ($transactionId === '') {
            throw ValidationException::withMessages([
                'transaction_id' => 'Transaction ID is required.',
            ]);
        }

        $incidents = Incident::query()
            ->with(['order.transactionAssigner', 'creator', 'assignee'])
            ->whereIn('id', $incidentIds)
            ->get();

        $unlockService = app(AlreadyWhitelistedUnlockService::class);

        $pendingIncidents = $incidents->filter(
            fn (Incident $incident): bool => $incident->order !== null
                && $unlockService->canAssignFreshServiceReference($incident->order, $incident)
        );

        $ordersToUpdate = $pendingIncidents
            ->pluck('order.id')
            ->unique()
            ->values()
            ->all();

        /** @var array<int, string> $orderFailureMessages */
        $orderFailureMessages = [];

        $incidentsByOrderId = $pendingIncidents->groupBy(
            fn (Incident $incident): int => (int) $incident->order_id,
        );

        $batchId = (string) Str::uuid();
        $batchStartedAt = now();
        $batchTimerStartedAt = microtime(true);

        Log::info('bulk_assign.batch.started', [
            'batch_id' => $batchId,
            'total_orders' => count($ordersToUpdate),
            'started_at' => $batchStartedAt->toIso8601String(),
        ]);

        $this->batchCoalescer->begin();
        $this->dashboardBroadcastService->beginKpiCoalesce($actor);

        /** @var list<string> $postProcessingWarnings */
        $postProcessingWarnings = [];
        $succeededIncidentIds = [];
        $failedIncidents = [];
        $batchCompletedCleanly = false;
        $followUpOutbox = null;

        try {
            foreach ($ordersToUpdate as $orderId) {
                $order = Order::query()->find($orderId);

                if ($order === null || ! $actor->can('assignTransaction', $order)) {
                    continue;
                }

                $primaryIncident = $incidentsByOrderId->get($orderId)?->first();

                Log::info('bulk_assign.order.started', [
                    'batch_id' => $batchId,
                    'order_id' => $order->order_id,
                    'case_id' => $primaryIncident?->id,
                    'reference_number' => $primaryIncident?->reference_no,
                ]);

                try {
                    $this->assignTransactionId(
                        $order,
                        $transactionId,
                        $actor,
                        broadcast: false,
                    );

                    Log::info('bulk_assign.order.committed', [
                        'batch_id' => $batchId,
                        'order_id' => $order->order_id,
                        'case_id' => $primaryIncident?->id,
                        'reference_number' => $primaryIncident?->reference_no,
                    ]);
                } catch (Throwable $exception) {
                    $failureMessage = $exception instanceof ValidationException
                        ? (string) (collect($exception->errors())->flatten()->first() ?? $exception->getMessage())
                        : $exception->getMessage();

                    $orderFailureMessages[$orderId] = $failureMessage;

                    Log::error('bulk_assign.order.failed', [
                        'batch_id' => $batchId,
                        'order_id' => $order->order_id,
                        'case_id' => $primaryIncident?->id,
                        'reference_number' => $primaryIncident?->reference_no,
                        'exception' => $exception::class,
                        'message' => $failureMessage,
                        'stack_trace' => $exception->getTraceAsString(),
                    ]);
                }
            }

            $coalesceStats = $this->batchCoalescer->stats();

            $invalidationPhaseAt = microtime(true);
            $this->batchCoalescer->flushInvalidations(
                $this->dashboardSnapshotStore,
                $this->automationSnapshotInvalidator,
            );

            Log::info('bulk_assign.batch.phase', [
                'batch_id' => $batchId,
                'phase' => 'invalidations',
                'duration_ms' => (int) round((microtime(true) - $invalidationPhaseAt) * 1000),
            ]);

            $refreshedIncidents = Incident::query()
                ->with(['order.transactionAssigner', 'creator', 'assignee'])
                ->whereIn('id', $incidentIds)
                ->get()
                ->keyBy('id');

            $classificationPhaseAt = microtime(true);

            foreach ($incidentIds as $incidentId) {
                $incident = $refreshedIncidents->get($incidentId);

                if ($incident === null) {
                    $failedIncidents[] = [
                        'incident_id' => $incidentId,
                        'message' => 'Service case not found.',
                    ];

                    continue;
                }

                if ($incident->order !== null
                    && $incident->order->transaction_id === $transactionId
                    && $incident->order->isTransactionLocked()) {
                    $succeededIncidentIds[] = $incidentId;

                    continue;
                }

                if ($incident->order === null) {
                    $failedIncidents[] = [
                        'incident_id' => $incidentId,
                        'message' => 'This service case has no order.',
                    ];

                    continue;
                }

                if (! app(AlreadyWhitelistedUnlockService::class)->canAssignFreshServiceReference($incident->order, $incident)) {
                    $failedIncidents[] = [
                        'incident_id' => $incidentId,
                        'message' => 'This order is already completed and locked.',
                    ];

                    continue;
                }

                if (! $actor->can('assignTransaction', $incident->order)) {
                    $failedIncidents[] = [
                        'incident_id' => $incidentId,
                        'message' => 'This action is unauthorized.',
                    ];

                    continue;
                }

                if (! $this->customerVerificationService->canCompleteService($incident->order)) {
                    $failedIncidents[] = [
                        'incident_id' => $incidentId,
                        'message' => 'Customer verification required before completing service.',
                    ];

                    continue;
                }

                if (isset($orderFailureMessages[$incident->order->id])) {
                    $failedIncidents[] = [
                        'incident_id' => $incidentId,
                        'message' => $orderFailureMessages[$incident->order->id],
                    ];

                    continue;
                }

                $failedIncidents[] = [
                    'incident_id' => $incidentId,
                    'message' => 'Unable to assign transaction ID.',
                ];
            }

            Log::info('bulk_assign.batch.phase', [
                'batch_id' => $batchId,
                'phase' => 'classification',
                'duration_ms' => (int) round((microtime(true) - $classificationPhaseAt) * 1000),
            ]);

            if ($succeededIncidentIds !== []) {
                $ablyPhaseAt = microtime(true);

                try {
                    $this->dashboardBroadcastService->transactionsAssigned($succeededIncidentIds, $actor);
                } catch (Throwable $exception) {
                    $this->logPostProcessingFailure($batchId, 'transactionsAssigned', $exception);

                    if (! in_array(self::DASHBOARD_REFRESH_WARNING, $postProcessingWarnings, true)) {
                        $postProcessingWarnings[] = self::DASHBOARD_REFRESH_WARNING;
                    }
                }

                Log::info('bulk_assign.batch.phase', [
                    'batch_id' => $batchId,
                    'phase' => 'ably.transactions_assigned',
                    'duration_ms' => (int) round((microtime(true) - $ablyPhaseAt) * 1000),
                ]);

                $communications = $this->batchCoalescer->communicationsSnapshot();
                $followUpPhaseAt = microtime(true);

                $followUpOutbox = $this->batchFollowUpOutboxWriter->enqueue(
                    batchId: $batchId,
                    actorId: $actor->id,
                    pendingNotifications: $communications['pending_notifications'],
                    pendingDriverGuides: $communications['pending_driver_guides'],
                    succeededIncidentIds: $succeededIncidentIds,
                );

                try {
                    ProcessAssignReferenceBatchFollowUpJob::dispatch($followUpOutbox->id);
                } catch (Throwable $exception) {
                    Log::error('bulk_assign.batch.follow_up.dispatch_failed', [
                        'batch_id' => $batchId,
                        'outbox_event_id' => $followUpOutbox->id,
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                }

                Log::info('bulk_assign.batch.phase', [
                    'batch_id' => $batchId,
                    'phase' => 'follow_up.enqueued',
                    'outbox_event_id' => $followUpOutbox->id,
                    'duration_ms' => (int) round((microtime(true) - $followUpPhaseAt) * 1000),
                ]);

                // KPI rebuild + admin DB notifications + driver guide dispatch run in the durable follow-up job.
                $this->dashboardBroadcastService->cancelKpiCoalesce();
            } else {
                $this->dashboardBroadcastService->cancelKpiCoalesce();
            }

            $batchCompletedCleanly = true;

            Log::info('bulk_assign.batch.finished', [
                'batch_id' => $batchId,
                'total_orders' => count($ordersToUpdate),
                'succeeded_incident_ids' => count($succeededIncidentIds),
                'started_at' => $batchStartedAt->toIso8601String(),
                'finished_at' => now()->toIso8601String(),
                'duration_ms' => (int) round((microtime(true) - $batchTimerStartedAt) * 1000),
                'coalesce' => $coalesceStats,
                'follow_up_outbox_event_id' => $followUpOutbox?->id,
            ]);
        } catch (Throwable $exception) {
            $this->dashboardBroadcastService->cancelKpiCoalesce();

            throw $exception;
        } finally {
            // Preserve committed side-effects even when post-processing throws.
            if (! $batchCompletedCleanly && $this->batchCoalescer->isActive()) {
                try {
                    $this->batchCoalescer->flushInvalidations(
                        $this->dashboardSnapshotStore,
                        $this->automationSnapshotInvalidator,
                    );
                    $this->batchCoalescer->flushCommunications($this->settingService);
                } catch (Throwable $flushException) {
                    $this->logPostProcessingFailure($batchId, 'coalescer.flush', $flushException);
                }
            }

            $this->batchCoalescer->end();
        }

        return [
            'count' => count($succeededIncidentIds),
            'transaction_id' => $transactionId,
            'batch_id' => $batchId,
            'rows' => [],
            'succeeded_incident_ids' => $succeededIncidentIds,
            'failed_incidents' => $failedIncidents,
            'post_processing_warnings' => $postProcessingWarnings,
            'follow_up' => $this->followUpStatusPayload($batchId, $followUpOutbox, $succeededIncidentIds),
        ];
    }

    /**
     * @param  list<int>  $succeededIncidentIds
     * @return array<string, mixed>|null
     */
    private function followUpStatusPayload(
        string $batchId,
        ?OutboxEvent $followUpOutbox,
        array $succeededIncidentIds,
    ): ?array {
        if ($succeededIncidentIds === [] || $followUpOutbox === null) {
            return null;
        }

        return [
            'batch_id' => $batchId,
            'status' => 'accepted',
            'outbox_event_id' => $followUpOutbox->id,
            'assignment' => 'committed',
            'processed_scope' => 'assignment_committed_outbox_registered',
            'customer_whatsapp' => 'pending',
            'customer_email' => 'pending',
            'admin_notifications' => 'pending_dispatch',
            'dashboard_kpi_refresh' => 'pending_dispatch',
            'driver_installation_guide' => 'pending_dispatch',
        ];
    }

    private function logPostProcessingFailure(string $batchId, string $operation, Throwable $exception): void
    {
        Log::error('bulk_assign.post_processing.failed', [
            'batch_id' => $batchId,
            'operation' => $operation,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
            'stack_trace' => $exception->getTraceAsString(),
        ]);
    }

    public function correctTransactionId(
        Order $order,
        string $newTransactionId,
        ?string $note,
        User $actor,
    ): Order {
        if (! $order->isTransactionLocked()) {
            throw ValidationException::withMessages([
                'transaction_id' => 'This order is not locked.',
            ]);
        }

        $newTransactionId = trim($newTransactionId);

        if ($newTransactionId === '') {
            throw ValidationException::withMessages([
                'transaction_id' => 'Transaction ID is required.',
            ]);
        }

        $oldTransactionId = trim((string) $order->transaction_id);

        if ($newTransactionId === $oldTransactionId) {
            throw ValidationException::withMessages([
                'transaction_id' => 'New reference number must be different from the current one.',
            ]);
        }

        $normalizedNote = filled($note) ? trim($note) : null;
        $order->loadMissing('transactionAssigner');
        $previousAssignedBy = $order->transaction_assigned_by;
        $previousAssignerName = $order->transactionAssigner?->firstName();

        $freshOrder = DB::transaction(function () use ($order, $newTransactionId, $normalizedNote, $actor, $oldTransactionId, $previousAssignedBy, $previousAssignerName): Order {
            $order->update([
                'transaction_id' => $newTransactionId,
                'transaction_assigned_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $freshOrder = $order->fresh(['transactionAssigner']);

            $newValues = [
                'transaction_id' => $newTransactionId,
                'transaction_assigned_by' => $actor->id,
                'updated_by_name' => $actor->firstName(),
            ];

            if ($normalizedNote !== null) {
                $newValues['note'] = $normalizedNote;
            }

            $this->auditLogService->log(
                userId: $actor->id,
                event: 'service_reference.corrected',
                auditable: $freshOrder,
                oldValues: [
                    'transaction_id' => $oldTransactionId,
                    'transaction_assigned_by' => $previousAssignedBy,
                    'assigned_by_name' => $previousAssignerName,
                    'completed_at' => $order->completed_at?->toIso8601String(),
                ],
                newValues: $newValues,
            );

            return $freshOrder;
        });

        $this->dashboardSnapshotStore->forget();

        return $freshOrder;
    }

    public function unlockTransaction(Order $order, User $actor, ?string $reason = null): Order
    {
        if (! $order->isTransactionLocked()) {
            throw ValidationException::withMessages([
                'transaction_id' => 'This order is not locked.',
            ]);
        }

        return DB::transaction(function () use ($order, $actor, $reason): Order {
            $oldValues = [
                'transaction_id' => $order->transaction_id,
                'completed_at' => $order->completed_at?->toIso8601String(),
            ];

            $order->update([
                'transaction_id' => null,
                'completed_at' => null,
                'transaction_assigned_by' => null,
                'updated_by' => $actor->id,
            ]);

            $this->auditLogService->log(
                userId: $actor->id,
                event: 'transaction.unlocked',
                auditable: $order->fresh(),
                oldValues: $oldValues,
                newValues: [
                    'reason' => $reason,
                ],
            );

            return $order->fresh();
        });
    }

    private function assertNoActiveBusinessHoldOnOrder(Order $order): void
    {
        $order->loadMissing([
            'incidents' => fn ($query) => $query->where('status', '!=', IncidentStatus::Closed),
        ]);

        foreach ($order->incidents as $incident) {
            app(BusinessHoldService::class)->assertOperationsAllowed(
                $incident,
                'assigned a service reference',
            );
        }
    }

    private function assertOrderHasValidSerialForServiceReference(Order $order): void
    {
        if ($this->serialPlaceholderService->isPlaceholder($order->serial_number)) {
            throw ValidationException::withMessages([
                'transaction_id' => 'Service Reference Number cannot be assigned until a valid Serial Number is available.',
            ]);
        }
    }

    private function assertCommercialAllowsServiceReference(Order $order): void
    {
        if (! $this->commercialStateResolver->enabled()) {
            return;
        }

        $order->loadMissing(['incidents', 'refundRequests']);

        foreach ($order->incidents as $incident) {
            $reason = $this->commercialStateResolver->ineligibilityReason(
                $incident,
                CommercialAction::AssignServiceReference,
            );

            if ($reason !== null) {
                throw ValidationException::withMessages([
                    'transaction_id' => $reason,
                ]);
            }
        }
    }
}
