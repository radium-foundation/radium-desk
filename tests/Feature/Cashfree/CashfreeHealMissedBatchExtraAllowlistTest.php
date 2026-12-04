<?php

namespace Tests\Feature\Cashfree;

use App\Enums\CashfreeMissedBatchHealDisposition;
use App\Models\AuditLog;
use App\Models\CashfreeWebhookLog;
use App\Models\Incident;
use App\Models\Order;
use App\Services\Cashfree\CashfreeMissedWebhookHealService;
use App\Support\BusinessOrderId;
use App\Support\RadiumSignHistoricalRdsReservation;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Concerns\EnsuresCashfreeSystemUser;
use Tests\TestCase;

class CashfreeHealMissedBatchExtraAllowlistTest extends TestCase
{
    use EnsuresCashfreeSystemUser;
    use RefreshDatabase;

    private const ORDER_ID = 'RDS4346';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->ensureCashfreeSystemUser();
        $this->seed(SettingsSeeder::class);

        config([
            'cashfree.verify_signature' => false,
            'cashfree.api.app_id' => 'test-app-id',
            'cashfree.api.secret' => 'test-api-secret',
            'cashfree.api.base_url' => 'https://api.cashfree.test/pg',
            'cashfree.api.version' => '2026-01-01',
            'cashfree.missed_batch_heal.gap_allowlist' => [],
            'cashfree.missed_batch_heal.extra_allowlist' => [],
            'cashfree.missed_batch_heal.extra_batch_id' => 'manual-missed-webhook-heal',
            'radiumbox.enabled' => false,
        ]);

        Queue::fake();
    }

    public function test_empty_extra_allowlist_rejects_rds_order_and_writes_nothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Order '.self::ORDER_ID.' is not in the approved missed-webhook heal allowlist.');

        try {
            app(CashfreeMissedWebhookHealService::class)->heal([self::ORDER_ID], dryRun: true);
        } finally {
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(0, Incident::query()->count());
            $this->assertSame(0, CashfreeWebhookLog::query()->count());
        }
    }

    public function test_artisan_rejects_rds_order_when_extra_allowlist_is_unset(): void
    {
        $this->artisan('cashfree:heal-missed-batch', [
            '--dry-run' => true,
            '--order' => [self::ORDER_ID],
        ])
            ->expectsOutputToContain('not in the approved missed-webhook heal allowlist')
            ->assertFailed();

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_malformed_extra_tokens_are_trimmed_uppercased_and_deduped(): void
    {
        config([
            'cashfree.missed_batch_heal.extra_allowlist' => ' rds4346, , RDS4346 ,rd999 ',
        ]);

        $service = app(CashfreeMissedWebhookHealService::class);

        $this->assertSame(['RDS4346', 'RD999'], $service->extraAllowlist());
        $this->assertContains('RDS4346', $service->allowlist());
        $this->assertContains('RD3478381', $service->allowlist());
        $this->assertSame('manual-missed-webhook-heal', $service->batchIdFor('rds4346'));
        $this->assertSame('aug7-2026-missed-webhook', $service->batchIdFor('RD3478381'));
    }

    public function test_non_allowlisted_id_is_rejected_while_rds_order_is_allowlisted(): void
    {
        config([
            'cashfree.missed_batch_heal.extra_allowlist' => [self::ORDER_ID],
        ]);

        $this->artisan('cashfree:heal-missed-batch', [
            '--dry-run' => true,
            '--order' => ['RD9999999'],
        ])
            ->expectsOutputToContain('Order RD9999999 is not in the approved missed-webhook heal allowlist')
            ->assertFailed();

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_extra_allowlist_is_not_healed_without_explicit_order_option(): void
    {
        config([
            'cashfree.missed_batch_heal.extra_allowlist' => [self::ORDER_ID],
        ]);

        Http::fake();

        $result = app(CashfreeMissedWebhookHealService::class)->heal(null, dryRun: true);

        $targeted = array_map(
            static fn ($order): string => $order->orderId,
            $result->orders,
        );

        $this->assertNotContains(self::ORDER_ID, $targeted);
        $this->assertCount(7, $targeted);
        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), self::ORDER_ID);
        });
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_dry_run_of_allowlisted_rds_order_writes_nothing(): void
    {
        $this->allowRdsOrder();
        $this->fakePaidRdsOrder();

        $ordersBefore = Order::query()->count();
        $incidentsBefore = Incident::query()->count();
        $logsBefore = CashfreeWebhookLog::query()->count();

        $result = app(CashfreeMissedWebhookHealService::class)->heal([self::ORDER_ID], dryRun: true);

        $this->assertSame(CashfreeMissedBatchHealDisposition::WouldHeal, $result->orders[0]->disposition);
        $this->assertSame('9004346001', $result->orders[0]->cfPaymentId);
        $this->assertSame('upi', $result->orders[0]->payload['data']['payment']['payment_group'] ?? null);
        $this->assertSame(699, $result->orders[0]->payload['data']['order']['order_amount'] ?? null);
        $this->assertSame($ordersBefore, Order::query()->count());
        $this->assertSame($incidentsBefore, Incident::query()->count());
        $this->assertSame($logsBefore, CashfreeWebhookLog::query()->count());
        $this->assertSame(0, AuditLog::query()->where('event', CashfreeMissedWebhookHealService::AUDIT_RECOVERED)->count());
    }

    public function test_execute_creates_one_rds_order_incident_and_processed_webhook_and_replay_is_idempotent(): void
    {
        $this->allowRdsOrder();
        $this->fakePaidRdsOrder();

        $this->assertSame('rdservice.in', BusinessOrderId::owner(self::ORDER_ID));
        $this->assertFalse(RadiumSignHistoricalRdsReservation::isReserved(self::ORDER_ID));
        $this->assertFalse(BusinessOrderId::isRdServiceInService(self::ORDER_ID));

        $service = app(CashfreeMissedWebhookHealService::class);
        $first = $service->heal([self::ORDER_ID], dryRun: false);

        $this->assertSame(CashfreeMissedBatchHealDisposition::Healed, $first->orders[0]->disposition);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Incident::query()->count());
        $this->assertSame(1, CashfreeWebhookLog::query()->count());

        $order = Order::query()->where('order_id', self::ORDER_ID)->first();
        $this->assertNotNull($order);
        $this->assertSame('9004346001', $order->cashfree_payment_id);
        $this->assertSame('699.00', $order->payment_amount);
        $this->assertSame('MFS110', $order->product_name);

        $log = CashfreeWebhookLog::query()->first();
        $this->assertNotNull($log);
        $this->assertSame(CashfreeWebhookLog::STATUS_PROCESSED, $log->processing_status);
        $this->assertSame('9004346001', $log->cf_payment_id);
        $this->assertNotNull($log->incident_id);
        $this->assertSame(
            'manual-missed-webhook-heal',
            $log->request_headers['X-Desk-Reconcile-Batch'][0] ?? null,
        );
        $this->assertSame(1, Incident::query()->whereKey($log->incident_id)->count());

        $this->assertSame(
            1,
            AuditLog::query()->where('event', CashfreeMissedWebhookHealService::AUDIT_RECOVERED)->count(),
        );

        $second = $service->heal([self::ORDER_ID], dryRun: false);

        $this->assertSame(CashfreeMissedBatchHealDisposition::Skipped, $second->orders[0]->disposition);
        $this->assertSame('desk_order_exists', $second->orders[0]->reason);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Incident::query()->count());
        $this->assertSame(1, CashfreeWebhookLog::query()->count());
        $this->assertSame(
            1,
            AuditLog::query()->where('event', CashfreeMissedWebhookHealService::AUDIT_RECOVERED)->count(),
        );
    }

    public function test_execute_skips_when_desk_order_already_exists(): void
    {
        $this->allowRdsOrder();
        $this->fakePaidRdsOrder();

        Order::query()->create([
            'order_id' => self::ORDER_ID,
            'cashfree_payment_id' => '9004346001',
            'serial_number' => 'TESTSER4346',
            'status' => 'active',
            'created_by' => $this->ensureCashfreeSystemUser()->id,
            'updated_by' => $this->ensureCashfreeSystemUser()->id,
        ]);

        $result = app(CashfreeMissedWebhookHealService::class)->heal([self::ORDER_ID], dryRun: false);

        $this->assertSame(CashfreeMissedBatchHealDisposition::Skipped, $result->orders[0]->disposition);
        $this->assertSame('desk_order_exists', $result->orders[0]->reason);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(0, Incident::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_execute_while_cache_lock_is_held_fails_closed_without_writes(): void
    {
        $this->allowRdsOrder();
        $this->fakePaidRdsOrder();

        $lock = Cache::lock('cashfree:heal-missed-batch', 120);
        $this->assertTrue($lock->get());

        try {
            app(CashfreeMissedWebhookHealService::class)->heal([self::ORDER_ID], dryRun: false);
            $this->fail('Expected the held cache lock to reject execute.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('already in progress', $exception->getMessage());
        } finally {
            $lock->release();
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Incident::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    private function allowRdsOrder(): void
    {
        config([
            'cashfree.missed_batch_heal.extra_allowlist' => [' '.strtolower(self::ORDER_ID).' ', '', self::ORDER_ID],
        ]);
    }

    private function fakePaidRdsOrder(): void
    {
        $orderId = self::ORDER_ID;
        $order = [
            'order_id' => $orderId,
            'cf_order_id' => '9004346002',
            'order_status' => 'PAID',
            'order_amount' => 699,
            'order_currency' => 'INR',
            'customer_details' => [
                'customer_name' => 'Heal Customer',
                'customer_email' => 'heal-customer@example.com',
                'customer_phone' => '9000000000',
            ],
            'order_tags' => [
                'product_name' => 'MFS110',
                'serial_no' => 'TESTSER4346',
                'rd_service_name' => '1 Year Unlimited',
            ],
        ];
        $payment = [
            'cf_payment_id' => '9004346001',
            'order_id' => $orderId,
            'payment_status' => 'SUCCESS',
            'payment_amount' => 699,
            'payment_currency' => 'INR',
            'payment_time' => '2026-12-03T18:06:32+05:30',
            'payment_completion_time' => '2026-12-03T18:06:32+05:30',
            'payment_group' => 'upi',
            'bank_reference' => '9004346003',
            'is_captured' => true,
            'payment_method' => [
                'upi' => [
                    'channel' => 'qrcode',
                ],
            ],
            'payment_gateway_details' => [
                'gateway_name' => 'CASHFREE',
                'gateway_order_id' => '9004346002',
                'gateway_payment_id' => '9004346001',
            ],
        ];

        Http::fake([
            "https://api.cashfree.test/pg/orders/{$orderId}" => Http::response($order, 200),
            "https://api.cashfree.test/pg/orders/{$orderId}/payments" => Http::response([$payment], 200),
        ]);
    }
}
