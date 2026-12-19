<?php

namespace App\Services\RadiumBox;

use App\Data\EnrichmentPersistenceResult;
use App\Data\RadiumBox\RadiumBoxManualSyncResult;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Enums\RadiumBoxSyncSource;
use App\Enums\WaitingReason;
use App\Infrastructure\IntegrationHealth\Probes\RadiumBoxIntegrationHealthProbe;
use App\Infrastructure\Queue\QueueRouting;
use App\Jobs\RadiumBoxOrderEnrichmentJob;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\Cashfree\CashfreeRadiumBoxBypassMetrics;
use App\Services\OrderIdentityLifecycleService;
use App\Services\RadiumBox\Exceptions\RadiumBoxEnrichmentRateLimitedException;
use App\Services\RadiumBox\Exceptions\RadiumBoxEnrichmentRetryException;
use App\Services\RdService\RdServiceFetchResult;
use App\Services\ServiceCaseAssignmentEligibilityService;
use App\Services\ServiceCaseAutomationMonitorService;
use App\Support\RadiumBox\RadiumBoxSyncErrorFormatter;
use Illuminate\Support\Facades\Log;

class RadiumBoxOrderEnrichmentService
{
    public const LOOKUP_RESULT_CASHFREE_ORDER_TAGS = 'cashfree_order_tags';

    public const SYNC_SOURCE_CASHFREE_ORDER_TAGS = 'cashfree_order_tags';

    public function __construct(
        private readonly RadiumBoxService $radiumBoxService,
        private readonly RadiumBoxOrderEnrichmentSyncStore $syncStore,
        private readonly RadiumBoxSyncErrorFormatter $syncErrorFormatter,
        private readonly RadiumBoxSyncAuditService $syncAuditService,
        private readonly OrderIdentityLifecycleService $identityLifecycle,
        private readonly ServiceCaseAutomationMonitorService $automationMonitor,
        private readonly CashfreeRadiumBoxBypassMetrics $cashfreeRadiumBoxBypassMetrics,
    ) {}

    /**
     * Enqueue live enrichment (Cashfree / auto-sync / Customer360 / missed-call).
     * Defaults to the critical queue so onboarding is never starved.
     *
     * Skips when status is already Pending (job in flight) unless $force is true.
     * Job-level ShouldBeUnique provides a second dedupe layer.
     */
    public function dispatch(Order $order, ?string $queue = null, bool $force = false): bool
    {
        $status = $this->syncStore->status($order->id);

        if (! $force && $status === RadiumBoxEnrichmentSyncStatus::Pending) {
            return false;
        }

        $this->syncStore->markPending($order->id);

        RadiumBoxOrderEnrichmentJob::dispatch($order->id)
            ->onQueue($queue ?? QueueRouting::critical());

        return true;
    }

    /**
     * Enqueue when the order still needs enrichment. Skips inquiry / complete orders.
     */
    public function dispatchIfNeeded(Order $order, ?string $queue = null): bool
    {
        if ($order->isInquiryOrder() || ! filled($order->order_id)) {
            return false;
        }

        if (! $this->radiumBoxService->needsEnrichment($order)) {
            return false;
        }

        return $this->dispatch($order, $queue);
    }

    /**
     * Cashfree paid-order path: if order_tags already satisfy enrichment completeness,
     * mark SYNCED without a RadiumBox job; otherwise dispatch as today.
     *
     * Returns true when a RadiumBox job was queued.
     */
    public function dispatchAfterCashfreePayment(Order $order): bool
    {
        $order = $order->fresh();

        if ($order === null || $order->isInquiryOrder() || ! filled($order->order_id)) {
            return false;
        }

        if (! $this->radiumBoxService->needsEnrichment($order)) {
            $this->finalizeCashfreeTagEnrichment($order);

            return false;
        }

        $dispatched = $this->dispatch($order);

        if ($dispatched) {
            $this->cashfreeRadiumBoxBypassMetrics->recordFallbackDispatch();
        }

        return $dispatched;
    }

    /**
     * Enqueue recovery/backfill enrichment on the maintenance queue.
     */
    public function dispatchToMaintenance(Order $order, bool $force = false): bool
    {
        return $this->dispatch($order, QueueRouting::maintenance(), $force);
    }

    /**
     * Re-queue enrichment for recovery/backfill without wiping attempt counters.
     * Preserves max_recovery_attempts accounting across scheduler cycles.
     */
    public function retryOrderEnrichment(Order $order): void
    {
        $this->dispatchToMaintenance($order->fresh(), force: true);
    }

    public function manualSync(Order $order, User $actor): RadiumBoxManualSyncResult
    {
        $startedAt = microtime(true);
        $order = $order->fresh();
        $previousStatus = $this->syncStore->status($order->id);
        $attemptNumber = $this->syncStore->attemptCount($order->id) + 1;

        Log::info('RadiumBox manual sync initiated.', [
            'order_id' => $order->order_id,
            'order_db_id' => $order->id,
            'user_id' => $actor->id,
            'previous_sync_status' => $previousStatus->value,
            'attempt' => $attemptNumber,
            'sync_source' => RadiumBoxSyncSource::Manual->value,
        ]);

        try {
            $result = $this->runSyncAttempt($order, $attemptNumber, RadiumBoxSyncSource::Manual);
            $fetchResult = $result['fetch_result'];
            $durationMs = $this->durationMs($startedAt);
            $newStatus = $this->syncStore->status($order->id);

            if ($fetchResult->retriable) {
                $errorMessage = $fetchResult->errorMessage ?? 'RadiumBox enrichment lookup failed.';
                $failureMetadata = array_merge($result['metadata'], array_filter([
                    'error_type' => $fetchResult->errorType,
                ]));

                $this->syncStore->markFailed($order->id, $errorMessage, $failureMetadata);
                $newStatus = RadiumBoxEnrichmentSyncStatus::Failed;

                $this->syncAuditService->recordEnrichmentFailed(
                    $order,
                    RadiumBoxSyncSource::Manual->value,
                    $attemptNumber,
                    $errorMessage,
                    $failureMetadata,
                );

                $friendlyMessage = $this->syncErrorFormatter->friendlyMessage(
                    $errorMessage,
                    $fetchResult->errorType,
                    $failureMetadata,
                ) ?? 'Synchronization failed.';

                Log::warning('RadiumBox manual sync failed.', [
                    'order_id' => $order->order_id,
                    'order_db_id' => $order->id,
                    'user_id' => $actor->id,
                    'previous_sync_status' => $previousStatus->value,
                    'new_sync_status' => $newStatus->value,
                    'attempt' => $attemptNumber,
                    'duration_ms' => round($durationMs, 2),
                    'error_message' => $errorMessage,
                    'sync_source' => RadiumBoxSyncSource::Manual->value,
                ]);

                $this->syncAuditService->recordManualSync(
                    $order,
                    $actor,
                    success: false,
                    durationMs: $durationMs,
                    previousStatus: $previousStatus->value,
                    newStatus: $newStatus->value,
                    errorMessage: $errorMessage,
                );

                return new RadiumBoxManualSyncResult(
                    success: false,
                    message: $friendlyMessage,
                    durationMs: $durationMs,
                );
            }

            $this->syncStore->markEnrichmentComplete($order->id, $order, $result['metadata']);
            $this->runPostSyncLifecycleIfNeeded($order->fresh(), $result);
            $newStatus = RadiumBoxEnrichmentSyncStatus::Synced;

            $this->recordEnrichmentOutcome(
                $order,
                RadiumBoxSyncSource::Manual,
                $attemptNumber,
                $result,
                $fetchResult,
            );

            $freshOrder = $order->fresh();
            $serialApplied = $result['outcome']['persistence']->serialApplied;

            $this->logAttempt(
                orderId: $order->id,
                attempt: $attemptNumber,
                durationMs: $durationMs,
                result: $result['outcome']['applied'] ? 'synced_with_updates' : 'synced',
                errorMessage: $fetchResult->errorMessage,
                metadata: $result['metadata'],
                syncSource: RadiumBoxSyncSource::Manual,
                previousStatus: $previousStatus->value,
                newStatus: $newStatus->value,
                userId: $actor->id,
            );

            Log::info('RadiumBox manual sync succeeded.', [
                'order_id' => $order->order_id,
                'order_db_id' => $order->id,
                'user_id' => $actor->id,
                'previous_sync_status' => $previousStatus->value,
                'new_sync_status' => $newStatus->value,
                'attempt' => $attemptNumber,
                'duration_ms' => round($durationMs, 2),
                'serial_applied' => $serialApplied,
                'serial_number' => $freshOrder->serial_number,
                'sync_source' => RadiumBoxSyncSource::Manual->value,
            ]);

            $this->syncAuditService->recordManualSync(
                $order,
                $actor,
                success: true,
                durationMs: $durationMs,
                previousStatus: $previousStatus->value,
                newStatus: $newStatus->value,
            );

            $message = filled($freshOrder->serial_number)
                ? '✓ Device information synchronized successfully.'
                : 'Synchronization completed. Serial number is not yet available from RadiumBox.';

            return new RadiumBoxManualSyncResult(
                success: true,
                message: $message,
                durationMs: $durationMs,
                serialApplied: $serialApplied,
            );
        } catch (\Throwable $exception) {
            $durationMs = $this->durationMs($startedAt);
            $errorMessage = $exception->getMessage();

            $this->syncStore->markFailed($order->id, $errorMessage);

            $this->syncAuditService->recordEnrichmentFailed(
                $order,
                RadiumBoxSyncSource::Manual->value,
                $attemptNumber,
                $errorMessage,
            );

            $this->syncAuditService->recordManualSync(
                $order,
                $actor,
                success: false,
                durationMs: $durationMs,
                previousStatus: $previousStatus->value,
                newStatus: RadiumBoxEnrichmentSyncStatus::Failed->value,
                errorMessage: $errorMessage,
            );

            Log::warning('RadiumBox manual sync failed.', [
                'order_id' => $order->order_id,
                'order_db_id' => $order->id,
                'user_id' => $actor->id,
                'previous_sync_status' => $previousStatus->value,
                'new_sync_status' => RadiumBoxEnrichmentSyncStatus::Failed->value,
                'attempt' => $attemptNumber,
                'duration_ms' => round($durationMs, 2),
                'error_message' => $errorMessage,
                'sync_source' => RadiumBoxSyncSource::Manual->value,
            ]);

            return new RadiumBoxManualSyncResult(
                success: false,
                message: $this->syncErrorFormatter->friendlyMessage($errorMessage) ?? 'Synchronization failed.',
                durationMs: $durationMs,
            );
        }
    }

    public function process(int $orderId, int $attempt): void
    {
        $startedAt = microtime(true);

        $order = Order::query()->find($orderId);

        if ($order === null) {
            $this->logAttempt(
                orderId: $orderId,
                attempt: $attempt,
                durationMs: $this->durationMs($startedAt),
                result: 'skipped',
                errorMessage: 'Order record not found.',
                syncSource: RadiumBoxSyncSource::Background,
            );

            return;
        }

        $previousStatus = $this->syncStore->status($order->id)->value;

        if (! $this->radiumBoxService->needsEnrichment($order)) {
            $this->finalizeAlreadyEnrichedOrder($order, $attempt, $startedAt, $previousStatus);

            return;
        }

        try {
            $result = $this->runSyncAttempt($order, $attempt);
            $fetchResult = $result['fetch_result'];

            if ($fetchResult->retriable) {
                $message = $fetchResult->errorMessage ?? 'RadiumBox enrichment lookup failed.';

                if ($fetchResult->isRateLimited()) {
                    $delaySeconds = app(RadiumBoxEnrichmentRetryPolicy::class)
                        ->rateLimitDelaySeconds($fetchResult->retryAfterSeconds, $attempt);

                    $this->syncStore->recordRateLimitCooldown($order->id, $delaySeconds);

                    throw new RadiumBoxEnrichmentRateLimitedException($message, $delaySeconds);
                }

                throw new RadiumBoxEnrichmentRetryException($message);
            }

            $this->syncStore->markEnrichmentComplete($order->id, $order, $result['metadata']);
            $this->runPostSyncLifecycleIfNeeded($order->fresh(), $result);

            $this->recordEnrichmentOutcome(
                $order,
                RadiumBoxSyncSource::Background,
                $attempt,
                $result,
                $fetchResult,
            );

            $this->logAttempt(
                orderId: $order->id,
                attempt: $attempt,
                durationMs: $this->durationMs($startedAt),
                result: $result['outcome']['applied'] ? 'synced_with_updates' : 'synced',
                errorMessage: $fetchResult->errorMessage,
                metadata: $result['metadata'],
                syncSource: RadiumBoxSyncSource::Background,
                previousStatus: $previousStatus,
                newStatus: RadiumBoxEnrichmentSyncStatus::Synced->value,
            );

            if ($result['outcome']['applied']) {
                Log::info('RadiumBox enrichment retry succeeded.', [
                    'order_id' => $order->order_id,
                    'order_db_id' => $order->id,
                    'fields_applied' => $result['outcome']['persistence']->fieldsApplied,
                ]);
            }
        } catch (RadiumBoxEnrichmentRetryException $exception) {
            $this->logAttempt(
                orderId: $order->id,
                attempt: $attempt,
                durationMs: $this->durationMs($startedAt),
                result: $exception instanceof RadiumBoxEnrichmentRateLimitedException
                    ? 'rate_limited'
                    : 'retry_scheduled',
                errorMessage: $exception->getMessage(),
                syncSource: RadiumBoxSyncSource::Background,
                previousStatus: $previousStatus,
                newStatus: $this->syncStore->status($order->id)->value,
            );

            throw $exception;
        }
    }

    public function markFailed(int $orderId, ?string $errorMessage = null): void
    {
        RadiumBoxIntegrationHealthProbe::recordAttempt(
            result: 'failed',
            durationMs: 0,
            errorMessage: $errorMessage,
        );

        $this->syncStore->markFailed($orderId, $errorMessage);

        $order = Order::query()->find($orderId);

        if ($order !== null) {
            $this->syncAuditService->recordEnrichmentFailed(
                $order,
                RadiumBoxSyncSource::Background->value,
                $this->syncStore->attemptCount($orderId),
                $errorMessage,
            );
        }

        Log::warning('RadiumBox enrichment retry failed.', [
            'order_id' => $order?->order_id,
            'order_db_id' => $orderId,
            'phase' => 'processing',
            'reason' => $errorMessage,
        ]);
    }

    /**
     * @return array{
     *     outcome: array{
     *         applied: bool,
     *         enrichment: ?RadiumBoxOrderEnrichment,
     *         fetch_result: RadiumBoxOrderEnrichmentFetchResult,
     *         persistence: EnrichmentPersistenceResult,
     *     },
     *     fetch_result: RadiumBoxOrderEnrichmentFetchResult,
     *     metadata: array<string, mixed>,
     * }
     */
    private function runSyncAttempt(Order $order, int $attempt, RadiumBoxSyncSource $syncSource = RadiumBoxSyncSource::Background): array
    {
        $this->syncStore->recordProcessingAttempt($order->id);

        $this->syncAuditService->recordEnrichmentStarted(
            $order,
            $syncSource->value,
            $attempt,
            [
                'radiumbox_sync_status' => $this->syncStore->status($order->id)->value,
            ],
        );

        $outcome = $this->radiumBoxService->enrichOrderFromBackgroundSync($order);
        $fetchResult = $outcome['fetch_result'];
        $enrichment = $outcome['enrichment'];
        $metadata = $enrichment?->supplementalMetadata() ?? [];

        if ($outcome['persistence']->updated) {
            $metadata['fields_applied'] = $outcome['persistence']->fieldsApplied;
        }

        if (! $outcome['persistence']->serialApplied
            && filled($enrichment?->serialNumber)
            && ! $order->fresh()->isSerialLocked()) {
            $metadata['duplicate_serial'] = true;
        }

        if ($fetchResult->provider === RdServiceFetchResult::PROVIDER) {
            $metadata['enrichment_provider'] = RdServiceFetchResult::PROVIDER;
        }

        if ($fetchResult->isNotFound()) {
            $metadata['lookup_result'] = 'order_not_found';
            $metadata['error_type'] = 'order_not_found';
        } elseif ($fetchResult->errorType === 'disabled') {
            $metadata['lookup_result'] = 'disabled';
            $metadata['error_type'] = 'disabled';
        } elseif ($enrichment !== null && ($enrichment->hasData() || $enrichment->hasLegacyPreviewData())) {
            $metadata['lookup_result'] = 'data_received';
        } else {
            $metadata['lookup_result'] = 'no_data';
        }

        if ($fetchResult->errorType !== null) {
            $metadata['error_type'] = $fetchResult->errorType;
        }

        return [
            'outcome' => $outcome,
            'fetch_result' => $fetchResult,
            'metadata' => $metadata,
        ];
    }

    /**
     * @param  array{
     *     outcome: array{
     *         applied: bool,
     *         enrichment: ?RadiumBoxOrderEnrichment,
     *         fetch_result: RadiumBoxOrderEnrichmentFetchResult,
     *         persistence: EnrichmentPersistenceResult,
     *     },
     *     fetch_result: RadiumBoxOrderEnrichmentFetchResult,
     *     metadata: array<string, mixed>,
     * }  $result
     */
    private function recordEnrichmentOutcome(
        Order $order,
        RadiumBoxSyncSource $syncSource,
        int $attempt,
        array $result,
        RadiumBoxOrderEnrichmentFetchResult $fetchResult,
    ): void {
        if ($result['outcome']['applied']) {
            $this->syncAuditService->recordEnrichmentCompleted(
                $order,
                $syncSource->value,
                $attempt,
                $result['outcome']['persistence']->fieldsApplied,
                $result['metadata'],
            );

            return;
        }

        if ($fetchResult->isNotFound()) {
            $this->syncAuditService->recordEnrichmentFailed(
                $order,
                $syncSource->value,
                $attempt,
                $fetchResult->errorMessage,
                $result['metadata'],
            );

            return;
        }

        if (($result['outcome']['enrichment'] ?? null)?->hasData() === true) {
            $this->syncAuditService->recordEnrichmentCompleted(
                $order,
                $syncSource->value,
                $attempt,
                $result['outcome']['persistence']->fieldsApplied,
                $result['metadata'],
            );

            return;
        }

        $this->syncAuditService->recordEnrichmentCompleted(
            $order,
            $syncSource->value,
            $attempt,
            $result['outcome']['persistence']->fieldsApplied,
            $result['metadata'],
        );
    }

    private function runPostSyncLifecycleIfNeeded(Order $order, array $result): void
    {
        // Serial may have been applied while sync was still PENDING, so the first
        // identity lifecycle pass could not clear serial waiting / enter Ready.
        // After markSynced(), recover that path when conditions still hold.
        if ($this->shouldRecoverSerialWaitingAfterSync($order)) {
            $this->runIdentityLifecycle($order, serialChanged: true);

            return;
        }

        $persistence = $result['outcome']['persistence'];

        if ($persistence->updated && $this->identityLifecycle->hasIdentityFields($persistence->fieldsApplied)) {
            return;
        }

        $this->runIdentityLifecycle($order);
    }

    /**
     * Mark Cashfree tag-complete orders SYNCED without calling RadiumBox.
     * Manual sync, backfill, and recovery continue to use their existing paths.
     */
    private function finalizeCashfreeTagEnrichment(Order $order): void
    {
        $previousStatus = $this->syncStore->status($order->id);
        $metadata = [
            'lookup_result' => self::LOOKUP_RESULT_CASHFREE_ORDER_TAGS,
            'radiumbox_job_bypassed' => true,
        ];

        $this->cashfreeRadiumBoxBypassMetrics->recordBypass();

        if ($previousStatus === RadiumBoxEnrichmentSyncStatus::Synced) {
            Log::info('RadiumBox enrichment already SYNCED; Cashfree order_tags complete.', [
                'order_id' => $order->order_id,
                'order_db_id' => $order->id,
                'sync_source' => self::SYNC_SOURCE_CASHFREE_ORDER_TAGS,
                'lookup_result' => self::LOOKUP_RESULT_CASHFREE_ORDER_TAGS,
                'radiumbox_job_bypassed' => true,
            ]);

            return;
        }

        $emptyFetch = new RadiumBoxOrderEnrichmentFetchResult(retriable: false);
        $emptyPersistence = new EnrichmentPersistenceResult(
            updated: false,
            fieldsApplied: [],
            serialApplied: false,
            deviceModelApplied: false,
            warrantyApplied: false,
            activationYearApplied: false,
            amcApplied: false,
        );

        $this->syncStore->markEnrichmentComplete($order->id, $order, $metadata);
        $this->runPostSyncLifecycleIfNeeded($order->fresh(), [
            'outcome' => [
                'applied' => false,
                'enrichment' => null,
                'fetch_result' => $emptyFetch,
                'persistence' => $emptyPersistence,
            ],
            'fetch_result' => $emptyFetch,
            'metadata' => $metadata,
        ]);

        $this->syncAuditService->recordEnrichmentCompleted(
            $order->fresh(),
            self::SYNC_SOURCE_CASHFREE_ORDER_TAGS,
            0,
            [],
            $metadata,
        );

        Log::info('RadiumBox enrichment bypassed; Cashfree order_tags complete.', [
            'order_id' => $order->order_id,
            'order_db_id' => $order->id,
            'previous_sync_status' => $previousStatus->value,
            'new_sync_status' => RadiumBoxEnrichmentSyncStatus::Synced->value,
            'sync_source' => self::SYNC_SOURCE_CASHFREE_ORDER_TAGS,
            'lookup_result' => self::LOOKUP_RESULT_CASHFREE_ORDER_TAGS,
            'radiumbox_job_bypassed' => true,
        ]);
    }

    /**
     * Clear Pending/Failed without HTTP when enrichment fields are already present.
     * Preserves post-sync Ready Queue recovery when status was not yet Synced.
     */
    private function finalizeAlreadyEnrichedOrder(
        Order $order,
        int $attempt,
        float $startedAt,
        string $previousStatus,
    ): void {
        $wasSynced = $previousStatus === RadiumBoxEnrichmentSyncStatus::Synced->value;

        if (! $wasSynced) {
            $emptyFetch = new RadiumBoxOrderEnrichmentFetchResult(retriable: false);
            $emptyPersistence = new EnrichmentPersistenceResult(
                updated: false,
                fieldsApplied: [],
                serialApplied: false,
                deviceModelApplied: false,
                warrantyApplied: false,
                activationYearApplied: false,
                amcApplied: false,
            );

            $this->syncStore->markEnrichmentComplete($order->id, $order, ['lookup_result' => 'already_enriched']);
            $this->runPostSyncLifecycleIfNeeded($order->fresh(), [
                'outcome' => [
                    'applied' => false,
                    'enrichment' => null,
                    'fetch_result' => $emptyFetch,
                    'persistence' => $emptyPersistence,
                ],
                'fetch_result' => $emptyFetch,
                'metadata' => ['lookup_result' => 'already_enriched'],
            ]);
        }

        $this->logAttempt(
            orderId: $order->id,
            attempt: $attempt,
            durationMs: $this->durationMs($startedAt),
            result: 'skipped',
            metadata: ['lookup_result' => 'already_enriched'],
            syncSource: RadiumBoxSyncSource::Background,
            previousStatus: $previousStatus,
            newStatus: RadiumBoxEnrichmentSyncStatus::Synced->value,
        );
    }

    /**
     * Idempotent gate: only re-run lifecycle when serial waiting is still active
     * and validation now passes under SYNCED status.
     */
    private function shouldRecoverSerialWaitingAfterSync(Order $order): bool
    {
        $order = $order->fresh(['incidents.activeWaitingState']);

        if ($order === null || ! filled(trim((string) $order->serial_number))) {
            return false;
        }

        $hasSerialWaiting = $order->incidents->contains(function (Incident $incident): bool {
            if (! $incident->isActive()) {
                return false;
            }

            $waiting = $incident->activeWaitingState;

            return $waiting !== null
                && $waiting->isActive()
                && $waiting->waiting_reason === WaitingReason::SerialNumber;
        });

        if (! $hasSerialWaiting) {
            return false;
        }

        return app(ServiceCaseAssignmentEligibilityService::class)->passesValidationForOrder($order);
    }

    private function runIdentityLifecycle(Order $order, bool $serialChanged = false): void
    {
        $order->loadMissing('incidents.creator');
        $actor = $order->incidents->first()?->creator;

        $this->identityLifecycle->afterIdentityChanged(
            order: $order,
            actor: $this->automationMonitor->resolveAutomationActor($actor),
            source: 'radiumbox_enrichment',
            serialChanged: $serialChanged,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function logAttempt(
        int $orderId,
        int $attempt,
        float $durationMs,
        string $result,
        ?string $errorMessage = null,
        array $metadata = [],
        ?RadiumBoxSyncSource $syncSource = null,
        ?string $previousStatus = null,
        ?string $newStatus = null,
        ?int $userId = null,
    ): void {
        if ($syncSource !== null) {
            $metadata['sync_source'] = $syncSource->value;
        }

        RadiumBoxIntegrationHealthProbe::recordAttempt(
            result: $result,
            durationMs: $durationMs,
            errorMessage: $errorMessage,
            metadata: $metadata,
        );

        Log::info('RadiumBox order enrichment attempt completed.', [
            'order_id' => $orderId,
            'attempt' => $attempt,
            'duration_ms' => round($durationMs, 2),
            'result' => $result,
            'error_message' => $errorMessage,
            'metadata' => $metadata === [] ? null : $metadata,
            'sync_source' => $syncSource?->value,
            'previous_sync_status' => $previousStatus,
            'new_sync_status' => $newStatus,
            'user_id' => $userId,
        ]);
    }

    private function durationMs(float $startedAt): float
    {
        return (microtime(true) - $startedAt) * 1000;
    }
}
