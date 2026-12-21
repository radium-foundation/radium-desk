<?php

namespace Tests\Feature\Watchdog;

use App\Enums\CompanyHolidayType;
use App\Models\CompanyHoliday;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SilentBusinessWatchdogTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_CHAT = '900001';

    private int $orderSeq = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->enableTelegramNotifications();
        $this->owner();

        config([
            'services.telegram.bot_token' => 'test-bot-token',
            'watchdog.enabled' => true,
            'watchdog.baseline_days' => 7,
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200),
        ]);
    }

    public function test_disabled_watchdog_skips_silently_without_dry_run(): void
    {
        config(['watchdog.enabled' => false]);
        $this->seedWeekdayWindow('2026-12-14', '08:30:00', 10);
        $this->seedOrders('2026-12-14', '08:30:00', 1);

        $exit = Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '10:00',
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame('', trim(Artisan::output()));
        Http::assertNothingSent();
    }

    public function test_normal_weekday_volume_sends_zero_alerts(): void
    {
        $this->seedComparableWeekdays('2026-12-14', '08:30:00', 10);
        $this->seedOrders('2026-12-14', '08:30:00', 10);

        $exit = Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '10:00',
        ]);

        $this->assertSame(0, $exit);
        Http::assertNothingSent();
    }

    public function test_sunday_uses_quiet_day_baseline_and_does_not_false_alarm(): void
    {
        foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12'] as $weekday) {
            $this->seedOrders($weekday, '08:30:00', 20);
        }
        $this->seedOrders('2026-12-06', '08:30:00', 5);
        $this->seedOrders('2026-12-13', '08:30:00', 5);

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-13',
            '--window' => '10:00',
        ]);

        Http::assertNothingSent();
    }

    public function test_holiday_uses_quiet_day_baseline_and_does_not_false_alarm(): void
    {
        CompanyHoliday::query()->create([
            'holiday_date' => '2026-12-15',
            'name' => 'Desk holiday',
            'type' => CompanyHolidayType::Company,
        ]);
        CompanyHoliday::query()->create([
            'holiday_date' => '2026-12-08',
            'name' => 'Prior holiday',
            'type' => CompanyHolidayType::Company,
        ]);

        foreach (['2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-14'] as $weekday) {
            $this->seedOrders($weekday, '08:30:00', 20);
        }
        $this->seedOrders('2026-12-08', '08:30:00', 5);
        $this->seedOrders('2026-12-13', '08:30:00', 5);
        $this->seedOrders('2026-12-15', '08:30:00', 5);

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-15',
            '--window' => '10:00',
        ]);

        Http::assertNothingSent();
    }

    public function test_severe_drop_alerts_once_then_recovers_once(): void
    {
        $this->seedComparableWeekdays('2026-12-14', '08:30:00', 10);
        $this->seedComparableWeekdays('2026-12-14', '10:30:00', 10);
        $this->seedOrders('2026-12-14', '08:30:00', 2);

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '10:00',
        ]);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🔴 OD'));
        $this->assertTelegramLinesFit();

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '10:00',
        ]);
        Http::assertSentCount(1);

        $this->seedOrders('2026-12-14', '10:30:00', 8);
        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '12:00',
        ]);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🟢 OR'));

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '12:00',
        ]);
        Http::assertSentCount(2);
    }

    public function test_major_surge_and_product_surge_alert_once(): void
    {
        $this->seedComparableWeekdays('2026-12-14', '10:30:00', 10, 'RD Service');
        $this->seedOrders('2026-12-14', '10:30:00', 30, 'RD Service');

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '12:00',
        ]);

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $text = (string) ($request->data()['text'] ?? '');

            return str_contains($text, '📈 OS')
                && str_contains($text, '14 Dec 10–12h')
                && str_contains($text, 'All 30 (avg 10)')
                && str_contains($text, 'RD Service 30 (avg 10)');
        });
        $this->assertTelegramLinesFit();

        Artisan::call('watchdog:check-orders', [
            '--date' => '2026-12-14',
            '--window' => '12:00',
        ]);
        Http::assertSentCount(1);
    }

    public function test_site_health_two_strike_rule_and_recovery(): void
    {
        $radiumboxHits = 0;
        Http::fake(function ($request) use (&$radiumboxHits) {
            $url = $request->url();
            if (str_contains($url, 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200);
            }
            if (str_contains($url, 'radiumbox.com')) {
                $radiumboxHits++;

                return $radiumboxHits <= 3
                    ? Http::response('down', 500)
                    : Http::response('ok', 200);
            }

            return Http::response('ok', 200);
        });

        Artisan::call('watchdog:check-sites');
        $this->assertSame(0, $this->telegramSendCount());

        Artisan::call('watchdog:check-sites');
        $this->assertSame(1, $this->telegramSendCount());
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'Site down')
            && str_contains((string) ($request->data()['text'] ?? ''), 'radiumbox.com'));
        $this->assertTelegramLinesFit();

        Artisan::call('watchdog:check-sites');
        $this->assertSame(1, $this->telegramSendCount());

        Artisan::call('watchdog:check-sites');
        $this->assertSame(2, $this->telegramSendCount());
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'Site recovered')
            && str_contains((string) ($request->data()['text'] ?? ''), 'radiumbox.com'));
    }

    public function test_schedule_is_silent_unless_enabled(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);

        $orderEvents = collect($schedule->events())->filter(
            fn (Event $event): bool => str_contains((string) $event->command, 'watchdog:check-orders'),
        );
        $siteEvent = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'watchdog:check-sites'),
        );

        $this->assertCount(6, $orderEvents);
        $this->assertNotNull($siteEvent);
        $this->assertSame('Asia/Kolkata', $orderEvents->first()->timezone);
        $this->assertTrue($siteEvent->filtersPass(app()));

        config(['watchdog.enabled' => false]);
        $this->assertFalse($siteEvent->filtersPass(app()));
        $this->assertFalse($orderEvents->first()->filtersPass(app()));
    }

    private function seedComparableWeekdays(string $monday, string $time, int $count, string $product = 'RD Service'): void
    {
        $day = Carbon::parse($monday, 'Asia/Kolkata');
        for ($i = 1; $i <= 7; $i++) {
            $candidate = $day->copy()->subDays($i);
            if (! $candidate->isSunday()) {
                $this->seedOrders($candidate->toDateString(), $time, $count, $product);
            }
        }
    }

    private function seedWeekdayWindow(string $date, string $time, int $count): void
    {
        $this->seedComparableWeekdays($date, $time, $count);
    }

    private function seedOrders(string $date, string $time, int $count, string $product = 'RD Service'): void
    {
        $created = Carbon::parse($date.' '.$time, 'Asia/Kolkata');
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $n = $this->orderSeq++;
            $rows[] = [
                'order_id' => 'RD'.$n,
                'serial_number' => 'SN'.$n,
                'product_name' => $product,
                'device_model' => 'MFS 110',
                'status' => 'active',
                'created_at' => $created,
                'updated_at' => $created,
            ];
        }

        if ($rows !== []) {
            DB::table('orders')->insert($rows);
        }
    }

    private function owner(): User
    {
        $user = User::factory()->create([
            'name' => 'Owner',
            'telegram_chat_id' => self::OWNER_CHAT,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $user;
    }

    private function telegramSendCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains((string) $pair[0]->url(), 'api.telegram.org'))
            ->count();
    }

    private function assertTelegramLinesFit(): void
    {
        Http::assertSent(function ($request): bool {
            $text = (string) ($request->data()['text'] ?? '');
            if ($text === '') {
                return true;
            }
            foreach (explode("\n", $text) as $line) {
                if (mb_strlen($line) > 27) {
                    return false;
                }
            }

            return true;
        });
    }
}
