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

class CashfreePaymentIntegrityMemoryBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ini_set('memory_limit', '128M');
        config(['cashfree.verify_signature' => false]);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_bounded_reconciliation_stays_under_the_memory_ceiling(): void
    {
        $padBytes = 64 * 1024;
        $successfulRows = CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE + 100;
        $failedRows = CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE + 50;
        $pad = str_repeat('x', $padBytes);
        $user = User::factory()->create(['is_active' => true]);
        $receivedAt = Carbon::parse('2024-09-01 00:00:00');

        for ($i = 1; $i <= $successfulRows; $i++) {
            $this->insertFatRow(
                $user,
                sprintf('MEM-S-%06d', $i),
                $receivedAt->copy()->addSeconds($i),
                CashfreeWebhookProcessorService::STATUS_PROCESSED,
                $pad,
            );
        }

        for ($i = 1; $i <= $failedRows; $i++) {
            $this->insertFatRow(
                $user,
                sprintf('MEM-F-%06d', $i),
                $receivedAt->copy()->addDays(1)->addSeconds($i),
                CashfreeWebhookLog::STATUS_FAILED,
                $pad,
            );
        }

        $fatRows = $successfulRows + $failedRows;
        $rawBytes = $fatRows * $padBytes;
        $usageAfterSeed = memory_get_usage(true);

        $this->assertGreaterThan(CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE, $successfulRows);
        $this->assertGreaterThan(CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE, $failedRows);
        $this->assertGreaterThan(
            128 * 1024 * 1024,
            $usageAfterSeed + ($rawBytes * 2),
            'Fixture must be large enough that retaining every payload twice exceeds 128 MB',
        );

        DB::enableQueryLog();
        DB::flushQueryLog();
        $usageBefore = memory_get_usage(true);
        $scalars = app(CashfreePaymentIntegrityService::class)->reconciliationScalars();
        $queries = collect(DB::getQueryLog());
        $peak = memory_get_peak_usage(true);

        $this->assertSame($fatRows, $scalars->successfulCashfreePayments);
        $this->assertSame($failedRows, $scalars->failedProcessing);
        $this->assertSame($fatRows, $scalars->deskOrders);
        $this->assertSame(0, $scalars->missingOrdersCount);
        $this->assertGreaterThan(1, $this->pageQueries($queries, 'received_at')->count());
        $this->assertGreaterThan(1, $this->pageQueries($queries, 'processing_status')->count());
        $this->assertLessThan(112 * 1024 * 1024, $peak);
        $this->assertSame('128M', ini_get('memory_limit'));

        fwrite(STDERR, sprintf(
            "MEASURE scenario=cashfree_reconciliation_scalars peak_mb=%.2f usage_before_mb=%.2f usage_after_seed_mb=%.2f raw_payload_mb=%.2f rows=%d chunk=%d memory_limit=%s isolated_process=1\n",
            $peak / 1048576,
            $usageBefore / 1048576,
            $usageAfterSeed / 1048576,
            $rawBytes / 1048576,
            $fatRows,
            CashfreePaymentIntegrityService::WEBHOOK_READ_CHUNK_SIZE,
            ini_get('memory_limit'),
        ));
    }

    private function insertFatRow(
        User $user,
        string $cfPaymentId,
        Carbon $receivedAt,
        string $processingStatus,
        string $pad,
    ): void {
        Order::query()->create([
            'order_id' => 'RD-'.$cfPaymentId,
            'cashfree_payment_id' => $cfPaymentId,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        CashfreeWebhookLog::query()->create([
            'cf_payment_id' => $cfPaymentId,
            'request_payload' => [
                'type' => 'PAYMENT_SUCCESS_WEBHOOK',
                'data' => [
                    'order' => ['order_id' => 'RD-'.$cfPaymentId],
                    'payment' => [
                        'cf_payment_id' => $cfPaymentId,
                        'payment_status' => 'SUCCESS',
                    ],
                ],
                'pad' => $pad,
            ],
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
    private function pageQueries(Collection $queries, string $marker): Collection
    {
        return $queries->filter(function (array $query) use ($marker): bool {
            $sql = strtolower((string) ($query['query'] ?? ''));

            return str_contains($sql, 'cashfree_webhook_logs')
                && str_contains($sql, $marker)
                && str_contains($sql, 'request_payload')
                && ! str_contains($sql, 'raw_body');
        });
    }
}
