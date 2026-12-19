<?php

namespace Tests\Feature\Todos;

use App\Enums\ReminderStatus;
use App\Enums\TodoPriority;
use App\Enums\TodoStatus;
use App\Models\Reminder;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TodoCompletedNotification;
use App\Notifications\TodoNudgedNotification;
use App\Services\Todos\TodoService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TodoAccountabilityAndTelegramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        Carbon::setTestNow(Carbon::parse('2026-08-09 10:00:00', 'Asia/Kolkata'));
        config([
            'app.timezone' => 'Asia/Kolkata',
            'services.telegram.bot_token' => 'test-bot-token',
        ]);
    }

    public function test_auto_reminder_created_when_due_at_set_without_remind_at(): void
    {
        $actor = $this->agent();
        $dueAt = Carbon::parse('2026-08-09 15:00:00', 'Asia/Kolkata');

        $todo = app(TodoService::class)->create($actor, [
            'title' => 'Auto remind',
            'due_at' => $dueAt,
        ]);

        $reminder = $todo->reminders()->where('status', ReminderStatus::Pending)->first();
        $this->assertNotNull($reminder);
        $this->assertTrue($reminder->remind_at?->equalTo(Carbon::parse('2026-08-09 14:00:00', 'Asia/Kolkata')));
    }

    public function test_quick_add_today_preset_creates_due_and_auto_reminder(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-09 09:00:00', 'Asia/Kolkata'));

        $actor = $this->agent();

        $this->actingAs($actor)
            ->post(route('todos.store'), [
                'title' => 'Today preset task',
                'due_preset' => 'today',
                'quick' => '1',
                'panel' => '1',
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertHeader('X-Todo-Status', 'todo-created');

        $todo = Todo::query()->where('title', 'Today preset task')->firstOrFail();
        $this->assertTrue($todo->due_at?->equalTo(Carbon::parse('2026-08-09 18:00:00', 'Asia/Kolkata')));

        $reminder = $todo->reminders()->where('status', ReminderStatus::Pending)->first();
        $this->assertNotNull($reminder);
        $this->assertTrue($reminder->remind_at?->equalTo(Carbon::parse('2026-08-09 10:00:00', 'Asia/Kolkata')));
    }

    public function test_start_sets_in_progress_and_started_at(): void
    {
        $actor = $this->agent();
        $todo = $this->makeTodo($actor, 'Start me', null);

        $updated = app(TodoService::class)->start($actor, $todo);

        $this->assertSame(TodoStatus::InProgress, $updated->status);
        $this->assertNotNull($updated->started_at);
        $this->assertDatabaseHas('audit_logs', ['event' => TodoService::EVENT_STARTED, 'auditable_id' => $todo->id]);
    }

    public function test_snooze_reschedules_pending_reminder(): void
    {
        $actor = $this->agent();
        $todo = app(TodoService::class)->create($actor, [
            'title' => 'Snooze me',
            'due_at' => Carbon::parse('2026-08-09 12:00:00', 'Asia/Kolkata'),
            'remind_at' => Carbon::parse('2026-08-09 11:00:00', 'Asia/Kolkata'),
        ]);

        $snoozed = app(TodoService::class)->snooze($actor, $todo, preset: '1h');

        $pending = $snoozed->reminders()->where('status', ReminderStatus::Pending)->first();
        $this->assertNotNull($pending);
        $this->assertTrue($pending->remind_at?->equalTo(Carbon::parse('2026-08-09 11:00:00', 'Asia/Kolkata')));
        $this->assertDatabaseHas('audit_logs', ['event' => TodoService::EVENT_SNOOZED, 'auditable_id' => $todo->id]);
    }

    public function test_delegated_high_completion_requires_note(): void
    {
        $creator = $this->admin();
        $assignee = $this->agent();
        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Delegated high',
            'priority' => TodoPriority::High,
            'status' => TodoStatus::Open,
        ]);

        try {
            app(TodoService::class)->complete($assignee, $todo);
            $this->fail('Expected validation failure for missing completion note.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('completion_note', $exception->errors());
        }
    }

    public function test_delegated_high_completion_notifies_creator(): void
    {
        Notification::fake();

        $creator = $this->admin();
        $assignee = $this->agent();
        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Delegated high done',
            'priority' => TodoPriority::High,
            'status' => TodoStatus::Open,
        ]);

        $completed = app(TodoService::class)->complete($assignee, $todo, 'Done with vendor follow-up');
        $this->assertSame('Done with vendor follow-up', $completed->completion_note);
        Notification::assertSentTo($creator, TodoCompletedNotification::class);
    }

    public function test_admin_nudge_respects_cooldown(): void
    {
        Notification::fake();

        $creator = $this->admin();
        $assignee = $this->agent();
        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Nudge target',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
        ]);

        app(TodoService::class)->nudge($creator, $todo);
        Notification::assertSentTo($assignee, TodoNudgedNotification::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(TodoService::class)->nudge($creator, $todo->fresh());
    }

    public function test_send_digests_skips_users_without_due_items(): void
    {
        config([
            'todos.digest_enabled' => true,
            'todos.telegram_enabled' => true,
        ]);
        $this->enableTelegramNotifications(true);
        Notification::fake();

        $user = $this->agent();
        $this->makeTodo($user, 'Future only', Carbon::parse('2026-08-12 12:00:00', 'Asia/Kolkata'), $user);

        Artisan::call('todos:send-digests');
        Notification::assertNothingSent();

        $this->makeTodo($user, 'Overdue one', Carbon::parse('2026-08-08 09:00:00', 'Asia/Kolkata'), $user);
        Artisan::call('todos:send-digests');
        Notification::assertSentTo($user, \App\Notifications\TodoDigestNotification::class);
    }

    public function test_check_escalations_is_idempotent(): void
    {
        config(['todos.escalation_enabled' => true]);
        Notification::fake();

        $creator = $this->admin();
        $assignee = $this->agent();
        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Unstarted urgent',
            'priority' => TodoPriority::Urgent,
            'status' => TodoStatus::Open,
        ]);
        $todo->forceFill([
            'created_at' => Carbon::parse('2026-08-09 04:00:00', 'Asia/Kolkata'),
        ])->save();

        Artisan::call('todos:check-escalations');
        $todo->refresh();
        $this->assertNotNull($todo->escalated_at);
        $this->assertDatabaseHas('audit_logs', ['event' => TodoService::EVENT_ESCALATED, 'auditable_id' => $todo->id]);

        Notification::fake();
        Artisan::call('todos:check-escalations');
        Notification::assertNothingSent();
    }

    public function test_telegram_failure_does_not_block_database_notification(): void
    {
        config(['todos.telegram_enabled' => true]);
        $this->enableTelegramNotifications(true);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'blocked'], 400),
        ]);

        $creator = $this->admin();
        $assignee = $this->agent();
        $assignee->forceFill([
            'telegram_chat_id' => '12345',
            'telegram_notifications_enabled' => true,
        ])->save();

        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Telegram path',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
        ]);

        $assignee->notify(new TodoNudgedNotification($todo, $creator));

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_telegram_channel_skipped_when_feature_flag_disabled(): void
    {
        config(['todos.telegram_enabled' => false]);
        $this->enableTelegramNotifications(true);

        Http::fake();

        $creator = $this->admin();
        $assignee = $this->agent();
        $assignee->forceFill([
            'telegram_chat_id' => '12345',
            'telegram_notifications_enabled' => true,
        ])->save();

        $todo = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Flag off',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
        ]);

        $notification = new TodoNudgedNotification($todo, $creator);
        $this->assertSame(['database'], $notification->via($assignee));

        $assignee->notify($notification);
        Http::assertNothingSent();
        $this->assertDatabaseCount('notifications', 1);
    }

    private function agent(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user;
    }

    private function makeTodo(User $creator, string $title, ?Carbon $dueAt, ?User $assignee = null): Todo
    {
        $assignee ??= $creator;

        return Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => $title,
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
            'due_at' => $dueAt,
        ]);
    }
}