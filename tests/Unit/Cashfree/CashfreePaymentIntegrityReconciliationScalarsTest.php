<?php

namespace Tests\Unit\Cashfree;

use App\Models\CashfreeWebhookLog;
use App\Models\Order;
use App\Models\User;
use App\Services\Cashfree\CashfreePaymentIntegrityService;
use App\Services\Cashfree\CashfreeWebhookProcessorService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CashfreePaymentIntegrityReconciliationScalarsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cashfree.verify_signature' => false]);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_reconciliation_scalars_match_reconcile_scalar_fields(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        Order::query()->create([
            'order_id' => 'RD-SCALAR-PRESENT',
            'cashfree_payment_id' => '7003000001',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->createFailedSuccessLog('7003000002', 'RD-SCALAR-MISSING');
        $this->createMatchedLog('7003000001', 'RD-SCALAR-PRESENT');
        $this->createFailedNonSuccessLog('7003000099', 'RD-SCALAR-NON-SUCCESS');

        $service = app(CashfreePaymentIntegrityService::class);
        $report = $service->reconcile();
        $scalars = $service->reconciliationScalars();

        $this->assertSame($report->successfulCashfreePayments, $scalars->successfulCashfreePayments);
        $this->assertSame($report->deskOrders, $scalars->deskOrders);
        $this->assertSame($report->missingOrdersCount, $scalars->missingOrdersCount);
        $this->assertSame($report->failedProcessing, $scalars->failedProcessing);
        $this->assertSame(2, $scalars->successfulCashfreePayments);
        $this->assertSame(1, $scalars->deskOrders);
        $this->assertSame(1, $scalars->missingOrdersCount);
        $this->assertSame(1, $scalars->failedProcessing);
    }

    public function test_reconciliation_scalars_avoids_full_universe_missing_assessment(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        for ($i = 1; $i <= 550; $i++) {
            $this->createMatchedOrderAndLog(
                $user,
                sprintf('7004%06d', $i),
                sprintf('RD-SCALAR-BENCH-%06d', $i),
                receivedAt: Carbon::parse('2024-08-01 10:00:00')->addSeconds($i),
            );
        }

        $this->createFailedSuccessLog(
            '7004999999',
            'RD-SCALAR-BENCH-MISSING',
            receivedAt: Carbon::parse('2024-08-01 12:00:00'),
        );

        $service = app(CashfreePaymentIntegrityService::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $scalars = $service->reconciliationScalars();
        $scalarQueries = collect(DB::getQueryLog());

        DB::flushQueryLog();
        $report = $service->reconcile();
        $reconcileQueries = collect(DB::getQueryLog());

        $this->assertSame(1, $scalars->missingOrdersCount);
        $this->assertSame($report->missingOrdersCount, $scalars->missingOrdersCount);
        $this->assertSame($report->successfulCashfreePayments, $scalars->successfulCashfreePayments);
        $this->assertSame($report->deskOrders, $scalars->deskOrders);
        $this->assertSame($report->failedProcessing, $scalars->failedProcessing);

        $this->assertLessThan(
            $this->orderLookupQueries($reconcileQueries)->count(),
            $this->orderLookupQueries($scalarQueries)->count(),
            'Scalar path should not run full-universe order lookup chunks',
        );
        $this->assertGreaterThanOrEqual(
            4,
            $this->orderLookupQueries($reconcileQueries)->count(),
            'Reconcile fixture should exercise chunked order lookups',
        );
        $this->assertTrue(
            $this->candidateUniverseQueries($scalarQueries)->isNotEmpty(),
            'Scalar path should use candidate discovery for missing count',
        );
    }

    public function test_failed_successful_payment_processing_count_matches_reconcile(): void
    {
        $this->createFailedSuccessLog('7003000100', 'RD-FAILED-SUCCESS');
        $this->createFailedNonSuccessLog('7003000101', 'RD-FAILED-NON-SUCCESS');

        $service = app(CashfreePaymentIntegrityService::class);

        $this->assertSame(
            $service->reconcile()->failedProcessing,
            $service->failedSuccessfulPaymentProcessingCount(),
        );
        $this->assertSame(1, $service->failedSuccessfulPaymentProcessingCount());
    }

    public function test_earliest_received_at_wins_across_chunks_when_ids_are_reversed(): void
    {
        $chunk = CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE;
        $base = Carbon::parse('2024-01-01 00:00:00');

        $laterDuplicate = $this->createProcessedSuccessLog('PAY-SPAN', $base->copy()->addMonths(5));

        for ($i = 0; $i < $chunk - 1; $i++) {
            $this->createProcessedSuccessLog('PAY-FILL-'.$i, $base->copy()->addSeconds($i));
        }

        $earliestSpan = $this->createProcessedSuccessLog('PAY-SPAN', $base->copy()->addDays(14));
        $tieAt = $base->copy()->addMonths(6);
        $earlierTie = $this->createProcessedSuccessLog('PAY-TIE', $tieAt);
        $laterTie = $this->createProcessedSuccessLog('PAY-TIE', $tieAt->copy());
        $this->createClassifiedLog(
            'PAY-PENDING',
            $base->copy()->addMonths(7),
            'PAYMENT_SUCCESS_WEBHOOK',
            'PENDING',
            CashfreeWebhookProcessorService::STATUS_PROCESSED,
        );
        $this->createClassifiedLog(
            'PAY-WRONG-EVENT',
            $base->copy()->addMonths(7)->addMinute(),
            'PAYMENT_FAILED_WEBHOOK',
            'SUCCESS',
            CashfreeWebhookProcessorService::STATUS_PROCESSED,
        );

        $service = app(CashfreePaymentIntegrityService::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $map = $service->successfulPaymentLogsByCfPaymentId();
        $pageQueries = $this->successfulPaymentPageQueries(collect(DB::getQueryLog()));

        $this->assertGreaterThan(1, $pageQueries->count());
        $this->assertSame($earliestSpan->id, $map->get('PAY-SPAN')?->id);
        $this->assertNotSame($laterDuplicate->id, $map->get('PAY-SPAN')?->id);
        $this->assertTrue($earliestSpan->id > $laterDuplicate->id);
        $this->assertTrue($earliestSpan->received_at->lessThan($laterDuplicate->received_at));
        $this->assertSame($earlierTie->id, $map->get('PAY-TIE')?->id);
        $this->assertTrue($earlierTie->id < $laterTie->id);
        $this->assertTrue($earlierTie->received_at->equalTo($laterTie->received_at));
        $this->assertFalse($map->has('PAY-PENDING'));
        $this->assertFalse($map->has('PAY-WRONG-EVENT'));
        $this->assertSame($chunk + 1, $map->count());
        $this->assertSame($map->count(), $service->reconciliationScalars()->successfulCashfreePayments);
    }

    public function test_null_cf_payment_id_uses_payload_then_column_and_skips_missing_ids(): void
    {
        $at = Carbon::parse('2024-03-01 09:00:00');

        $this->createClassifiedLog(null, $at, 'PAYMENT_SUCCESS_WEBHOOK', 'SUCCESS', CashfreeWebhookLog::STATUS_RECEIVED, 'PAY-FROM-PAYLOAD');
        $this->createClassifiedLog(null, $at->copy()->addMinute(), 'PAYMENT_SUCCESS_WEBHOOK', 'SUCCESS', CashfreeWebhookLog::STATUS_RECEIVED, null);
        $this->createClassifiedLog('PAY-FROM-COLUMN', $at->copy()->addMinutes(2), 'PAYMENT_SUCCESS_WEBHOOK', 'SUCCESS', CashfreeWebhookLog::STATUS_RECEIVED, null);
        $this->createClassifiedLog('PAY-EMPTY-PAYLOAD', $at->copy()->addMinutes(3), 'PAYMENT_SUCCESS_WEBHOOK', 'SUCCESS', CashfreeWebhookLog::STATUS_RECEIVED, '');
        $this->createClassifiedLog('PAY-NOT-SUCCESS', $at->copy()->addMinutes(4), 'PAYMENT_USER_DROPPED_WEBHOOK', 'FAILED', CashfreeWebhookLog::STATUS_RECEIVED, 'PAY-NOT-SUCCESS');

        $service = app(CashfreePaymentIntegrityService::class);
        $map = $service->successfulPaymentLogsByCfPaymentId();

        $this->assertSame(['PAY-EMPTY-PAYLOAD', 'PAY-FROM-COLUMN', 'PAY-FROM-PAYLOAD'], $map->keys()->sort()->values()->all());
        $this->assertSame(3, $service->reconciliationScalars()->successfulCashfreePayments);
        $this->assertNull($map->get('PAY-FROM-PAYLOAD')?->cf_payment_id);
        $this->assertSame('PAY-FROM-COLUMN', $map->get('PAY-FROM-COLUMN')?->cf_payment_id);
    }

    public function test_empty_table_reconciliation_scalars_are_zero(): void
    {
        $service = app(CashfreePaymentIntegrityService::class);
        $scalars = $service->reconciliationScalars();

        $this->assertSame(0, $scalars->successfulCashfreePayments);
        $this->assertSame(0, $scalars->deskOrders);
        $this->assertSame(0, $scalars->missingOrdersCount);
        $this->assertSame(0, $scalars->failedProcessing);
        $this->assertSame(0, $service->failedSuccessfulPaymentProcessingCount());
        $this->assertCount(0, $service->successfulPaymentLogsByCfPaymentId());
    }

    public function test_single_chunk_counts_distinct_earliest_successful_payments(): void
    {
        $at = Carbon::parse('2024-04-01 08:00:00');
        $earliest = $this->createProcessedSuccessLog('PAY-ONE', $at);
        $this->createProcessedSuccessLog('PAY-ONE', $at->copy()->addHour());
        $this->createProcessedSuccessLog('PAY-TWO', $at->copy()->addHours(2));
        $this->createClassifiedLog(
            'PAY-FAILED-EVENT',
            $at->copy()->addHours(3),
            'PAYMENT_FAILED_WEBHOOK',
            'FAILED',
            CashfreeWebhookProcessorService::STATUS_PROCESSED,
        );

        $this->assertLessThan(CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE, CashfreeWebhookLog::query()->count());

        $service = app(CashfreePaymentIntegrityService::class);
        $map = $service->successfulPaymentLogsByCfPaymentId();

        $this->assertSame($earliest->id, $map->get('PAY-ONE')?->id);
        $this->assertSame(2, $map->count());
        $this->assertSame(2, $service->reconciliationScalars()->successfulCashfreePayments);
    }

    public function test_failed_processing_count_includes_each_failed_success_row_across_chunks(): void
    {
        $chunk = CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE;
        $at = Carbon::parse('2024-05-01 00:00:00');
        $expected = 0;

        for ($i = 0; $i < $chunk + 5; $i++) {
            $this->createFailedSuccessLog('FAIL-ROW-'.$i, 'RD-FAIL-'.$i, $at->copy()->addSeconds($i));
            $expected++;
        }

        $this->createFailedSuccessLog('FAIL-ROW-0', 'RD-FAIL-DUP', $at->copy()->addDay());
        $expected++;
        $this->createFailedNonSuccessLog('FAIL-NON-SUCCESS', 'RD-FAIL-NON-SUCCESS');
        $this->createProcessedSuccessLog('FAIL-PROCESSED', $at->copy()->addDays(2));

        $service = app(CashfreePaymentIntegrityService::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $count = $service->failedSuccessfulPaymentProcessingCount();
        $failedPages = collect(DB::getQueryLog())->filter(function (array $query): bool {
            $sql = strtolower((string) ($query['query'] ?? ''));

            return str_contains($sql, 'cashfree_webhook_logs')
                && str_contains($sql, 'processing_status')
                && str_contains($sql, 'request_payload')
                && ! str_contains($sql, 'raw_body');
        });

        $this->assertGreaterThan(1, $failedPages->count());
        $this->assertSame($expected, $count);
        $this->assertSame($service->reconcile()->failedProcessing, $count);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $queries
     * @return Collection<int, array<string, mixed>>
     */
    private function successfulPaymentPageQueries(Collection $queries): Collection
    {
        return $queries->filter(function (array $query): bool {
            $sql = strtolower((string) ($query['query'] ?? ''));

            return str_contains($sql, 'cashfree_webhook_logs')
                && str_contains($sql, 'order by')
                && str_contains($sql, 'received_at')
                && str_contains($sql, 'request_payload')
                && str_contains($sql, 'limit')
                && ! str_contains($sql, 'raw_body');
        });
    }

    private function createProcessedSuccessLog(string $cfPaymentId, Carbon $receivedAt): CashfreeWebhookLog
    {
        return $this->createClassifiedLog(
            $cfPaymentId,
            $receivedAt,
            'PAYMENT_SUCCESS_WEBHOOK',
            'SUCCESS',
            CashfreeWebhookProcessorService::STATUS_PROCESSED,
            $cfPaymentId,
        );
    }

    private function createClassifiedLog(
        ?string $columnPaymentId,
        Carbon $receivedAt,
        string $event,
        string $paymentStatus,
        string $processingStatus,
        ?string $payloadPaymentId = null,
    ): CashfreeWebhookLog {
        $payload = [
            'type' => $event,
            'data' => [
                'order' => [
                    'order_id' => 'RD-'.($columnPaymentId ?? $payloadPaymentId ?? 'NONE'),
                ],
                'payment' => [
                    'payment_status' => $paymentStatus,
                ],
            ],
        ];

        if ($payloadPaymentId !== null) {
            $payload['data']['payment']['cf_payment_id'] = $payloadPaymentId;
        }

        return CashfreeWebhookLog::query()->create([
            'cf_payment_id' => $columnPaymentId,
            'request_payload' => $payload,
            'request_headers' => [],
            'raw_body' => '{}',
            'received_at' => $receivedAt,
            'processing_status' => $processingStatus,
            'processed_at' => $receivedAt,
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $queries
     * @return Collection<int, array<string, mixed>>
     */
    private function orderLookupQueries(Collection $queries): Collection
    {
        return $queries->filter(function (array $query): bool {
            $sql = strtolower((string) ($query['query'] ?? ''));

            return str_contains($sql, 'orders')
                && str_contains($sql, ' in (');
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $queries
     * @return Collection<int, array<string, mixed>>
     */
    private function candidateUniverseQueries(Collection $queries): Collection
    {
        return $queries->filter(function (array $query): bool {
            $sql = strtolower((string) ($query['query'] ?? ''));

            if (! str_contains($sql, 'cashfree_webhook_logs')) {
                return false;
            }

            return str_contains($sql, 'not exists')
                || str_contains($sql, 'cf_payment_id is null');
        });
    }

    private function createMatchedOrderAndLog(
        User $user,
        string $cfPaymentId,
        string $orderId,
        ?Carbon $receivedAt = null,
    ): void {
        Order::query()->create([
            'order_id' => $orderId,
            'cashfree_payment_id' => $cfPaymentId,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->createMatchedLog($cfPaymentId, $orderId, $receivedAt);
    }

    private function createMatchedLog(
        string $cfPaymentId,
        string $orderId,
        ?Carbon $receivedAt = null,
    ): void {
        $payload = $this->successfulPayload($cfPaymentId, $orderId);

        CashfreeWebhookLog::query()->create([
            'cf_payment_id' => $cfPaymentId,
            'request_payload' => $payload,
            'request_headers' => [],
            'raw_body' => json_encode($payload),
            'received_at' => $receivedAt ?? now(),
            'processing_status' => CashfreeWebhookProcessorService::STATUS_PROCESSED,
            'processed_at' => $receivedAt ?? now(),
        ]);
    }

    private function createFailedSuccessLog(
        string $cfPaymentId,
        string $orderId,
        ?Carbon $receivedAt = null,
    ): void {
        $payload = $this->successfulPayload($cfPaymentId, $orderId);

        CashfreeWebhookLog::query()->create([
            'cf_payment_id' => $cfPaymentId,
            'request_payload' => $payload,
            'request_headers' => [],
            'raw_body' => json_encode($payload),
            'received_at' => $receivedAt ?? now(),
            'processing_status' => CashfreeWebhookLog::STATUS_FAILED,
            'processing_error' => 'seeded failed success payment',
            'processed_at' => $receivedAt ?? now(),
        ]);
    }

    private function createFailedNonSuccessLog(string $cfPaymentId, string $orderId): void
    {
        $payload = [
            'type' => 'PAYMENT_FAILED_WEBHOOK',
            'data' => [
                'order' => ['order_id' => $orderId],
                'payment' => [
                    'cf_payment_id' => $cfPaymentId,
                    'payment_status' => 'FAILED',
                ],
            ],
        ];

        CashfreeWebhookLog::query()->create([
            'cf_payment_id' => $cfPaymentId,
            'request_payload' => $payload,
            'request_headers' => [],
            'raw_body' => json_encode($payload),
            'received_at' => now(),
            'processing_status' => CashfreeWebhookLog::STATUS_FAILED,
            'processing_error' => 'seeded non-success failure',
            'processed_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function successfulPayload(string $cfPaymentId, string $orderId): array
    {
        return [
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => '2023-08-01T11:16:10+05:30',
            'data' => [
                'order' => [
                    'order_id' => $orderId,
                    'order_amount' => 2,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => $cfPaymentId,
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => 1,
                    'payment_currency' => 'INR',
                    'payment_time' => '2022-12-15T12:20:29+05:30',
                ],
            ],
        ];
    }
}
