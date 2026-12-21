<?php

namespace Tests\Feature\Operations;

use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\StaffMobileUsageDay;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeeklyMobileUsageTelegramTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_CHAT = '900001';

    private const ADMIN_CHAT = '800002';

    private const GROUP_CHAT = '-1001234567890';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->enableTelegramNotifications();

        config([
            'services.telegram.bot_token' => 'test-bot-token',
            'agent_performance_telegram.group_chat_id' => self::GROUP_CHAT,
            'agent_performance_telegram.group_enabled' => true,
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-07 09:30:00', 'Asia/Kolkata'));
    }

    public function test_zero_mobile_usage_skips_silently(): void
    {
        $this->owner();
        $this->admin();

        $exit = Artisan::call('operations:send-weekly-mobile-usage-telegram', [
            '--now' => '2026-12-07 09:30:00',
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame('', trim(Artisan::output()));
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_dry_run_formats_the_previous_week_without_sending(): void
    {
        $this->owner();
        $this->seedWeek();

        $exit = Artisan::call('operations:send-weekly-mobile-usage-telegram', [
            '--now' => '2026-12-07 09:30:00',
            '--dry-run' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Mobile Usage · 30 Nov–6 Dec\n\n<pre>\n#  Name       Log  Time Act\n1  Neha         3  2:00   8\n2  Aman         1  0:04   2\n</pre>\n\nLog Logins · Act Actions", $output);
        $this->assertStringNotContainsString('Old Week', $output);
        $this->assertStringNotContainsString('Next Monday', $output);
        $this->assertStringContainsString('Dry-run only. No Telegram messages were sent and no receipts were written.', $output);
        Http::assertNothingSent();
        $this->assertSame(0, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_send_goes_only_to_the_superadmin_dm_and_does_not_repeat(): void
    {
        $this->owner();
        $this->admin();
        $this->seedWeek();

        $exit = Artisan::call('operations:send-weekly-mobile-usage-telegram', [
            '--now' => '2026-12-07 09:30:00',
        ]);

        $this->assertSame(0, $exit);
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return ($body['chat_id'] ?? null) === self::OWNER_CHAT
                && ($body['parse_mode'] ?? null) === 'HTML'
                && str_contains((string) ($body['text'] ?? ''), '1  Neha         3  2:00   8')
                && str_contains((string) ($body['text'] ?? ''), '2  Aman         1  0:04   2')
                && str_contains((string) ($body['text'] ?? ''), '<pre>');
        });
        Http::assertNotSent(fn ($request): bool => ($request->data()['chat_id'] ?? null) === self::ADMIN_CHAT);
        Http::assertNotSent(fn ($request): bool => ($request->data()['chat_id'] ?? null) === self::GROUP_CHAT);

        $this->assertDatabaseHas('agent_performance_telegram_receipts', [
            'delivery_kind' => AgentPerformanceTelegramReceipt::KIND_WEEKLY_MOBILE_USAGE,
            'period' => 'weekly',
            'window_key' => '2026-11-30',
            'audience' => 'superadmin',
            'target_id' => self::OWNER_CHAT,
            'telegram_message_id' => '42',
        ]);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());

        $retry = Artisan::call('operations:send-weekly-mobile-usage-telegram', [
            '--now' => '2026-12-07 09:30:00',
        ]);

        $this->assertSame(0, $retry);
        $this->assertStringContainsString('Already sent.', Artisan::output());
        Http::assertSentCount(1);
        $this->assertSame(1, AgentPerformanceTelegramReceipt::query()->count());
    }

    public function test_schedule_is_monday_0930_ist(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'operations:send-weekly-mobile-usage-telegram'),
        );
        $group = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'operations:send-agent-performance-telegram --period=weekly'),
        );

        $this->assertNotNull($event);
        $this->assertNotNull($group);
        $this->assertSame('30 9 * * 1', $event->getExpression());
        $this->assertSame('30 9 * * 1', $group->getExpression());
        $this->assertSame('Asia/Kolkata', $event->timezone);
        $this->assertNotSame((string) $event->command, (string) $group->command);
        $this->assertNotSame($event->mutexName(), $group->mutexName());
    }

    private function seedWeek(): void
    {
        $neha = User::factory()->create(['name' => 'Neha Shah', 'is_active' => true]);
        $aman = User::factory()->create(['name' => 'Aman Roy', 'is_active' => true]);
        $old = User::factory()->create(['name' => 'Old Week', 'is_active' => true]);
        $next = User::factory()->create(['name' => 'Next Monday', 'is_active' => true]);

        $this->usage($neha, '2026-11-30', 2, 3600, 4);
        $this->usage($neha, '2026-12-06', 1, 3600, 4);
        $this->usage($aman, '2026-12-03', 1, 240, 2);
        $this->usage($old, '2026-11-29', 9, 99999, 9);
        $this->usage($next, '2026-12-07', 4, 5000, 4);
    }

    private function usage(User $user, string $date, int $logins, int $seconds, int $actions): void
    {
        StaffMobileUsageDay::query()->create([
            'user_id' => $user->id,
            'usage_date' => $date,
            'login_count' => $logins,
            'active_seconds' => $seconds,
            'action_count' => $actions,
            'last_signal_at' => Carbon::parse($date.' 12:00:00', 'Asia/Kolkata'),
        ]);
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

    private function admin(): User
    {
        $user = User::factory()->create([
            'name' => 'Ops Admin',
            'telegram_chat_id' => self::ADMIN_CHAT,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user;
    }
}
