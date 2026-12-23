<?php

namespace Tests\Feature\Todos;

use App\Enums\TodoPriority;
use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TodoMinimalPanelUiTest extends TestCase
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

    public function test_panel_list_uses_icon_actions_with_accessibility_and_routes(): void
    {
        $creator = $this->admin();
        $assignee = $this->agent();
        $openTodo = Todo::query()->create([
            'created_by' => $assignee->id,
            'assigned_to' => $assignee->id,
            'title' => 'Icon row open',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
            'due_at' => Carbon::parse('2026-08-09 15:00:00', 'Asia/Kolkata'),
        ]);
        $delegated = Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Icon row delegated',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
            'due_at' => Carbon::parse('2026-08-09 15:00:00', 'Asia/Kolkata'),
        ]);

        $html = $this->actingAs($assignee)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-todo-quick-add', $html);
        $this->assertStringContainsString('placeholder="Add a task..."', $html);
        $this->assertStringContainsString('todo-panel__segment', $html);
        $this->assertMatchesRegularExpression('/>All\s*</', $html);
        $this->assertMatchesRegularExpression('/>Overdue\s*</', $html);
        $this->assertMatchesRegularExpression('/>Today\s*</', $html);

        $this->assertStringContainsString('aria-label="Start task"', $html);
        $this->assertStringContainsString(route('todos.start', $openTodo), $html);

        $this->assertStringContainsString('aria-label="Snooze reminder"', $html);
        $this->assertStringContainsString(route('todos.snooze', $openTodo), $html);

        $this->assertStringNotContainsString('>Start<', $html);
        $this->assertStringNotContainsString('>Snooze<', $html);

        $managerHtml = $this->actingAs($creator)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('aria-label="Nudge assignee"', $managerHtml);
        $this->assertStringContainsString('title="Nudge assignee (sends Telegram)"', $managerHtml);
        $this->assertStringContainsString(route('todos.nudge', $delegated), $managerHtml);
        $this->assertStringNotContainsString('>Nudge<', $managerHtml);
    }

    public function test_self_assigned_tasks_render_self_instead_of_duplicate_names(): void
    {
        $user = User::factory()->create(['is_active' => true, 'name' => 'Dileep Sen']);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Todo::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'title' => 'My own task',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
        ]);

        $html = $this->actingAs($user)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('>Self<', $html);
        $this->assertStringNotContainsString('Dileep Sen → Dileep Sen', $html);
    }

    public function test_delegated_tasks_render_concise_creator_to_assignee_line(): void
    {
        $creator = User::factory()->create(['is_active' => true, 'name' => 'Ravi Kumar']);
        $creator->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $assignee = User::factory()->create(['is_active' => true, 'name' => 'Dileep Sen']);
        $assignee->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Todo::query()->create([
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'title' => 'Delegated concise',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
        ]);

        $html = $this->actingAs($creator)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Ravi → Dileep', $html);
    }

    public function test_overdue_row_uses_compact_duration_with_full_title_tooltip(): void
    {
        $user = $this->agent();
        Todo::query()->create([
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'title' => 'Late compact',
            'priority' => TodoPriority::Normal,
            'status' => TodoStatus::Open,
            'due_at' => Carbon::parse('2026-06-09 10:00:00', 'Asia/Kolkata'),
        ]);

        $html = $this->actingAs($user)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('todo-panel__due--overdue', $html);
        $this->assertStringContainsString('2 mo', $html);
        $this->assertStringContainsString('title="Overdue', $html);
        $this->assertStringNotContainsString('>Overdue ', $html);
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
}