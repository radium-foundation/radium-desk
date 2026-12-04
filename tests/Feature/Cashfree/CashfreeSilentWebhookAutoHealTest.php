<?php

namespace Tests\Feature\Cashfree;

use App\Data\Operations\IraCommunicationInput;
use App\Enums\CommerceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\AuditLog;
use App\Models\CashfreeWebhookLog;
use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Services\Cashfree\CashfreeSilentWebhookAutoHealService;
use App\Services\Operations\IraCommunicationService;
use App\Services\SystemSettingsService;
use App\Support\RadiumSignHistoricalRdsReservation;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\EnsuresCashfreeSystemUser;
use Tests\TestCase;

class CashfreeSilentWebhookAutoHealTest extends TestCase
{
    use EnsuresCashfreeSystemUser;
    use RefreshDatabase;

    /** @var array<string, array{amount: float, refunds: list<array<string, mixed>>, status: int}> */
    private array $cashfreeOrders = [];

    /** @var list<string> */
    private array $telegramBodies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $owner = $this->ensureCashfreeSystemUser();
        $owner->forceFill([
            'telegram_chat_id' => '900000499',
            'telegram_notifications_enabled' => true,
        ])->save();
        $this->seed(SettingsSeeder::class);

        config([
            'cashfree.verify_signature' => false,
            'cashfree.api.app_id' => 'test-app-id',
            'cashfree.api.secret' => 'test-api-secret',
            'cashfree.api.base_url' => 'https://api.cashfree.test/pg',
            'cashfree.api.version' => '2026-01-01',
            'cashfree.auto_heal_missing_webhooks.enabled' => true,
            'cashfree.auto_heal_missing_webhooks.notify_telegram' => true,
            'cashfree.auto_heal_missing_webhooks.channels' => ['rdservice_in'],
            'cashfree.auto_heal_missing_webhooks.min_age_minutes' => 10,
            'cashfree.auto_heal_missing_webhooks.max_age_hours' => 24,
            'cashfree.auto_heal_missing_webhooks.max_per_run' => 5,
            'cashfree.auto_heal_missing_webhooks.max_attempts' => 3,
            'services.telegram.bot_token' => 'test-bot-token',
            'radiumbox.enabled' => false,
            'service_case_assignment.automation_grace_period_enabled' => true,
        ]);

        app(SystemSettingsService::class)->set('notifications.telegram.enabled', true);

        Cache::flush();
        Queue::fake();
        $this->fakeCashfreeAndTelegram();
    }

    public function test_config_source_defaults_are_closed(): void
    {
        /** @var array<string, mixed> $cashfree */
        $cashfree = require base_path('config/cashfree.php');

        $this->assertFalse($cashfree['watchdog_commerce_missing_order']['enabled']);
        $this->assertFalse($cashfree['auto_heal_missing_webhooks']['enabled']);
        $this->assertTrue($cashfree['auto_heal_missing_webhooks']['notify_telegram']);
        $this->assertSame(10, $cashfree['auto_heal_missing_webhooks']['min_age_minutes']);
        $this->assertSame(24, $cashfree['auto_heal_missing_webhooks']['max_age_hours']);
        $this->assertSame(5, $cashfree['auto_heal_missing_webhooks']['max_per_run']);
        $this->assertSame(3, $cashfree['auto_heal_missing_webhooks']['max_attempts']);
        $this->assertSame(['rdservice_in'], $cashfree['auto_heal_missing_webhooks']['channels']);
        $this->assertSame(['rdservice_in'], $cashfree['watchdog_commerce_missing_order']['channels']);
    }

    public function test_eligible_order_creates_one_order_incident_and_processed_webhook_and_notifies_telegram(): void
    {
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901');

        $first = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(1, $first->healed);
        $this->assertSame(0, $first->failed);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Incident::query()->count());
        $this->assertSame(1, CashfreeWebhookLog::query()->count());

        $order = Order::query()->where('order_id', 'RDS49901')->first();
        $incident = Incident::query()->first();
        $log = CashfreeWebhookLog::query()->first();

        $this->assertNotNull($order);
        $this->assertSame('91000049901', $order->cashfree_payment_id);
        $this->assertSame('499.00', $order->payment_amount);
        $this->assertNotNull($incident);
        $this->assertSame($order->id, $incident->order_id);
        $this->assertStringStartsWith('SC', (string) $incident->reference_no);
        $this->assertNotNull($log);
        $this->assertSame(CashfreeWebhookLog::STATUS_PROCESSED, $log->processing_status);
        $this->assertSame($incident->id, $log->incident_id);
        $this->assertSame('PAYMENT_SUCCESS_WEBHOOK', $log->request_payload['type'] ?? null);
        $this->assertSame(
            1,
            AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_RECOVERED)->count(),
        );
        $this->assertCount(1, $this->telegramBodies);
        $this->assertStringContainsString('RDS49901', $this->telegramBodies[0]);
        $this->assertStringContainsString('499.00', $this->telegramBodies[0]);
        $this->assertStringContainsString((string) $incident->reference_no, $this->telegramBodies[0]);

        $second = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(0, $second->examined);
        $this->assertSame(0, $second->healed);
        $this->assertSame(0, $second->failed);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Incident::query()->count());
        $this->assertSame(1, CashfreeWebhookLog::query()->count());
        $this->assertCount(1, $this->telegramBodies);
        $this->assertSame(
            1,
            AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_RECOVERED)->count(),
        );
    }

    public function test_disabled_flag_does_not_call_cashfree_or_write_rows(): void
    {
        config(['cashfree.auto_heal_missing_webhooks.enabled' => false]);
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901');

        $this->artisan('cashfree:auto-heal-missing-webhooks')
            ->expectsOutputToContain('disabled')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Incident::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901');

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: true);

        $this->assertSame(1, $result->wouldHeal);
        $this->assertSame(0, $result->healed);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Incident::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
        $this->assertSame(0, AuditLog::query()->where('event', 'like', 'cashfree.auto_heal_missing_webhook_%')->count());
        $this->assertSame([], $this->telegramBodies);
    }

    public function test_refunded_order_is_blocked(): void
    {
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901', refunds: [[
            'refund_id' => 'refund-49901',
            'refund_status' => 'SUCCESS',
            'refund_amount' => 499,
        ]]);

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(1, $result->blocked);
        $this->assertSame(0, $result->healed);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Incident::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
        $this->assertSame(
            1,
            AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_BLOCKED)->count(),
        );
    }

    public function test_amount_mismatch_is_blocked(): void
    {
        $this->commerceOrder('RDS49901', orderValue: '499.00');
        $this->rememberCashfree('RDS49901', amount: 500);

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(1, $result->blocked);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
        $blocked = AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_BLOCKED)->first();
        $this->assertNotNull($blocked);
        $this->assertSame('amount_mismatch', $blocked->new_values['reason'] ?? null);
    }

    public function test_reserved_historical_rds_order_is_not_sent_to_cashfree(): void
    {
        $this->assertTrue(RadiumSignHistoricalRdsReservation::isReserved('RDS1'));
        $this->commerceOrder('RDS1');
        $this->rememberCashfree('RDS1');

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(0, $result->examined);
        $this->assertSame(0, $result->healed);
        Http::assertNothingSent();
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_held_cache_lock_fails_closed_without_writes(): void
    {
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901');
        $lock = Cache::lock(CashfreeSilentWebhookAutoHealService::LOCK_KEY, 120);
        $this->assertTrue($lock->get());

        try {
            $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);
            $this->assertTrue($result->lockHeld);
            $this->assertSame(0, $result->healed);
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Incident::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
    }

    public function test_max_per_run_caps_heals_at_five(): void
    {
        foreach (range(1, 6) as $offset) {
            $orderId = 'RDS4991'.$offset;
            $this->commerceOrder($orderId, paidMinutesAgo: 20 + $offset);
            $this->rememberCashfree($orderId);
        }

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(5, $result->examined);
        $this->assertSame(5, $result->healed);
        $this->assertSame(5, Order::query()->count());
        $this->assertSame(5, Incident::query()->count());
        $this->assertSame(5, CashfreeWebhookLog::query()->count());
        $this->assertNull(Order::query()->where('order_id', 'RDS49911')->first());
    }

    public function test_failed_attempt_cap_stops_after_three_api_failures(): void
    {
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901', status: 500);

        $service = app(CashfreeSilentWebhookAutoHealService::class);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $result = $service->run(dryRun: false);
            $this->assertSame(1, $result->failed, 'Attempt '.$attempt.' should fail closed.');
        }

        $this->assertSame(
            3,
            AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_FAILED)->count(),
        );

        $fourth = $service->run(dryRun: false);

        $this->assertSame(1, $fourth->skipped);
        $this->assertSame(0, $fourth->failed);
        $this->assertSame(
            3,
            AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_FAILED)->count(),
        );
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, CashfreeWebhookLog::query()->count());
        $this->assertCount(3, Http::recorded());
    }

    public function test_telegram_exception_does_not_roll_back_a_successful_heal(): void
    {
        $this->commerceOrder('RDS49901');
        $this->rememberCashfree('RDS49901');

        $communication = \Mockery::mock(IraCommunicationService::class);
        $communication->shouldReceive('dispatch')
            ->once()
            ->andReturnUsing(function (IraCommunicationInput $input): array {
                $key = (string) ($input->context['dedupe_key'] ?? '');
                if (str_starts_with($key, 'cashfree:auto_heal_recovered:')) {
                    throw new RuntimeException('telegram down');
                }

                return [];
            });
        $this->instance(IraCommunicationService::class, $communication);

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(1, $result->healed);
        $this->assertSame(1, Order::query()->where('order_id', 'RDS49901')->count());
        $this->assertSame(1, Incident::query()->count());
        $this->assertSame(1, CashfreeWebhookLog::query()->where('processing_status', CashfreeWebhookLog::STATUS_PROCESSED)->count());
        $this->assertSame(
            1,
            AuditLog::query()->where('event', CashfreeSilentWebhookAutoHealService::AUDIT_RECOVERED)->count(),
        );
    }

    public function test_orders_outside_the_age_window_or_with_a_webhook_log_are_left_alone(): void
    {
        $this->commerceOrder('RDS49902', paidMinutesAgo: 5);
        $this->commerceOrder('RDS49903', paidMinutesAgo: (25 * 60));
        $this->commerceOrder('RDS49904');
        $this->rememberCashfree('RDS49902');
        $this->rememberCashfree('RDS49903');
        $this->rememberCashfree('RDS49904');

        CashfreeWebhookLog::query()->create([
            'webhook_version' => '2026-01-01',
            'cf_payment_id' => '91000049904',
            'request_headers' => [],
            'request_payload' => [
                'type' => 'PAYMENT_SUCCESS_WEBHOOK',
                'data' => ['order' => ['order_id' => 'RDS49904']],
            ],
            'received_at' => now()->subHour(),
            'processing_status' => CashfreeWebhookLog::STATUS_FAILED,
        ]);

        $result = app(CashfreeSilentWebhookAutoHealService::class)->run(dryRun: false);

        $this->assertSame(0, $result->healed);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, CashfreeWebhookLog::query()->count());
    }

    public function test_schedule_runs_every_fifteen_minutes_only_when_enabled(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->first(
            fn ($scheduled): bool => str_contains((string) ($scheduled->command ?? ''), 'cashfree:auto-heal-missing-webhooks'),
        );

        $this->assertNotNull($event);
        $this->assertSame('13-59/15 * * * *', $event->getExpression());
        $this->assertTrue($event->withoutOverlapping);

        config(['cashfree.auto_heal_missing_webhooks.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));

        config(['cashfree.auto_heal_missing_webhooks.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    private function fakeCashfreeAndTelegram(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'api.telegram.org')) {
                $this->telegramBodies[] = (string) ($request->data()['text'] ?? '');

                return Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200);
            }

            if (! preg_match('#/orders/([^/?]+)#', $url, $matches)) {
                return Http::response(['message' => 'unexpected'], 500);
            }

            $orderId = urldecode($matches[1]);
            $definition = $this->cashfreeOrders[$orderId] ?? null;

            if ($definition === null) {
                return Http::response(['message' => 'missing fixture'], 404);
            }

            if ($definition['status'] !== 200) {
                return Http::response(['message' => 'cashfree down'], $definition['status']);
            }

            if (str_contains($url, '/refunds')) {
                return Http::response($definition['refunds'], 200);
            }

            if (str_contains($url, '/payments')) {
                return Http::response([$this->paymentPayload($orderId, $definition['amount'])], 200);
            }

            return Http::response($this->orderPayload($orderId, $definition['amount']), 200);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $refunds
     */
    private function rememberCashfree(string $orderId, float $amount = 499, array $refunds = [], int $status = 200): void
    {
        $this->cashfreeOrders[$orderId] = [
            'amount' => $amount,
            'refunds' => $refunds,
            'status' => $status,
        ];
    }

    private function commerceOrder(
        string $orderId,
        int $paidMinutesAgo = 30,
        string $orderValue = '499.00',
    ): CommerceOrder {
        return CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RdServiceIn,
            'source_type' => 'service',
            'source_id' => $orderId,
            'source_order_id' => $orderId,
            'idempotency_key' => 'idem-'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::Received,
            'payment_status' => 'paid',
            'payment_provider' => 'Cashfree',
            'payment_reference' => '910000'.substr($orderId, 3),
            'payment_method' => 'upi',
            'currency' => 'INR',
            'customer_name' => 'Heal Customer',
            'customer_email' => 'heal-customer@example.com',
            'customer_phone' => '9000000000',
            'order_value' => $orderValue,
            'received_at' => now()->subMinutes($paidMinutesAgo + 5),
            'paid_at' => now()->subMinutes($paidMinutesAgo),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(string $orderId, float $amount): array
    {
        return [
            'order_id' => $orderId,
            'cf_order_id' => 'cf-'.$orderId,
            'order_status' => 'PAID',
            'order_amount' => $amount,
            'order_currency' => 'INR',
            'customer_details' => [
                'customer_name' => 'Heal Customer',
                'customer_email' => 'heal-customer@example.com',
                'customer_phone' => '9000000000',
            ],
            'order_tags' => [
                'product_name' => 'MFS110',
                'serial_no' => 'SER'.$orderId,
                'rd_service_name' => '1 Year Unlimited',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPayload(string $orderId, float $amount): array
    {
        return [
            'cf_payment_id' => '910000'.substr($orderId, 3),
            'order_id' => $orderId,
            'payment_status' => 'SUCCESS',
            'payment_amount' => $amount,
            'payment_currency' => 'INR',
            'payment_time' => '2026-12-04T12:00:00+05:30',
            'payment_group' => 'upi',
            'bank_reference' => 'bank-'.$orderId,
            'payment_gateway_details' => [
                'gateway_name' => 'CASHFREE',
                'gateway_order_id' => 'cf-'.$orderId,
                'gateway_payment_id' => '910000'.substr($orderId, 3),
            ],
        ];
    }
}
