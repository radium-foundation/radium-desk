<?php

namespace Tests\Unit\Notifications;

use App\Channels\UserTelegramChannel;
use App\Data\Telegram\TelegramSendResult;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TodoCompletedNotification;
use App\Services\Telegram\TelegramBotService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TodoCompletedTelegramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'todos.telegram_enabled' => true,
            'services.telegram.bot_token' => 'test-bot-token',
        ]);
        $this->enableTelegramNotifications(true);
    }

    public function test_todo_completed_notification_escapes_html_and_uses_html_parse_mode(): void
    {
        $creator = User::factory()->create([
            'telegram_chat_id' => '99887766',
            'telegram_notifications_enabled' => true,
        ]);
        $creator->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $assignee = User::factory()->create(['name' => 'A & B <script>']);
        $assignee->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Fix <portal> & pay',
            'status' => 'completed',
            'completion_note' => 'Done & noted <ok>',
        ]);

        $notification = new TodoCompletedNotification($todo, $assignee);
        $message = $notification->toUserTelegram($creator);

        $this->assertSame('HTML', $notification->userTelegramParseMode());
        $this->assertStringContainsString('✅ <b>To-Do Completed</b> · #'.$todo->id, $message);
        $this->assertStringContainsString('<b>Fix &lt;portal&gt; &amp; pay</b>', $message);
        $this->assertStringContainsString('👤 <b>By:</b> A &amp; B &lt;script&gt;', $message);
        $this->assertStringContainsString('📝 <b>Note:</b> Done &amp; noted &lt;ok&gt;', $message);
        $this->assertStringContainsString('<a href="', $message);
        $this->assertStringContainsString('Open To-Do →</a>', $message);

        $telegram = \Mockery::mock(TelegramBotService::class);
        $telegram->shouldReceive('sendMessage')
            ->once()
            ->withArgs(function (string $chatId, string $text, ?array $entities, ?string $parseMode) use ($creator, $message): bool {
                return $chatId === (string) $creator->telegram_chat_id
                    && $text === $message
                    && $entities === null
                    && $parseMode === 'HTML';
            })
            ->andReturn(TelegramSendResult::success());

        $this->app->instance(TelegramBotService::class, $telegram);

        app(UserTelegramChannel::class)->send($creator, $notification);
    }
}
