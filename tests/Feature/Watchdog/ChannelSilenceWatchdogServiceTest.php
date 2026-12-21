<?php

namespace Tests\Feature\Watchdog;

use App\Enums\IncomingEmailMessageStatus;
use App\Models\BonvoiceCallEvent;
use App\Models\IncomingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChannelSilenceWatchdogServiceTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_CHAT = '900011';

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
            'watchdog.silence_baseline_days' => 35,
            'watchdog.whatsapp_mirror_enabled' => false,
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200),
        ]);

        $this->freezeBusinessMonday();
    }

    public function test_silence_alerts_when_inbound_is_zero_with_active_baseline(): void
    {
        $this->freezeBusinessMonday();
        $this->seedBonvoiceBaseline(4);
        $this->seedWhatsAppBaseline(6);
        $this->seedEmailBaseline(4);

        Artisan::call('watchdog:check-channels');

        Http::assertSentCount(3);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'BonVoice IVR silent'));
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'WhatsApp inbound silent'));
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'Email inbound silent'));
        $this->assertTelegramLinesFit();
    }

    public function test_silence_is_quiet_outside_business_hours_and_on_sunday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:15:00', 'Asia/Kolkata'));
        $this->seedBonvoiceBaseline(4);
        Artisan::call('watchdog:check-channels');
        Http::assertNothingSent();

        Carbon::setTestNow(Carbon::parse('2026-12-13 14:00:00', 'Asia/Kolkata'));
        $this->seedBonvoiceBaseline(4);
        Artisan::call('watchdog:check-channels');
        Http::assertNothingSent();
    }

    public function test_silence_alerts_once_then_recovers_once(): void
    {
        $this->freezeBusinessMonday();
        $this->seedBonvoiceBaseline(4);

        Artisan::call('watchdog:check-channels');
        Http::assertSentCount(1);

        Artisan::call('watchdog:check-channels');
        Http::assertSentCount(1);

        $this->seedBonvoiceCall(Carbon::parse('2026-12-14 13:40:00', 'Asia/Kolkata'));
        Artisan::call('watchdog:check-channels');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains((string) ($request->data()['text'] ?? ''), 'BonVoice IVR resumed'));

        Artisan::call('watchdog:check-channels');
        Http::assertSentCount(2);
    }

    public function test_dry_run_prints_without_sending_or_writing_cache(): void
    {
        $this->freezeBusinessMonday();
        $this->seedBonvoiceBaseline(4);

        $exit = Artisan::call('watchdog:check-channels', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('BonVoice IVR silent', $output);
        $this->assertStringContainsString('Dry-run only. No Telegram messages were sent.', $output);
        Http::assertNothingSent();
        $this->assertNull(Cache::get('watchdog:silence:bonvoice:alerted'));

        Artisan::call('watchdog:check-channels');
        Http::assertSentCount(1);
    }

    public function test_disabled_watchdog_skips_silently_without_dry_run(): void
    {
        config(['watchdog.enabled' => false]);
        $this->freezeBusinessMonday();
        $this->seedBonvoiceBaseline(4);

        $exit = Artisan::call('watchdog:check-channels');

        $this->assertSame(0, $exit);
        $this->assertSame('', trim(Artisan::output()));
        Http::assertNothingSent();
    }

    public function test_schedule_runs_every_fifteen_minutes_during_silence_hours(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'watchdog:check-channels'),
        );

        $this->freezeBusinessMonday();
        $this->assertNotNull($event);
        $this->assertSame('Asia/Kolkata', $event->timezone);
        $this->assertTrue($event->filtersPass(app()));

        config(['watchdog.enabled' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }

    private function freezeBusinessMonday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 14:00:00', 'Asia/Kolkata'));
    }

    private function seedBonvoiceBaseline(int $perDay): void
    {
        foreach ($this->priorMondays() as $monday) {
            for ($i = 0; $i < $perDay; $i++) {
                $this->seedBonvoiceCall(Carbon::parse($monday.' 13:20:00', 'Asia/Kolkata')->addMinutes($i));
            }
        }
    }

    private function seedWhatsAppBaseline(int $perDay): void
    {
        foreach ($this->priorMondays() as $monday) {
            for ($i = 0; $i < $perDay; $i++) {
                $this->seedWhatsAppInbound(Carbon::parse($monday.' 13:20:00', 'Asia/Kolkata')->addMinutes($i));
            }
        }
    }

    private function seedEmailBaseline(int $perDay): void
    {
        foreach ($this->priorMondays() as $monday) {
            for ($i = 0; $i < $perDay; $i++) {
                $this->seedEmail(Carbon::parse($monday.' 12:40:00', 'Asia/Kolkata')->addMinutes($i));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function priorMondays(): array
    {
        return ['2026-12-07', '2026-11-30', '2026-11-23', '2026-11-16', '2026-11-09'];
    }

    private function seedBonvoiceCall(Carbon $at): void
    {
        $n = $this->seq++;
        BonvoiceCallEvent::query()->create([
            'call_id' => 'silence-call-'.$n,
            'leg' => 'call',
            'customer_phone' => '98765000'.$n,
            'direction' => 'Inbound',
            'status' => 'ANSWERED',
            'started_at' => $at,
        ]);
    }

    private function seedWhatsAppInbound(Carbon $at): void
    {
        $n = $this->seq++;
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.silence.'.$n,
            'phone_number_id' => '100',
            'wa_id' => '91980000'.$n,
            'customer_phone' => '980000'.$n,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need help',
            'media_status' => 'none',
            'sent_at' => $at,
        ]);
        $message->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
    }

    private function seedEmail(Carbon $at): void
    {
        $n = $this->seq++;
        IncomingEmailMessage::query()->create([
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'silence-mail-'.$n,
            'from_email' => 'customer'.$n.'@example.com',
            'subject' => 'Help',
            'preview' => 'Need help',
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'received_at' => $at,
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
