<?php

namespace Tests\Feature\Watchdog;

use App\Enums\IncomingEmailDisposition;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Operations\PresenceEngineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReplyPendencyWatchdogServiceTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_CHAT = '900012';

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->enableTelegramNotifications();
        $this->owner();

        config([
            'services.telegram.bot_token' => 'test-bot-token',
            'watchdog.enabled' => true,
            'watchdog.whatsapp_mirror_enabled' => false,
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-14 14:00:00', 'Asia/Kolkata'));
    }

    public function test_warn_floor_alerts_yellow_and_red_floor_escalates(): void
    {
        $this->seedWhatsAppPending(15, 40);
        $this->seedEmailPending(15, 70);

        Artisan::call('watchdog:check-pendencies');

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🟡 💬 WA backlog'));
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🟡 ✉️ Mail backlog'));
        $this->assertTelegramLinesFit();

        $this->seedWhatsAppPending(10, 45);
        $this->seedEmailPending(10, 80);

        Artisan::call('watchdog:check-pendencies');

        Http::assertSentCount(4);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🔴 💬 WA backlog'));
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🔴 ✉️ Mail backlog'));
    }

    public function test_ignored_and_resolved_email_items_are_excluded(): void
    {
        $this->seedEmailPending(14, 90);
        $this->seedEmail(Carbon::parse('2026-12-14 12:00:00', 'Asia/Kolkata'), IncomingEmailMessageStatus::Ignored);
        $this->seedEmail(
            Carbon::parse('2026-12-14 12:00:00', 'Asia/Kolkata'),
            IncomingEmailMessageStatus::Linked,
            IncomingEmailDisposition::AutoProcessed,
        );
        $this->seedWhatsAppPending(14, 40);

        Artisan::call('watchdog:check-pendencies');

        Http::assertNothingSent();
    }

    public function test_cooldown_suppresses_repeat_alerts_until_backlog_worsens(): void
    {
        $this->seedWhatsAppPending(16, 40);

        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(1);

        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(1);

        $this->seedWhatsAppPending(8, 50);
        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '🔴 💬 WA backlog')
            || str_contains((string) ($request->data()['text'] ?? ''), '🟡 💬 WA backlog'));
    }

    public function test_recovery_alert_when_pending_drops_below_threshold(): void
    {
        $this->seedWhatsAppPending(16, 40);
        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(1);

        WhatsAppCloudMessage::query()->where('direction', 'inbound')->delete();
        $this->seedWhatsAppPending(8, 40);

        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), '💬 WA eased'));

        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(2);
    }

    public function test_whatsapp_and_email_older_than_lookback_window_are_excluded_from_pending(): void
    {
        $lookbackHours = 48;
        config([
            'watchdog.wa_pending_lookback_hours' => $lookbackHours,
            'watchdog.email_pending_lookback_hours' => $lookbackHours,
        ]);

        $this->seedWhatsAppPending(30, ($lookbackHours * 60) + 120);
        $this->seedEmailPending(30, ($lookbackHours * 60) + 120);

        $this->seedWhatsAppPending(14, 40);
        $this->seedEmailPending(14, 90);
        $this->seedWhatsAppPending(1, 20);

        Artisan::call('watchdog:check-pendencies');

        Http::assertNothingSent();
    }

    public function test_dry_run_prints_without_sending_or_writing_cache(): void
    {
        $this->seedWhatsAppPending(16, 40);

        $exit = Artisan::call('watchdog:check-pendencies', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('💬 WA backlog', $output);
        $this->assertStringContainsString('Dry-run only. No Telegram messages were sent.', $output);
        Http::assertNothingSent();
        $this->assertNull(Cache::get('watchdog:pendency:whatsapp'));

        Artisan::call('watchdog:check-pendencies');
        Http::assertSentCount(1);
    }

    public function test_disabled_watchdog_skips_silently_without_dry_run(): void
    {
        config(['watchdog.enabled' => false]);
        $this->seedWhatsAppPending(16, 40);

        $exit = Artisan::call('watchdog:check-pendencies');

        $this->assertSame(0, $exit);
        $this->assertSame('', trim(Artisan::output()));
        Http::assertNothingSent();
    }

    public function test_pendency_alerts_include_logged_in_on_duty_staff_without_duplicates(): void
    {
        config([
            'watchdog.pendency_staff_names' => ['Dileep', 'Abhinav'],
            'watchdog.pendency_staff_session_window_minutes' => 30,
        ]);

        $this->staffTelegramRecipient('Dileep', '800111');
        $this->staffTelegramRecipient('Abhinav', '800222', startSession: false);
        $this->seedWhatsAppPending(16, 40);

        Artisan::call('watchdog:check-pendencies');

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => (string) ($request->data()['chat_id'] ?? '') === self::OWNER_CHAT);
        Http::assertSent(fn ($request): bool => (string) ($request->data()['chat_id'] ?? '') === '800111');
        Http::assertSent(fn ($request): bool => (string) ($request->data()['chat_id'] ?? '') !== '800222');
    }

    public function test_schedule_runs_every_fifteen_minutes_during_pendency_hours(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'watchdog:check-pendencies'),
        );

        Carbon::setTestNow(Carbon::parse('2026-12-14 14:00:00', 'Asia/Kolkata'));
        $this->assertNotNull($event);
        $this->assertSame('Asia/Kolkata', $event->timezone);
        $this->assertTrue($event->filtersPass(app()));

        config(['watchdog.enabled' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }

    private function seedWhatsAppPending(int $count, int $ageMinutes): void
    {
        $at = now()->copy()->subMinutes($ageMinutes);
        for ($i = 0; $i < $count; $i++) {
            $n = $this->seq++;
            $message = WhatsAppCloudMessage::query()->create([
                'wamid' => 'wamid.pendency.'.$n,
                'phone_number_id' => '100',
                'wa_id' => '91970000'.$n,
                'customer_phone' => '970000'.$n,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Please help with my order',
                'media_status' => 'none',
            ]);
            $message->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }
    }

    private function seedEmailPending(int $count, int $ageMinutes): void
    {
        $at = now()->copy()->subMinutes($ageMinutes);
        for ($i = 0; $i < $count; $i++) {
            $this->seedEmail($at, IncomingEmailMessageStatus::NeedsReview);
        }
    }

    private function seedEmail(
        Carbon $at,
        IncomingEmailMessageStatus $status,
        ?IncomingEmailDisposition $disposition = null,
    ): void {
        $n = $this->seq++;
        IncomingEmailMessage::query()->create([
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'pendency-mail-'.$n,
            'from_email' => 'pending'.$n.'@example.com',
            'subject' => 'Need a reply',
            'preview' => 'Please reply',
            'status' => $status,
            'disposition' => $disposition,
            'received_at' => $at,
        ]);
    }

    private function staffTelegramRecipient(string $firstName, string $chatId, bool $startSession = true): User
    {
        $user = User::factory()->create([
            'name' => $firstName.' Agent',
            'first_name' => $firstName,
            'telegram_chat_id' => $chatId,
            'telegram_notifications_enabled' => true,
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:00:00',
            'short_break_count' => 2,
            'short_break_minutes' => 10,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);

        if ($startSession) {
            app(PresenceEngineService::class)->startSession($user->fresh(['workSchedule', 'roles']));
            DB::table('sessions')->insert([
                'id' => Str::random(40),
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test',
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ]);
        }

        return $user->fresh(['workSchedule', 'roles']);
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
