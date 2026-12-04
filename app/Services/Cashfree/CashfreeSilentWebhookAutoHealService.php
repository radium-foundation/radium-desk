<?php

namespace App\Services\Cashfree;

use App\Data\CashfreeSilentWebhookAutoHealResult;
use App\Data\Operations\IraCommunicationInput;
use App\Enums\IraNotificationType;
use App\Models\AuditLog;
use App\Models\CashfreeWebhookLog;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Services\AuditLogService;
use App\Services\Cashfree\Exceptions\CashfreeApiException;
use App\Services\Operations\IraCommunicationService;
use App\Support\RadiumSignHistoricalRdsReservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class CashfreeSilentWebhookAutoHealService
{
    public const LOCK_KEY = 'cashfree:auto-heal-missing-webhooks';

    public const LOCK_SECONDS = 120;

    public const USER_AGENT = 'desk/cashfree-auto-heal-missing-webhooks';

    public const INGEST_SOURCE = 'silent_webhook_auto_heal';

    public const AUDIT_RECOVERED = 'cashfree.auto_heal_missing_webhook_recovered';

    public const AUDIT_BLOCKED = 'cashfree.auto_heal_missing_webhook_blocked';

    public const AUDIT_FAILED = 'cashfree.auto_heal_missing_webhook_failed';

    public function __construct(
        private readonly CashfreePaidCommerceMissingOrderQuery $candidates,
        private readonly CashfreeApiClient $apiClient,
        private readonly CashfreeWebhookPayloadFactory $payloadFactory,
        private readonly CashfreeWebhookProcessorService $webhookProcessorService,
        private readonly AuditLogService $auditLogService,
        private readonly IraCommunicationService $iraCommunicationService,
    ) {}

    public function run(bool $dryRun = false, ?int $limit = null): CashfreeSilentWebhookAutoHealResult
    {
        if (! $dryRun && ! $this->enabled()) {
            return CashfreeSilentWebhookAutoHealResult::disabled();
        }

        if ($dryRun) {
            return $this->process($dryRun, $limit);
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return CashfreeSilentWebhookAutoHealResult::lockHeld();
        }

        try {
            return $this->process(false, $limit);
        } finally {
            $lock->release();
        }
    }

    private function process(bool $dryRun, ?int $limit): CashfreeSilentWebhookAutoHealResult
    {
        $cap = $this->maxPerRun();

        if ($limit !== null) {
            $cap = min($cap, max(1, $limit));
        }

        $examined = 0;
        $wouldHeal = 0;
        $healed = 0;
        $skipped = 0;
        $blocked = 0;
        $failed = 0;
        $lines = [];

        foreach ($this->eligibleOrders() as $commerceOrder) {
            if ($examined >= $cap) {
                break;
            }

            $examined++;
            $orderId = strtoupper(trim((string) $commerceOrder->source_order_id));
            $outcome = $this->healOne($commerceOrder, $orderId, $dryRun);
            $lines[] = $orderId.' '.$outcome;

            match ($outcome) {
                'would_heal' => $wouldHeal++,
                'healed' => $healed++,
                'skipped' => $skipped++,
                'blocked' => $blocked++,
                default => $failed++,
            };
        }

        return new CashfreeSilentWebhookAutoHealResult(
            dryRun: $dryRun,
            disabled: false,
            lockHeld: false,
            examined: $examined,
            wouldHeal: $wouldHeal,
            healed: $healed,
            skipped: $skipped,
            blocked: $blocked,
            failed: $failed,
            lines: $lines,
        );
    }

    private function healOne(CommerceOrder $commerceOrder, string $orderId, bool $dryRun): string
    {
        if (RadiumSignHistoricalRdsReservation::isReserved($orderId)) {
            Log::info('[Cashfree Silent Webhook Auto-Heal] Skipping reserved historical RDS order.', [
                'order_id' => $orderId,
            ]);

            return 'skipped';
        }

        if ($this->deskOrderExists($orderId, null)) {
            return 'skipped';
        }

        if ($this->webhookLogExists($orderId, $this->scalar($commerceOrder->payment_reference))) {
            Log::info('[Cashfree Silent Webhook Auto-Heal] Skipping order with an existing webhook log.', [
                'order_id' => $orderId,
            ]);

            return 'skipped';
        }

        if ($this->failedAttemptCount($commerceOrder) >= $this->maxAttempts()) {
            Log::warning('[Cashfree Silent Webhook Auto-Heal] Attempt cap reached.', [
                'order_id' => $orderId,
                'commerce_order_id' => $commerceOrder->id,
            ]);

            return 'skipped';
        }

        try {
            $orderEntity = $this->apiClient->getOrder($orderId);
            $payments = $this->apiClient->getOrderPayments($orderId);
            $refunds = $this->apiClient->getOrderRefunds($orderId);
        } catch (CashfreeApiException $exception) {
            return $this->failed($commerceOrder, $orderId, 'cashfree_api: '.$exception->getMessage(), $dryRun);
        } catch (Throwable $exception) {
            return $this->failed($commerceOrder, $orderId, 'unexpected: '.$exception->getMessage(), $dryRun);
        }

        $orderStatus = strtoupper((string) ($this->scalar($orderEntity['order_status'] ?? null) ?? ''));

        if ($orderStatus !== 'PAID') {
            return $this->blocked($commerceOrder, $orderId, 'order_not_paid', $dryRun);
        }

        if (! $this->currencyIsInr($orderEntity['order_currency'] ?? null) || ! $this->currencyIsInr($commerceOrder->currency)) {
            return $this->blocked($commerceOrder, $orderId, 'currency_not_inr', $dryRun);
        }

        if (! $this->moneyEquals($orderEntity['order_amount'] ?? null, $commerceOrder->order_value)) {
            return $this->blocked($commerceOrder, $orderId, 'amount_mismatch', $dryRun);
        }

        if ($refunds !== []) {
            return $this->blocked($commerceOrder, $orderId, 'refund_present', $dryRun);
        }

        $payment = $this->selectSuccessPayment($payments);

        if ($payment === null) {
            return $this->blocked($commerceOrder, $orderId, 'missing_success_payment', $dryRun);
        }

        $cfPaymentId = $this->scalar($payment['cf_payment_id'] ?? null);

        if ($cfPaymentId === null) {
            return $this->blocked($commerceOrder, $orderId, 'missing_cf_payment_id', $dryRun);
        }

        if (! $this->currencyIsInr($payment['payment_currency'] ?? 'INR')) {
            return $this->blocked($commerceOrder, $orderId, 'currency_not_inr', $dryRun, $cfPaymentId);
        }

        if (! $this->moneyEquals($payment['payment_amount'] ?? null, $commerceOrder->order_value)) {
            return $this->blocked($commerceOrder, $orderId, 'amount_mismatch', $dryRun, $cfPaymentId);
        }

        if ($this->deskOrderExists($orderId, $cfPaymentId) || $this->webhookLogExists($orderId, $cfPaymentId)) {
            return 'skipped';
        }

        try {
            $payload = $this->payloadFactory->fromOrderAndSuccessPayment($orderEntity, $payment);
        } catch (CashfreeApiException $exception) {
            return $this->failed($commerceOrder, $orderId, 'payload: '.$exception->getMessage(), $dryRun, $cfPaymentId);
        }

        if ($dryRun) {
            Log::info('[Cashfree Silent Webhook Auto-Heal] Dry-run would heal order.', [
                'order_id' => $orderId,
                'cf_payment_id' => $cfPaymentId,
                'amount' => $commerceOrder->order_value,
            ]);

            return 'would_heal';
        }

        return $this->insertAndProcess($commerceOrder, $orderId, $cfPaymentId, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insertAndProcess(
        CommerceOrder $commerceOrder,
        string $orderId,
        string $cfPaymentId,
        array $payload,
    ): string {
        if ($this->deskOrderExists($orderId, $cfPaymentId) || $this->webhookLogExists($orderId, $cfPaymentId)) {
            return 'skipped';
        }

        $log = CashfreeWebhookLog::query()->create([
            'webhook_version' => (string) config('cashfree.api.version', '2026-01-01'),
            'cf_payment_id' => $cfPaymentId,
            'request_headers' => [
                'X-Desk-Ingest-Source' => [self::INGEST_SOURCE],
                'User-Agent' => [self::USER_AGENT],
            ],
            'request_payload' => $payload,
            'received_at' => now(),
            'source_ip' => '127.0.0.1',
            'user_agent' => self::USER_AGENT,
            'processing_status' => CashfreeWebhookLog::STATUS_RECEIVED,
        ]);

        $processed = $this->webhookProcessorService->process($log->fresh() ?? $log);

        if ($processed->processing_status !== CashfreeWebhookProcessorService::STATUS_PROCESSED) {
            return $this->failed(
                $commerceOrder,
                $orderId,
                'process_failed: '.($processed->processing_error ?? 'unknown'),
                false,
                $cfPaymentId,
                $processed->id,
            );
        }

        $deskOrder = Order::query()->where('order_id', $orderId)->first();
        $incident = $processed->incident_id !== null
            ? Incident::query()->find($processed->incident_id)
            : null;

        $this->audit($commerceOrder, self::AUDIT_RECOVERED, [
            'order_id' => $orderId,
            'cf_payment_id' => $cfPaymentId,
            'amount' => (string) $commerceOrder->order_value,
            'webhook_log_id' => $processed->id,
            'desk_order_id' => $deskOrder?->id,
            'incident_id' => $incident?->id,
            'case_id' => $incident?->reference_no,
        ]);

        $this->notifyRecovered(
            $orderId,
            $commerceOrder->order_value,
            (string) ($incident?->reference_no ?? ''),
        );

        return 'healed';
    }

    private function notifyRecovered(string $orderId, mixed $amount, string $caseId): void
    {
        if (! $this->notifyTelegram()) {
            return;
        }

        $amountLabel = $this->moneyLabel($amount);
        $message = sprintf(
            'Auto-heal recovered paid Cashfree order %s for ₹%s. Case %s.',
            $orderId,
            $amountLabel,
            $caseId !== '' ? $caseId : 'unknown',
        );

        try {
            $this->iraCommunicationService->dispatch(new IraCommunicationInput(
                event: IraNotificationType::CriticalSystemAlert,
                context: [
                    'label' => 'Cashfree',
                    'message' => $message,
                    'affected_count' => 1,
                    'order_ids' => [$orderId],
                    'dedupe_key' => 'cashfree:auto_heal_recovered:'.$orderId,
                ],
            ));
        } catch (Throwable $exception) {
            Log::error('[Cashfree Silent Webhook Auto-Heal] Telegram notice failed after a successful heal.', [
                'order_id' => $orderId,
                'case_id' => $caseId,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>|null
     */
    private function selectSuccessPayment(array $payments): ?array
    {
        $success = [];

        foreach ($payments as $payment) {
            $status = strtoupper((string) ($this->scalar($payment['payment_status'] ?? null) ?? ''));

            if ($status !== CashfreeWebhookPayloadParser::PAYMENT_STATUS_SUCCESS) {
                continue;
            }

            if ($this->scalar($payment['cf_payment_id'] ?? null) === null) {
                continue;
            }

            $success[] = $payment;
        }

        if ($success === []) {
            return null;
        }

        usort($success, function (array $left, array $right): int {
            $leftTime = (string) ($left['payment_time'] ?? $left['payment_completion_time'] ?? '');
            $rightTime = (string) ($right['payment_time'] ?? $right['payment_completion_time'] ?? '');

            return $leftTime <=> $rightTime;
        });

        return $success[0];
    }

    private function deskOrderExists(string $orderId, ?string $cfPaymentId): bool
    {
        if (Order::query()->where('order_id', $orderId)->exists()) {
            return true;
        }

        if ($cfPaymentId === null || $cfPaymentId === '') {
            return false;
        }

        return Order::query()->where('cashfree_payment_id', $cfPaymentId)->exists();
    }

    private function webhookLogExists(string $orderId, ?string $cfPaymentId): bool
    {
        return CashfreeWebhookLog::query()
            ->where(function ($query) use ($orderId, $cfPaymentId): void {
                $query->where('request_payload->data->order->order_id', $orderId);

                if ($cfPaymentId !== null && $cfPaymentId !== '') {
                    $query->orWhere('cf_payment_id', $cfPaymentId);
                }
            })
            ->exists();
    }

    private function failedAttemptCount(CommerceOrder $commerceOrder): int
    {
        return AuditLog::query()
            ->where('event', self::AUDIT_FAILED)
            ->where('auditable_type', $commerceOrder->getMorphClass())
            ->where('auditable_id', $commerceOrder->getKey())
            ->count();
    }

    /**
     * @return Collection<int, CommerceOrder>
     */
    private function eligibleOrders(): Collection
    {
        return $this->candidates->candidates(
            $this->channels(),
            $this->minAgeMinutes(),
            $this->maxAgeHours(),
        );
    }

    private function blocked(
        CommerceOrder $commerceOrder,
        string $orderId,
        string $reason,
        bool $dryRun,
        ?string $cfPaymentId = null,
    ): string {
        if ($dryRun) {
            Log::info('[Cashfree Silent Webhook Auto-Heal] Dry-run blocked order.', [
                'order_id' => $orderId,
                'reason' => $reason,
            ]);

            return 'blocked';
        }

        $this->audit($commerceOrder, self::AUDIT_BLOCKED, [
            'order_id' => $orderId,
            'reason' => $reason,
            'cf_payment_id' => $cfPaymentId,
        ]);

        Log::error('[Cashfree Silent Webhook Auto-Heal] Blocked order.', [
            'order_id' => $orderId,
            'reason' => $reason,
            'cf_payment_id' => $cfPaymentId,
        ]);

        return 'blocked';
    }

    private function failed(
        CommerceOrder $commerceOrder,
        string $orderId,
        string $reason,
        bool $dryRun,
        ?string $cfPaymentId = null,
        ?int $webhookLogId = null,
    ): string {
        if ($dryRun) {
            Log::info('[Cashfree Silent Webhook Auto-Heal] Dry-run failed order.', [
                'order_id' => $orderId,
                'reason' => $reason,
            ]);

            return 'failed';
        }

        $this->audit($commerceOrder, self::AUDIT_FAILED, [
            'order_id' => $orderId,
            'reason' => $reason,
            'cf_payment_id' => $cfPaymentId,
            'webhook_log_id' => $webhookLogId,
        ]);

        Log::error('[Cashfree Silent Webhook Auto-Heal] Failed order.', [
            'order_id' => $orderId,
            'reason' => $reason,
            'cf_payment_id' => $cfPaymentId,
            'webhook_log_id' => $webhookLogId,
        ]);

        return 'failed';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function audit(CommerceOrder $commerceOrder, string $event, array $values): void
    {
        $this->auditLogService->log(
            userId: null,
            event: $event,
            auditable: $commerceOrder,
            newValues: $values,
        );
    }

    private function enabled(): bool
    {
        return (bool) config('cashfree.auto_heal_missing_webhooks.enabled', false);
    }

    private function notifyTelegram(): bool
    {
        return (bool) config('cashfree.auto_heal_missing_webhooks.notify_telegram', true);
    }

    /**
     * @return list<string>
     */
    private function channels(): array
    {
        $channels = config('cashfree.auto_heal_missing_webhooks.channels', ['rdservice_in']);

        return is_array($channels) ? $channels : ['rdservice_in'];
    }

    private function minAgeMinutes(): int
    {
        return max(10, (int) config('cashfree.auto_heal_missing_webhooks.min_age_minutes', 10));
    }

    private function maxAgeHours(): int
    {
        return min(24, max(1, (int) config('cashfree.auto_heal_missing_webhooks.max_age_hours', 24)));
    }

    private function maxPerRun(): int
    {
        return min(5, max(1, (int) config('cashfree.auto_heal_missing_webhooks.max_per_run', 5)));
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('cashfree.auto_heal_missing_webhooks.max_attempts', 3));
    }

    private function currencyIsInr(mixed $currency): bool
    {
        $value = strtoupper((string) ($this->scalar($currency) ?? ''));

        return $value === 'INR';
    }

    private function moneyEquals(mixed $left, mixed $right): bool
    {
        $leftPaise = $this->toPaise($left);
        $rightPaise = $this->toPaise($right);

        return $leftPaise !== null && $rightPaise !== null && $leftPaise === $rightPaise;
    }

    private function toPaise(mixed $amount): ?int
    {
        if (! is_numeric($amount)) {
            return null;
        }

        return (int) round(((float) $amount) * 100);
    }

    private function moneyLabel(mixed $amount): string
    {
        $paise = $this->toPaise($amount);

        if ($paise === null) {
            return '0.00';
        }

        return number_format($paise / 100, 2, '.', '');
    }

    private function scalar(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
