<?php

namespace Tests\Feature\Operations;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Data\Telegram\TelegramSendResult;
use App\Models\User;
use App\Notifications\WalletLowBalanceNotification;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAcplWebFormsTransport;
use App\Services\Operations\WalletLowBalanceAlertService;
use App\Services\Shipping\ShiprocketWalletBalanceReadService;
use App\Services\Telegram\TelegramBotService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Feature\Shipping\Support\FakeShiprocketGateway;
use Tests\TestCase;
use Tests\Unit\Oem\Startek\AcplHtmlFixtures;

class WalletLowBalanceAlertTest extends TestCase
{
    use RefreshDatabase;

    private FakeShiprocketGateway $gateway;

    /** @var list<array{chat_id: string, text: string}> */
    private array $telegramMessages = [];

    private User $shipra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Cache::flush();
        $this->telegramMessages = [];

        Config::set([
            'wallet_alerts.enabled' => true,
            'wallet_alerts.startek_threshold' => 20000,
            'wallet_alerts.shiprocket_threshold' => 500,
            'wallet_alerts.cooldown_hours' => 12,
            'wallet_alerts.recipient_emails' => [],
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
            'startek.enabled' => true,
            'startek.base_url' => 'https://www.acpl.in.net',
            'startek.username' => 'oem-user',
            'startek.password' => 'oem-pass',
            'startek.timeout_seconds' => 5,
            'startek.wallet_cache_minutes' => 15,
            'shipping.enabled' => true,
            'shipping.provider' => 'shiprocket',
            'shipping.http_enabled' => true,
            'shipping.api_email' => 'ship@example.test',
            'shipping.api_password' => 'secret',
        ]);

        $this->gateway = new FakeShiprocketGateway;
        $this->gateway->walletBalanceAmount = '900.00';
        $this->app->instance(ShiprocketGateway::class, $this->gateway);

        $telegram = \Mockery::mock(TelegramBotService::class);
        $telegram->shouldReceive('sendMessage')->andReturnUsing(function (string $chatId, string $text): TelegramSendResult {
            $this->telegramMessages[] = ['chat_id' => $chatId, 'text' => $text];

            return TelegramSendResult::success('1');
        });
        $this->app->instance(TelegramBotService::class, $telegram);

        $this->shipra = User::factory()->create([
            'is_active' => true,
            'name' => 'Shipra',
            'email' => 'shipra@radiumbox.com',
            'telegram_chat_id' => '99881',
            'telegram_notifications_enabled' => true,
        ]);

        $this->fakeStartekWallet('36830.80');
    }

    public function test_startek_below_20000_alerts_shipra(): void
    {
        $this->fakeStartekWallet('18450.00');
        $this->gateway->walletBalanceAmount = '900.00';

        $output = $this->runCheck();

        $message = '⚠️ Low Startek ACPL Wallet Balance — Current: ₹18,450.00 (threshold: ₹20,000). Please replenish ACPL wallet.';
        $this->assertSame([['chat_id' => '99881', 'text' => $message]], $this->telegramMessages, $output);
        $this->assertAlertMessages([$message]);
    }

    public function test_startek_at_or_above_20000_is_silent(): void
    {
        $this->fakeStartekWallet('20000.00');
        $this->gateway->walletBalanceAmount = '900.00';

        $this->runCheck();

        $this->assertSame([], $this->telegramMessages);
        $this->assertAlertMessages([]);
    }

    public function test_shiprocket_below_500_alerts_shipra(): void
    {
        Config::set('startek.enabled', false);
        $this->gateway->walletBalanceAmount = '412.50';

        $this->runCheck();

        $message = '⚠️ Low Shiprocket Wallet Balance — Current: ₹412.50 (threshold: ₹500). Please replenish Shiprocket wallet.';
        $this->assertSame([['chat_id' => '99881', 'text' => $message]], $this->telegramMessages);
        $this->assertAlertMessages([$message]);
    }

    public function test_shiprocket_at_or_above_500_is_silent(): void
    {
        Config::set('startek.enabled', false);
        $this->gateway->walletBalanceAmount = '500.00';

        $this->runCheck();

        $this->assertSame([], $this->telegramMessages);
        $this->assertAlertMessages([]);
    }

    public function test_cooldown_suppresses_repeat_within_twelve_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Kolkata'));
        $this->fakeStartekWallet('18450.00');
        $this->gateway->walletBalanceAmount = '900.00';

        $this->runCheck();
        $this->runCheck();

        Carbon::setTestNow(Carbon::parse('2026-12-15 21:00:00', 'Asia/Kolkata'));
        $this->runCheck();

        $this->assertCount(1, $this->telegramMessages);
        $this->assertCount(1, $this->shipra->fresh()->notifications);
        $this->assertTrue(Cache::has('wallet_alerts:low:startek'));
    }

    public function test_recovery_clears_cooldown_so_the_next_dip_alerts_immediately(): void
    {
        $this->fakeStartekWallet('18450.00');
        $this->gateway->walletBalanceAmount = '900.00';
        $this->runCheck();

        $this->fakeStartekWallet('20000.00');
        $this->runCheck();
        $this->assertFalse(Cache::has('wallet_alerts:low:startek'));

        $this->fakeStartekWallet('15000.00');
        $this->runCheck();

        $this->assertCount(2, $this->telegramMessages);
        $this->assertCount(2, $this->shipra->fresh()->notifications);
        $this->assertStringContainsString('₹15,000.00', $this->telegramMessages[1]['text']);
    }

    public function test_api_error_does_not_false_alert_and_does_not_block_the_other_wallet(): void
    {
        $this->replaceHttpFake(fn () => Http::response('upstream down', 500));
        $this->gateway->mode = 'rejected';

        $this->runCheck();

        $this->assertSame([], $this->telegramMessages);
        $this->assertAlertMessages([]);
        $this->assertFalse(Cache::has('wallet_alerts:low:startek'));
        $this->assertFalse(Cache::has('wallet_alerts:low:shiprocket'));

        $this->gateway->mode = 'accepted';
        $this->gateway->walletBalanceAmount = '412.50';
        $this->runCheck();

        $this->assertCount(1, $this->telegramMessages);
        $this->assertStringContainsString('Low Shiprocket Wallet Balance', $this->telegramMessages[0]['text']);
        $this->assertStringNotContainsString('Startek', $this->telegramMessages[0]['text']);

        $throwing = \Mockery::mock(ShiprocketGateway::class);
        $throwing->shouldReceive('getWalletBalance')->andThrow(new RuntimeException('Shiprocket timed out'));
        $this->app->instance(ShiprocketGateway::class, $throwing);
        $this->fakeStartekWallet('18450.00');
        $this->runCheck();

        $this->assertCount(2, $this->telegramMessages);
        $this->assertStringContainsString('Low Startek ACPL Wallet Balance', $this->telegramMessages[1]['text']);
        $this->assertStringContainsString('₹18,450.00', $this->telegramMessages[1]['text']);
    }

    public function test_schedule_runs_hourly_from_9_through_20_ist_when_enabled(): void
    {
        $event = collect(app(Schedule::class)->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'operations:check-low-wallet-balances'),
        );

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('0 9-20 * * *', $event->getExpression());
        $this->assertSame('Asia/Kolkata', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);

        config(['wallet_alerts.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Kolkata'));
        $this->assertTrue($event->isDue($this->app));
        $this->assertTrue($event->filtersPass($this->app));

        Carbon::setTestNow(Carbon::parse('2026-12-15 08:00:00', 'Asia/Kolkata'));
        $this->assertFalse($event->isDue($this->app));

        Carbon::setTestNow(Carbon::parse('2026-12-15 20:00:00', 'Asia/Kolkata'));
        $this->assertTrue($event->isDue($this->app));

        Carbon::setTestNow(Carbon::parse('2026-12-15 21:00:00', 'Asia/Kolkata'));
        $this->assertFalse($event->isDue($this->app));

        Carbon::setTestNow(Carbon::parse('2026-12-15 10:30:00', 'Asia/Kolkata'));
        $this->assertFalse($event->isDue($this->app));

        config(['wallet_alerts.enabled' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Kolkata'));
        $this->assertTrue($event->isDue($this->app));
        $this->assertFalse($event->filtersPass($this->app));
    }

    private function fakeStartekWallet(string $credit): void
    {
        $this->replaceHttpFake(function (Request $request) use ($credit) {
            $url = $request->url();
            if (str_contains($url, 'OemHome.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::loginPage(), 200);
            }
            if (str_contains($url, 'OemLogin.aspx') && $request->method() === 'POST') {
                return Http::response(AcplHtmlFixtures::homePage(), 200);
            }
            if (str_contains($url, 'OemSubscriptionExtension.aspx') && $request->method() === 'GET') {
                return Http::response(AcplHtmlFixtures::subscriptionWalletPage(credit: $credit), 200);
            }

            return Http::response('not found', 404);
        });
    }

    private function replaceHttpFake(\Closure $callback): void
    {
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake($callback);
    }

    private function runCheck(): string
    {
        $this->app->forgetInstance(StartekAcplWebFormsTransport::class);
        $this->app->forgetInstance(StartekAcplAdapterService::class);
        $this->app->forgetInstance(ShiprocketWalletBalanceReadService::class);
        $this->app->forgetInstance(WalletLowBalanceAlertService::class);

        $exit = Artisan::call('operations:check-low-wallet-balances');
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        return $output;
    }

    /**
     * @param  list<string>  $messages
     */
    private function assertAlertMessages(array $messages): void
    {
        $stored = $this->shipra->fresh()->notifications->pluck('data')->map(
            fn (array $data): string => (string) ($data['message'] ?? ''),
        )->all();

        $this->assertSame($messages, array_values($stored));
        $this->assertSame(
            count($messages) === 0 ? [] : array_fill(0, count($messages), WalletLowBalanceNotification::class),
            $this->shipra->notifications()->pluck('type')->all(),
        );
    }
}
