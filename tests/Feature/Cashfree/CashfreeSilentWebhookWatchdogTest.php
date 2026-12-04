<?php

namespace Tests\Feature\Cashfree;

use App\Enums\CommerceOrderStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Services\Operations\ProductionWatchdogService;
use App\Support\RadiumSignHistoricalRdsReservation;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\EnsuresCashfreeSystemUser;
use Tests\TestCase;

class CashfreeSilentWebhookWatchdogTest extends TestCase
{
    use EnsuresCashfreeSystemUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->ensureCashfreeSystemUser();
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        config([
            'cashfree.watchdog_commerce_missing_order.enabled' => false,
            'cashfree.watchdog_commerce_missing_order.channels' => ['rdservice_in'],
            'cashfree.watchdog_commerce_missing_order.min_age_minutes' => 10,
            'cashfree.watchdog_commerce_missing_order.lookback_hours' => 48,
            'cashfree.watchdog_commerce_missing_order.sample_limit' => 5,
        ]);
    }

    public function test_flag_defaults_off_in_config(): void
    {
        $this->assertFalse((bool) config('cashfree.watchdog_commerce_missing_order.enabled'));
        $this->assertSame(['rdservice_in'], config('cashfree.watchdog_commerce_missing_order.channels'));
        $this->assertSame(10, (int) config('cashfree.watchdog_commerce_missing_order.min_age_minutes'));
        $this->assertSame(48, (int) config('cashfree.watchdog_commerce_missing_order.lookback_hours'));
    }

    public function test_paid_rdservice_commerce_order_without_desk_order_alerts_when_flag_is_on(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->commerceOrder('RDS49901', paidMinutesAgo: 20);

        $alert = $this->alert();

        $this->assertNotNull($alert);
        $this->assertSame('cashfree:paid_commerce_missing_order', $alert->key);
        $this->assertSame(1, $alert->affectedCount);
        $this->assertSame(['RDS49901'], $alert->orderIds);
        $this->assertStringContainsString('1 paid Cashfree commerce order', $alert->message);
    }

    public function test_sample_is_capped_at_five_order_ids(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);

        foreach (range(1, 6) as $offset) {
            $this->commerceOrder('RDS4991'.$offset, paidMinutesAgo: 20 + $offset);
        }

        $alert = $this->alert();

        $this->assertNotNull($alert);
        $this->assertSame(6, $alert->affectedCount);
        $this->assertCount(5, $alert->orderIds);
        $this->assertSame('RDS49916', $alert->orderIds[0]);
    }

    public function test_flag_off_ignores_an_eligible_order(): void
    {
        $this->commerceOrder('RDS49901', paidMinutesAgo: 20);

        $this->assertNull($this->alert());
    }

    public function test_order_younger_than_ten_minutes_is_ignored(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->commerceOrder('RDS49901', paidMinutesAgo: 5);

        $this->assertNull($this->alert());
    }

    public function test_order_older_than_forty_eight_hours_is_ignored(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->commerceOrder('RDS49901', paidMinutesAgo: (48 * 60) + 5);

        $this->assertNull($this->alert());
    }

    public function test_existing_desk_order_is_ignored(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->commerceOrder('RDS49901', paidMinutesAgo: 20);
        $actor = $this->ensureCashfreeSystemUser();

        Order::query()->create([
            'order_id' => 'RDS49901',
            'cashfree_payment_id' => '91000049901',
            'status' => 'active',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->assertNull($this->alert());
    }

    public function test_reserved_historical_rds_order_is_ignored(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->assertTrue(RadiumSignHistoricalRdsReservation::isReserved('RDS1'));
        $this->commerceOrder('RDS1', paidMinutesAgo: 20);

        $this->assertNull($this->alert());
    }

    public function test_non_cashfree_and_other_channels_are_ignored(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->commerceOrder('RDS49902', paidMinutesAgo: 20, paymentProvider: 'manual');
        $this->commerceOrder('RDS49903', paidMinutesAgo: 20, channel: StatutoryInvoiceChannel::RadiumBoxCom);

        $this->assertNull($this->alert());
    }

    public function test_missing_paid_at_uses_received_at(): void
    {
        config(['cashfree.watchdog_commerce_missing_order.enabled' => true]);
        $this->commerceOrder('RDS49901', paidMinutesAgo: null, receivedMinutesAgo: 20);

        $alert = $this->alert();

        $this->assertNotNull($alert);
        $this->assertSame(['RDS49901'], $alert->orderIds);
    }

    private function alert(): ?object
    {
        $alerts = app(ProductionWatchdogService::class)->collectCriticalAlerts();

        return collect($alerts)->firstWhere('key', 'cashfree:paid_commerce_missing_order');
    }

    private function commerceOrder(
        string $orderId,
        ?int $paidMinutesAgo,
        int $receivedMinutesAgo = 30,
        string $paymentProvider = 'cashfree',
        StatutoryInvoiceChannel $channel = StatutoryInvoiceChannel::RdServiceIn,
    ): CommerceOrder {
        return CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => $channel,
            'source_type' => 'service',
            'source_id' => $orderId,
            'source_order_id' => $orderId,
            'idempotency_key' => 'idem-'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::Received,
            'payment_status' => 'paid',
            'payment_provider' => $paymentProvider,
            'payment_method' => 'upi',
            'currency' => 'INR',
            'order_value' => '499.00',
            'received_at' => now()->subMinutes($receivedMinutesAgo),
            'paid_at' => $paidMinutesAgo === null ? null : now()->subMinutes($paidMinutesAgo),
        ]);
    }
}
