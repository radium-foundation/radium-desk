<?php

namespace App\Services\Operations;

use App\Data\CashfreeMissingPaidOrderRecord;
use App\Data\Operations\ProductionCriticalAlert;
use App\Data\Platform\PlatformHealthSnapshot;
use App\Enums\AutomationExecutionStatus;
use App\Enums\OperationsHealthStatus;
use App\Enums\PlatformHealthStatus;
use App\Enums\QueueWorkerMode;
use App\Enums\RadiumBoxEnrichmentSyncStatus;
use App\Infrastructure\Queue\QueueDeadLetterCopy;
use App\Infrastructure\Queue\QueueMetricsService;
use App\Models\AutomationExecution;
use App\Models\BonvoiceWebhookLog;
use App\Models\CashfreeWebhookLog;
use App\Models\InteraktMessage;
use App\Models\InteraktWebhookLog;
use App\Models\Order;
use App\ReadModels\Integrations\CashfreeIntegrityReadModel;
use App\ReadModels\Operations\RadiumBoxWatchdogSyncFailureReadModel;
use App\Services\Backup\BackupWatchdogService;
use App\Services\Cashfree\CashfreePaidCommerceMissingOrderQuery;
use App\Services\Platform\Health\PlatformHealthSnapshotService;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProductionWatchdogService
{
    private const UPTIME_CACHE_PREFIX = 'watchdog:uptime:';

    private const ERROR_SPIKE_WINDOW_MINUTES = 60;

    private const ERROR_SPIKE_THRESHOLD = 10;

    /** @var array<string, bool> */
    private array $tableExistsMemo = [];

    private bool $sharedHealthSnapshotResolved = false;

    private ?PlatformHealthSnapshot $sharedHealthSnapshot = null;

    public function __construct(
        private readonly BackupWatchdogService $backupWatchdogService,
        private readonly CashfreeIntegrityReadModel $cashfreeIntegrityReadModel,
        private readonly OperationsIntegrationHealthService $integrationHealthService,
        private readonly OperationsSystemHealthService $systemHealthService,
        private readonly OperationsRadiumBoxHealthService $radiumBoxHealthService,
        private readonly PlatformHealthSnapshotService $platformHealthSnapshot,
        private readonly QueueMetricsService $queueMetrics,
        private readonly CashfreePaidCommerceMissingOrderQuery $paidCommerceMissingOrders,
    ) {}

    /**
     * @return list<ProductionCriticalAlert>
     */
    public function collectCriticalAlerts(): array
    {
        $alerts = [
            ...$this->cashfreeAlerts(),
            ...$this->queueAlerts(),
            ...$this->automationAlerts(),
            ...$this->bonvoiceAlerts(),
            ...$this->radiumBoxAlerts(),
            ...$this->interaktAlerts(),
            ...$this->backupWatchdogService->collectAlerts(),
            ...$this->siteHealthAlerts(),
            ...$this->errorSpikeAlerts(),
        ];

        $isHealthy = $alerts === [];
        $this->recordUptimeProbe($isHealthy);

        return $alerts;
    }

    /**
     * Parity-only collection for the three hygiene streams (no uptime cache, gate, or probe side effects).
     *
     * @return list<ProductionCriticalAlert>
     */
    public function collectParityAlerts(bool $hygieneEnabled): array
    {
        $alerts = [];

        $radiumBox = $this->parityRadiumBoxSyncFailureAlert($hygieneEnabled);
        if ($radiumBox !== null) {
            $alerts[] = $radiumBox;
        }

        $deadLetter = $this->parityQueueDeadLetterAlert($hygieneEnabled);
        if ($deadLetter !== null) {
            $alerts[] = $deadLetter;
        }

        $alerts = [
            ...$alerts,
            ...$this->parityBonvoiceWebhookFailuresAlert($hygieneEnabled),
        ];

        return $alerts;
    }

    /**
     * @return array{
     *     uptime_percent: float,
     *     total_checks: int,
     *     degraded_checks: int,
     *     downtime_incidents: int,
     * }
     */
    public function todayUptimeSummary(?Carbon $at = null): array
    {
        $at ??= now();
        $payload = Cache::get($this->uptimeCacheKey($at->toDateString()));

        if (! is_array($payload)) {
            return [
                'uptime_percent' => 100.0,
                'total_checks' => 0,
                'degraded_checks' => 0,
                'downtime_incidents' => 0,
            ];
        }

        $total = max(0, (int) ($payload['total'] ?? 0));
        $degraded = max(0, (int) ($payload['degraded'] ?? 0));
        $incidents = max(0, (int) ($payload['incidents'] ?? 0));
        $lastHealthy = (bool) ($payload['last_healthy'] ?? true);

        if ($total === 0) {
            return [
                'uptime_percent' => 100.0,
                'total_checks' => 0,
                'degraded_checks' => 0,
                'downtime_incidents' => 0,
            ];
        }

        $degraded = min($degraded, $total);
        $healthy = max(0, $total - $degraded);

        $percent = round(($healthy / $total) * 100, 1);

        // A recovered platform with many probes during a brief outage should not read as 0.0%.
        if ($lastHealthy && $incidents > 0 && $percent <= 0.0 && $total > 1) {
            $healthy = max(1, $healthy);
            $percent = round(($healthy / $total) * 100, 1);
        }

        return [
            'uptime_percent' => $percent,
            'total_checks' => $total,
            'degraded_checks' => $degraded,
            'downtime_incidents' => $incidents,
        ];
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function cashfreeAlerts(): array
    {
        $alerts = [];
        // Auto-recovery gets this window before a transient paid-without-order
        // or failed webhook pages the owner. 0 keeps instant alerting.
        $graceCutoff = $this->cashfreeGraceCutoff();
        $missingSample = $this->cashfreeMissingPaidOrderSample($graceCutoff);
        $paidMissing = $missingSample['count'];

        if ($paidMissing > 0) {
            $alerts[] = new ProductionCriticalAlert(
                key: 'cashfree:paid_missing_order',
                label: 'Cashfree',
                message: sprintf(
                    '%d paid payment(s) have no matching Desk order.',
                    $paidMissing,
                ),
                affectedCount: $paidMissing,
                orderIds: $missingSample['order_ids'],
            );
        }

        $activeFailed = $this->cashfreeActionableWebhookFailureCount($graceCutoff);

        if ($activeFailed > 0) {
            $alerts[] = new ProductionCriticalAlert(
                key: 'cashfree:webhook_failures',
                label: 'Cashfree',
                message: sprintf(
                    '%d actionable Cashfree webhook failure(s) require recovery.',
                    $activeFailed,
                ),
                affectedCount: $activeFailed,
            );
        }

        $commerceMissing = $this->paidCommerceMissingOrderAlert();
        if ($commerceMissing !== null) {
            $alerts[] = $commerceMissing;
        }

        return $alerts;
    }

    private function cashfreeGraceCutoff(): ?Carbon
    {
        $graceMinutes = max(0, (int) config('ira.watchdog.cashfree_grace_minutes', 10));

        if ($graceMinutes <= 0) {
            return null;
        }

        return now()->subMinutes($graceMinutes);
    }

    /**
     * Paid payments newer than the grace cutoff are still inside the auto-recovery window.
     *
     * @return array{count: int, order_ids: list<string>}
     */
    private function cashfreeMissingPaidOrderSample(?Carbon $graceCutoff): array
    {
        if ($graceCutoff === null) {
            return $this->cashfreeIntegrityReadModel->missingPaidOrderSample(5);
        }

        $aged = array_values(array_filter(
            $this->cashfreeIntegrityReadModel->missingPaidOrderRecords(),
            fn (CashfreeMissingPaidOrderRecord $record): bool => $this->cashfreeTimestampIsPastGrace($record->paidAt, $graceCutoff),
        ));

        return $this->sampleMissingPaidOrders($aged);
    }

    /**
     * Actionable webhook failures newer than the grace cutoff stay silent.
     */
    private function cashfreeActionableWebhookFailureCount(?Carbon $graceCutoff): int
    {
        if ($graceCutoff === null) {
            return $this->cashfreeIntegrityReadModel->activeFailedWebhookCount();
        }

        $count = 0;

        foreach ($this->cashfreeIntegrityReadModel->classifyFailedWebhooks()->records as $record) {
            if (! $record->category->isActionable()) {
                continue;
            }

            if ($this->cashfreeTimestampIsPastGrace($record->failedAt, $graceCutoff)) {
                $count++;
            }
        }

        return $count;
    }

    private function cashfreeTimestampIsPastGrace(?Carbon $timestamp, Carbon $graceCutoff): bool
    {
        if ($timestamp === null) {
            return true;
        }

        return ! $timestamp->greaterThan($graceCutoff);
    }

    /**
     * @param  list<CashfreeMissingPaidOrderRecord>  $records
     * @return array{count: int, order_ids: list<string>}
     */
    private function sampleMissingPaidOrders(array $records, int $limit = 5): array
    {
        $orderIds = [];

        foreach (array_slice($records, 0, max(0, $limit)) as $record) {
            $orderId = (string) ($record->orderId ?? $record->cfPaymentId ?? '');

            if ($orderId === '') {
                continue;
            }

            $orderIds[] = $orderId;
        }

        return [
            'count' => count($records),
            'order_ids' => $orderIds,
        ];
    }

    /**
     * Paid Cashfree commerce rows with no Desk order. Off unless the flag is enabled.
     */
    private function paidCommerceMissingOrderAlert(): ?ProductionCriticalAlert
    {
        if (! (bool) config('cashfree.watchdog_commerce_missing_order.enabled', false)) {
            return null;
        }

        if (! $this->tableExists('commerce_orders') || ! $this->tableExists('orders')) {
            return null;
        }

        $channels = config('cashfree.watchdog_commerce_missing_order.channels', ['rdservice_in']);
        $channels = is_array($channels) ? $channels : ['rdservice_in'];
        $minAgeMinutes = max(10, (int) config('cashfree.watchdog_commerce_missing_order.min_age_minutes', 10));
        $lookbackHours = max(1, (int) config('cashfree.watchdog_commerce_missing_order.lookback_hours', 48));
        $sampleLimit = min(5, max(1, (int) config('cashfree.watchdog_commerce_missing_order.sample_limit', 5)));

        $orderIds = $this->paidCommerceMissingOrders->sourceOrderIds($channels, $minAgeMinutes, $lookbackHours);
        $count = count($orderIds);

        if ($count === 0) {
            return null;
        }

        return new ProductionCriticalAlert(
            key: 'cashfree:paid_commerce_missing_order',
            label: 'Cashfree',
            message: sprintf(
                '%d paid Cashfree commerce order(s) have no Desk order.',
                $count,
            ),
            affectedCount: $count,
            orderIds: array_slice($orderIds, 0, $sampleLimit),
        );
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function queueAlerts(): array
    {
        $alerts = [];

        $deadLetter = $this->queueDeadLetterAlert();
        if ($deadLetter !== null) {
            $alerts[] = $deadLetter;
        }

        $backlog = $this->queueBacklogAlert();
        if ($backlog !== null) {
            $alerts[] = $backlog;
        }

        return $alerts;
    }

    /**
     * Live failed_jobs identity — independent of snapshot freshness so a stale
     * Healthy Platform Health component cannot syncResolved-clear the DLQ alert.
     */
    private function queueDeadLetterAlert(): ?ProductionCriticalAlert
    {
        if (! QueueWorkerMode::fromConfig()->isActive()) {
            return null;
        }

        if ($this->deadLetterHygieneEnabled()) {
            $summary = app(WatchdogDeadLetterClassifier::class)->summarize();
            $uuids = $summary['actionable_uuids'];
            if ($uuids === []) {
                return null;
            }

            $count = (int) $summary['actionable_count'];
            $workerMode = QueueWorkerMode::fromConfig()->value;
            $backlog = (int) $summary['legacy_total'] - $count;

            $detail = $backlog > 0
                ? sprintf(
                    'Queue worker (%s): %d actionable failed job(s) in the dead-letter queue (+%d historical/recovered backlog).',
                    $workerMode,
                    $count,
                    max(0, $backlog),
                )
                : QueueDeadLetterCopy::detail($workerMode, $count);

            return new ProductionCriticalAlert(
                key: 'queue:dead_letter',
                label: 'Queue',
                message: $detail,
                affectedCount: $count,
                incidentIdentity: implode(',', $uuids),
            );
        }

        $uuids = $this->queueMetrics->failedJobUuids();
        if ($uuids === []) {
            return null;
        }

        $count = count($uuids);

        return new ProductionCriticalAlert(
            key: 'queue:dead_letter',
            label: 'Queue',
            message: QueueDeadLetterCopy::detail(QueueWorkerMode::fromConfig()->value, $count),
            affectedCount: $count,
            incidentIdentity: implode(',', $uuids),
        );
    }

    private function queueBacklogAlert(): ?ProductionCriticalAlert
    {
        $snapshot = $this->sharedHealthSnapshot();
        if ($snapshot !== null) {
            $queue = $snapshot->component('queue');
            if ($queue !== null) {
                if ($queue->status !== PlatformHealthStatus::Warning) {
                    return null;
                }

                return new ProductionCriticalAlert(
                    key: 'queue:backlog',
                    label: 'Queue',
                    message: $queue->detail !== ''
                        ? $queue->detail
                        : 'Queue backlog requires attention.',
                    affectedCount: (int) ($queue->metrics['pending_jobs'] ?? 0),
                );
            }
        }

        $component = $this->systemHealthService->componentFor('queue_worker');
        if ($component === null) {
            return null;
        }

        $status = OperationsHealthStatus::tryFrom((string) ($component['status'] ?? ''));

        if ($status === OperationsHealthStatus::Warning) {
            return new ProductionCriticalAlert(
                key: 'queue:backlog',
                label: 'Queue',
                message: (string) ($component['detail'] ?? 'Queue backlog requires attention.'),
            );
        }

        return null;
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function automationAlerts(): array
    {
        if (! $this->tableExists('automation_executions')) {
            return [];
        }

        if (app()->runningUnitTests()) {
            return $this->automationAlertsFromLedger();
        }

        $fromSnapshot = $this->automationAlertsFromSharedSnapshot();
        if ($fromSnapshot !== null) {
            return $fromSnapshot;
        }

        return $this->automationAlertsFromLedger();
    }

    /**
     * Prefer shared Platform Health automation component when warm.
     *
     * @return list<ProductionCriticalAlert>|null null = snapshot unavailable, use ledger path
     */
    private function automationAlertsFromSharedSnapshot(): ?array
    {
        $snapshot = $this->sharedHealthSnapshot();
        if ($snapshot === null) {
            return null;
        }

        $automation = $snapshot->component('automation');
        if ($automation === null) {
            return null;
        }

        // Critical only — Warning/Healthy still fall through to ledger so a stale
        // Healthy snapshot can never suppress new open failures (no semantic change).
        if ($automation->status !== PlatformHealthStatus::Critical) {
            return null;
        }

        $openFailures = (int) ($automation->metrics['critical_failures_today']
            ?? $automation->metrics['open_failures_24h']
            ?? 0);

        if ($openFailures < 1) {
            // Snapshot says Critical but metrics missing — fall back to ledger for accurate count.
            return null;
        }

        return [
            new ProductionCriticalAlert(
                key: 'automation:failures',
                label: 'Automation',
                message: sprintf(
                    '%d open automation failure(s) require attention.',
                    $openFailures,
                ),
                affectedCount: $openFailures,
            ),
        ];
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function automationAlertsFromLedger(): array
    {
        $threshold = max(1, (int) config('ira.watchdog.automation_failure_threshold', 3));
        $classifier = app(AutomationFailureClassifier::class);

        $openFailures = AutomationExecution::query()
            ->where('status', AutomationExecutionStatus::Failed)
            ->where('created_at', '>=', now()->startOfDay())
            ->get(['id', 'error_message'])
            ->filter(fn (AutomationExecution $execution): bool => $classifier->isOpen($execution->error_message))
            ->count();

        if ($openFailures < $threshold) {
            return [];
        }

        return [
            new ProductionCriticalAlert(
                key: 'automation:failures',
                label: 'Automation',
                message: sprintf(
                    '%d open automation failure(s) require attention.',
                    $openFailures,
                ),
                affectedCount: $openFailures,
            ),
        ];
    }

    /**
     * Live Critical Alert. A 24h counter re-paged the owner all day for one
     * or two webhook blips. Count only the short burst window and require the
     * configured minimum. Repeat pings are held by WatchdogCriticalAlertGate
     * for bonvoice_alert_cooldown_minutes.
     *
     * watchdog:alert-parity keeps the 24h classification comparison in
     * parityBonvoiceWebhookFailuresAlert() and does not apply this threshold.
     *
     * @return list<ProductionCriticalAlert>
     */
    private function bonvoiceAlerts(): array
    {
        if (! $this->tableExists('bonvoice_webhook_logs')) {
            return [];
        }

        $windowMinutes = max(1, (int) config('ira.watchdog.bonvoice_failure_window_minutes', 15));
        $threshold = max(1, (int) config('ira.watchdog.bonvoice_failure_threshold', 5));

        $logs = BonvoiceWebhookLog::query()
            ->where('processing_status', BonvoiceWebhookLog::STATUS_FAILED)
            ->where('received_at', '>=', now()->subMinutes($windowMinutes))
            ->get();

        if ($this->bonvoiceHygieneEnabled()) {
            $counts = app(WatchdogBonvoiceWebhookFailureClassifier::class)->countsForRecentFailures($logs);
            $recentFailures = (int) $counts['critical_count'];
        } else {
            $recentFailures = $logs->count();
        }

        if ($recentFailures < $threshold) {
            return [];
        }

        return [
            new ProductionCriticalAlert(
                key: 'bonvoice:webhook_failures',
                label: 'BonVoice',
                message: sprintf(
                    '%d BonVoice webhook failure(s) in the last %d minutes.',
                    $recentFailures,
                    $windowMinutes,
                ),
                affectedCount: $recentFailures,
            ),
        ];
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function radiumBoxAlerts(): array
    {
        $widget = $this->radiumBoxHealthService->widget();
        $failedSyncs = (int) ($widget['failed_syncs'] ?? 0);
        $successRate = (float) ($widget['success_rate_24h'] ?? 100);
        $minSuccessRate = (float) config('ira.watchdog.radiumbox_min_success_rate', 80);

        if ($failedSyncs > 0) {
            if ($this->radiumBoxHygieneEnabled()) {
                $summary = app(RadiumBoxWatchdogSyncFailureReadModel::class)->summarize();
                $actionableCount = (int) $summary['actionable_count'];

                if ($actionableCount < 1) {
                    return [];
                }

                $backlogParts = [];
                if (($summary['aging_count'] ?? 0) > 0) {
                    $backlogParts[] = sprintf('%d aging', (int) $summary['aging_count']);
                }
                if (($summary['debt_count'] ?? 0) > 0) {
                    $backlogParts[] = sprintf('%d historical', (int) $summary['debt_count']);
                }
                if (($summary['excluded_prefix_count'] ?? 0) > 0) {
                    $backlogParts[] = sprintf('%d excluded-prefix', (int) $summary['excluded_prefix_count']);
                }

                $message = sprintf(
                    '%d recent RadiumBox sync failure(s) require attention.',
                    $actionableCount,
                );
                if ($backlogParts !== []) {
                    $message .= ' ('.implode(', ', $backlogParts).' in evening backlog).';
                }

                return [
                    new ProductionCriticalAlert(
                        key: 'radiumbox:sync_failures',
                        label: 'RadiumBox',
                        message: $message,
                        affectedCount: $actionableCount,
                        orderIds: array_values($summary['actionable_order_ids'] ?? []),
                        incidentIdentity: (string) ($summary['actionable_incident_identity'] ?? ''),
                    ),
                ];
            }

            $orderIds = array_map(
                fn (array $order): string => (string) ($order['order_id'] ?? ''),
                is_array($widget['failed_orders'] ?? null) ? $widget['failed_orders'] : [],
            );

            return [
                new ProductionCriticalAlert(
                    key: 'radiumbox:sync_failures',
                    label: 'RadiumBox',
                    message: sprintf(
                        '%d RadiumBox sync failure(s) require attention.',
                        $failedSyncs,
                    ),
                    affectedCount: $failedSyncs,
                    orderIds: array_values(array_filter($orderIds)),
                ),
            ];
        }

        if (
            (bool) ($widget['enabled'] ?? false)
            && $this->radiumBoxHasSyncActivity($widget)
            && $successRate < $minSuccessRate
        ) {
            return [
                new ProductionCriticalAlert(
                    key: 'radiumbox:degraded',
                    label: 'RadiumBox',
                    message: sprintf(
                        'RadiumBox API success rate degraded to %.1f%% (24h).',
                        $successRate,
                    ),
                ),
            ];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $widget
     */
    private function radiumBoxHasSyncActivity(array $widget): bool
    {
        return (int) ($widget['sync_attempts_24h'] ?? 0) > 0;
    }

    private function radiumBoxHygieneEnabled(): bool
    {
        return (bool) config('ira.watchdog.radiumbox_hygiene_enabled', false);
    }

    private function deadLetterHygieneEnabled(): bool
    {
        return (bool) config('ira.watchdog.dead_letter_hygiene_enabled', false);
    }

    private function bonvoiceHygieneEnabled(): bool
    {
        return (bool) config('ira.watchdog.bonvoice_hygiene_enabled', false);
    }

    /**
     * DB-only legacy RadiumBox sync failure alert (avoids OperationsRadiumBoxHealthService::widget cache writes).
     */
    private function parityRadiumBoxSyncFailureAlert(bool $hygieneEnabled): ?ProductionCriticalAlert
    {
        $readModel = app(RadiumBoxWatchdogSyncFailureReadModel::class);
        $summary = $readModel->summarize();

        if ($hygieneEnabled) {
            $actionableCount = (int) $summary['actionable_count'];
            if ($actionableCount < 1) {
                return null;
            }

            $backlogParts = [];
            if (($summary['aging_count'] ?? 0) > 0) {
                $backlogParts[] = sprintf('%d aging', (int) $summary['aging_count']);
            }
            if (($summary['debt_count'] ?? 0) > 0) {
                $backlogParts[] = sprintf('%d historical', (int) $summary['debt_count']);
            }
            if (($summary['excluded_prefix_count'] ?? 0) > 0) {
                $backlogParts[] = sprintf('%d excluded-prefix', (int) $summary['excluded_prefix_count']);
            }

            $message = sprintf(
                '%d recent RadiumBox sync failure(s) require attention.',
                $actionableCount,
            );
            if ($backlogParts !== []) {
                $message .= ' ('.implode(', ', $backlogParts).' in evening backlog).';
            }

            return new ProductionCriticalAlert(
                key: 'radiumbox:sync_failures',
                label: 'RadiumBox',
                message: $message,
                affectedCount: $actionableCount,
                orderIds: array_values($summary['actionable_order_ids'] ?? []),
                incidentIdentity: (string) ($summary['actionable_incident_identity'] ?? ''),
            );
        }

        $failedSyncs = (int) $summary['legacy_failed_count'];
        if ($failedSyncs < 1) {
            return null;
        }

        $orderIds = [];
        if (Order::supportsRadiumBoxSyncTracking()) {
            $orderIds = Order::query()
                ->where('radiumbox_sync_status', RadiumBoxEnrichmentSyncStatus::Failed)
                ->orderByDesc('radiumbox_last_sync_at')
                ->limit(5)
                ->pluck('order_id')
                ->map(fn ($id): string => (string) $id)
                ->all();
        }

        return new ProductionCriticalAlert(
            key: 'radiumbox:sync_failures',
            label: 'RadiumBox',
            message: sprintf(
                '%d RadiumBox sync failure(s) require attention.',
                $failedSyncs,
            ),
            affectedCount: $failedSyncs,
            orderIds: array_values(array_filter($orderIds)),
        );
    }

    private function parityQueueDeadLetterAlert(bool $hygieneEnabled): ?ProductionCriticalAlert
    {
        if (! QueueWorkerMode::fromConfig()->isActive()) {
            return null;
        }

        if ($hygieneEnabled) {
            $summary = app(WatchdogDeadLetterClassifier::class)->summarize();
            $uuids = $summary['actionable_uuids'];
            if ($uuids === []) {
                return null;
            }

            $count = (int) $summary['actionable_count'];
            $workerMode = QueueWorkerMode::fromConfig()->value;
            $backlog = (int) $summary['legacy_total'] - $count;

            $detail = $backlog > 0
                ? sprintf(
                    'Queue worker (%s): %d actionable failed job(s) in the dead-letter queue (+%d historical/recovered backlog).',
                    $workerMode,
                    $count,
                    max(0, $backlog),
                )
                : QueueDeadLetterCopy::detail($workerMode, $count);

            return new ProductionCriticalAlert(
                key: 'queue:dead_letter',
                label: 'Queue',
                message: $detail,
                affectedCount: $count,
                incidentIdentity: implode(',', $uuids),
            );
        }

        $uuids = $this->queueMetrics->failedJobUuids();
        if ($uuids === []) {
            return null;
        }

        $count = count($uuids);

        return new ProductionCriticalAlert(
            key: 'queue:dead_letter',
            label: 'Queue',
            message: QueueDeadLetterCopy::detail(QueueWorkerMode::fromConfig()->value, $count),
            affectedCount: $count,
            incidentIdentity: implode(',', $uuids),
        );
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function parityBonvoiceWebhookFailuresAlert(bool $hygieneEnabled): array
    {
        if (! $this->tableExists('bonvoice_webhook_logs')) {
            return [];
        }

        $logs = BonvoiceWebhookLog::query()
            ->where('processing_status', BonvoiceWebhookLog::STATUS_FAILED)
            ->where('received_at', '>=', now()->subHours(24))
            ->get();

        if ($hygieneEnabled) {
            $counts = app(WatchdogBonvoiceWebhookFailureClassifier::class)->countsForRecentFailures($logs);
            $recentFailures = (int) $counts['critical_count'];
        } else {
            $recentFailures = $logs->count();
        }

        if ($recentFailures === 0) {
            return [];
        }

        return [
            new ProductionCriticalAlert(
                key: 'bonvoice:webhook_failures',
                label: 'BonVoice',
                message: sprintf(
                    '%d BonVoice webhook failure(s) in the last 24 hours.',
                    $recentFailures,
                ),
                affectedCount: $recentFailures,
            ),
        ];
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function interaktAlerts(): array
    {
        // Lean single-card lookup — full cards() also rebuilt Cashfree/Gmail/ZeptoMail/Telegram
        // (including up to 2000 audit_logs rows) on every 5-minute cron tick.
        $card = $this->integrationHealthService->card('interakt');

        if ($card !== null) {
            $status = OperationsHealthStatus::tryFrom((string) ($card['status'] ?? ''));

            if ($status === OperationsHealthStatus::Warning || $status === OperationsHealthStatus::Failed) {
                $recentFailures = 0;

                if ($this->tableExists('interakt_messages')) {
                    $recentFailures = InteraktMessage::query()
                        ->where('created_at', '>=', now()->subHours(24))
                        ->whereNotNull('channel_failure_reason')
                        ->count();
                }

                $threshold = max(1, (int) config('ira.watchdog.interakt_failure_threshold', 3));

                if ($recentFailures < $threshold && $status !== OperationsHealthStatus::Failed) {
                    return [];
                }

                return [
                    new ProductionCriticalAlert(
                        key: 'interakt:failures',
                        label: 'Interakt',
                        message: $recentFailures > 0
                            ? sprintf('%d WhatsApp delivery failure(s) in the last 24 hours.', $recentFailures)
                            : (string) ($card['detail'] ?? 'Interakt integration requires attention.'),
                        affectedCount: $recentFailures,
                    ),
                ];
            }
        }

        if ($this->tableExists('interakt_webhook_logs')) {
            $webhookFailures = InteraktWebhookLog::query()
                ->where('processing_status', InteraktWebhookLog::STATUS_FAILED)
                ->where('received_at', '>=', now()->subHours(24))
                ->count();

            if ($webhookFailures > 0) {
                return [
                    new ProductionCriticalAlert(
                        key: 'interakt:webhook_failures',
                        label: 'Interakt',
                        message: sprintf(
                            '%d Interakt webhook failure(s) in the last 24 hours.',
                            $webhookFailures,
                        ),
                        affectedCount: $webhookFailures,
                    ),
                ];
            }
        }

        return [];
    }

    /**
     * Probe /up in-process (same route semantics) instead of outbound HTTP with
     * timeout(10)->retry(2), which under CPU load timed out twice (~21s) and
     * amplified load via self-HTTP retries.
     *
     * @return list<ProductionCriticalAlert>
     */
    private function siteHealthAlerts(): array
    {
        if (app()->runningUnitTests()) {
            return [];
        }

        $healthPath = '/up';

        try {
            /** @var HttpKernel $kernel */
            $kernel = app(HttpKernel::class);
            $request = Request::create($healthPath, 'GET');
            $response = $kernel->handle($request);
            $status = $response->getStatusCode();

            if ($status >= 200 && $status < 300) {
                return [];
            }
        } catch (\Throwable $e) {
            Log::warning('Production watchdog site health probe failed.', [
                'health_path' => $healthPath,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'timestamp' => now()->toIso8601String(),
            ]);

            return [
                new ProductionCriticalAlert(
                    key: 'site:down',
                    label: 'Site Health',
                    message: 'Application health endpoint is unreachable.',
                ),
            ];
        }

        return [
            new ProductionCriticalAlert(
                key: 'site:unhealthy',
                label: 'Site Health',
                message: sprintf(
                    'Application health check returned HTTP %d.',
                    $status,
                ),
            ),
        ];
    }

    /**
     * @return list<ProductionCriticalAlert>
     */
    private function errorSpikeAlerts(): array
    {
        if (! $this->tableExists('cashfree_webhook_logs')) {
            return [];
        }

        $since = now()->subMinutes(self::ERROR_SPIKE_WINDOW_MINUTES);
        $spikeCount = CashfreeWebhookLog::query()
            ->where('processing_status', CashfreeWebhookLog::STATUS_FAILED)
            ->where('processed_at', '>=', $since)
            ->count();

        if ($this->tableExists('bonvoice_webhook_logs')) {
            $spikeCount += BonvoiceWebhookLog::query()
                ->where('processing_status', BonvoiceWebhookLog::STATUS_FAILED)
                ->where('received_at', '>=', $since)
                ->count();
        }

        if ($this->tableExists('interakt_webhook_logs')) {
            $spikeCount += InteraktWebhookLog::query()
                ->where('processing_status', InteraktWebhookLog::STATUS_FAILED)
                ->where('received_at', '>=', $since)
                ->count();
        }

        if ($spikeCount < self::ERROR_SPIKE_THRESHOLD) {
            return [];
        }

        return [
            new ProductionCriticalAlert(
                key: 'errors:spike',
                label: 'Error Spike',
                message: sprintf(
                    '%d webhook/integration failure(s) in the last %d minutes.',
                    $spikeCount,
                    self::ERROR_SPIKE_WINDOW_MINUTES,
                ),
                affectedCount: $spikeCount,
            ),
        ];
    }

    private function recordUptimeProbe(bool $healthy): void
    {
        $date = now()->toDateString();
        $key = $this->uptimeCacheKey($date);
        $payload = Cache::get($key);

        if (! is_array($payload)) {
            $payload = [
                'total' => 0,
                'degraded' => 0,
                'incidents' => 0,
                'last_healthy' => true,
            ];
        }

        $payload['total'] = (int) ($payload['total'] ?? 0) + 1;

        if (! $healthy) {
            $payload['degraded'] = (int) ($payload['degraded'] ?? 0) + 1;

            if (($payload['last_healthy'] ?? true) === true) {
                $payload['incidents'] = (int) ($payload['incidents'] ?? 0) + 1;
            }
        }

        $payload['last_healthy'] = $healthy;

        Cache::put($key, $payload, now()->addDays(2));
    }

    private function uptimeCacheKey(string $date): string
    {
        return self::UPTIME_CACHE_PREFIX.$date;
    }

    private function sharedHealthSnapshot(): ?PlatformHealthSnapshot
    {
        if (! $this->sharedHealthSnapshotResolved) {
            $this->sharedHealthSnapshot = $this->platformHealthSnapshot->current();
            $this->sharedHealthSnapshotResolved = true;
        }

        return $this->sharedHealthSnapshot;
    }

    private function tableExists(string $table): bool
    {
        return $this->tableExistsMemo[$table] ??= Schema::hasTable($table);
    }
}
