<?php

namespace Tests\Feature\Todos;

use App\Enums\TodoPriority;
use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TodoAssignedNotification;
use App\Support\Notifications\NotificationCategoryMapper;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TodoUpgradeP17Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        Carbon::setTestNow(Carbon::parse('2026-08-09 10:00:00', 'Asia/Kolkata'));
        config(['app.timezone' => 'Asia/Kolkata']);
    }

    public function test_null_due_tasks_sort_after_overdue_and_dated_open_tasks(): void
    {
        $user = $this->agent();

        $this->makeTodo($user, 'Undated task', null);
        $this->makeTodo($user, 'Future dated', Carbon::parse('2026-08-12 12:00:00', 'Asia/Kolkata'));
        $this->makeTodo($user, 'Overdue task', Carbon::parse('2026-08-08 09:00:00', 'Asia/Kolkata'));

        $response = $this->actingAs($user)
            ->get(route('todos.index'))
            ->assertOk();

        $titles = $response->viewData('todos')->getCollection()->pluck('title')->values()->all();

        $this->assertSame(
            ['Overdue task', 'Future dated', 'Undated task'],
            array_slice($titles, 0, 3),
        );
    }

    public function test_create_assigned_to_other_user_sends_todo_assigned_notification(): void
    {
        Notification::fake();

        $creator = $this->admin();
        $assignee = $this->agent();

        $this->actingAs($creator)->post(route('todos.store'), [
            'title' => 'Delegated task',
            'priority' => TodoPriority::Normal->value,
            'assigned_to' => $assignee->id,
        ])->assertRedirect();

        Notification::assertSentTo($assignee, TodoAssignedNotification::class);
        Notification::assertNotSentTo($creator, TodoAssignedNotification::class);
    }

    public function test_create_assigned_to_self_does_not_send_notification(): void
    {
        Notification::fake();

        $agent = $this->agent();

        $this->actingAs($agent)->post(route('todos.store'), [
            'title' => 'Personal task',
            'priority' => TodoPriority::Normal->value,
        ])->assertRedirect();

        Notification::assertNothingSent();
    }

    public function test_reassign_sends_todo_assigned_notification_to_new_assignee(): void
    {
        Notification::fake();

        $admin = $this->admin();
        $first = $this->agent();
        $second = User::factory()->create(['is_active' => true]);
        $second->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $todo = Todo::query()->create([
            'created_by' => $admin->id,
            'assigned_to' => $first->id,
            'title' => 'Reassign me',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
        ]);

        $this->actingAs($admin)->post(route('todos.assign', $todo), [
            'assigned_to' => $second->id,
        ])->assertRedirect();

        Notification::assertSentTo($second, TodoAssignedNotification::class);
        Notification::assertNotSentTo($first, TodoAssignedNotification::class);
    }

    public function test_todo_assigned_notification_maps_to_action_needed_category(): void
    {
        $mapper = new NotificationCategoryMapper();

        $this->assertSame(
            NotificationCategoryMapper::CATEGORY_ACTION_NEEDED,
            $mapper->categoryForType(TodoAssignedNotification::class),
        );
    }

    public function test_due_overdue_and_today_filters_work(): void
    {
        $user = $this->agent();

        $this->makeTodo($user, 'Overdue one', Carbon::parse('2026-08-08 18:00:00', 'Asia/Kolkata'));
        $this->makeTodo($user, 'Due today', Carbon::parse('2026-08-09 17:00:00', 'Asia/Kolkata'));
        $this->makeTodo($user, 'No due date', null);

        $overdue = $this->actingAs($user)->get(route('todos.index', ['due' => 'overdue']));
        $this->assertSame(1, $overdue->viewData('todos')->total());
        $this->assertStringContainsString('Overdue one', $overdue->getContent());

        $today = $this->actingAs($user)->get(route('todos.index', ['due' => 'today']));
        $this->assertSame(1, $today->viewData('todos')->total());
        $this->assertStringContainsString('Due today', $today->getContent());
    }

    public function test_manager_assignee_filter_and_non_manager_bypass_blocked(): void
    {
        $admin = $this->admin();
        $agentA = $this->agent();
        $agentB = User::factory()->create(['is_active' => true, 'name' => 'Agent B Filter']);
        $agentB->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->makeTodo($agentA, 'Agent A task', null, $agentA);
        $this->makeTodo($agentB, 'Agent B task', null, $agentB);

        $managerView = $this->actingAs($admin)->get(route('todos.index', ['assignee_id' => $agentB->id]));
        $this->assertSame(1, $managerView->viewData('todos')->total());
        $this->assertStringContainsString('Agent B task', $managerView->getContent());

        $agentBypass = $this->actingAs($agentA)->get(route('todos.index', ['assignee_id' => $agentB->id]));
        $this->assertGreaterThanOrEqual(1, $agentBypass->viewData('todos')->total());
        $this->assertStringContainsString('Agent A task', $agentBypass->getContent());
    }

    public function test_quick_store_and_complete_return_panel_list_with_count_headers(): void
    {
        $user = $this->agent();

        $this->actingAs($user)
            ->post(route('todos.store'), [
                'title' => 'Quick panel task',
                'priority' => TodoPriority::Normal->value,
                'quick' => '1',
                'panel' => '1',
                'due_preset' => 'today',
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertHeader('X-Todo-Status', 'todo-created')
            ->assertHeader('X-Todo-Open-Count', '1')
            ->assertSee('data-todo-panel="list"', false)
            ->assertSee('Quick panel task');

        $todo = Todo::query()->where('title', 'Quick panel task')->firstOrFail();

        $this->actingAs($user)
            ->post(route('todos.complete', $todo), [
                'quick' => '1',
                'panel' => '1',
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertHeader('X-Todo-Status', 'todo-completed')
            ->assertHeader('X-Todo-Open-Count', '0')
            ->assertSee('data-todo-panel="list"', false);
    }

    public function test_navbar_shows_todo_badge_for_open_assigned_tasks(): void
    {
        $user = $this->agent();
        $this->makeTodo($user, 'Badge task', Carbon::parse('2026-08-08 09:00:00', 'Asia/Kolkata'), $user);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('todo-navbar-count-badge', false)
            ->assertSee('data-todo-navbar-badge', false);
    }

    public function test_navbar_todo_badge_matches_default_modal_open_mine_count(): void
    {
        $user = $this->agent();
        $this->makeTodo($user, 'Assigned to me', null, $user);
        $other = User::factory()->create(['is_active' => true]);
        $other->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $this->makeTodo($user, 'Created but assigned elsewhere', null, $other);

        $panel = $this->actingAs($user)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertHeader('X-Todo-Open-Count', '2');

        $this->assertSame(2, $panel->viewData('todos')->total());

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('topbar-icon-count-badge', false)
            ->assertSee('>2<', false);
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