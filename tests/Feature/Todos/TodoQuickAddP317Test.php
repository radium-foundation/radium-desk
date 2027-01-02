<?php

namespace Tests\Feature\Todos;

use App\Enums\TodoPriority;
use App\Models\Todo;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TodoQuickAddP317Test extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_quick_store_next_week_preset_persists_next_monday_eleven_am(): void
    {
        $user = $this->admin();

        $this->actingAs($user)
            ->post(route('todos.store'), [
                'title' => 'Next week task',
                'priority' => TodoPriority::Normal->value,
                'quick' => '1',
                'panel' => '1',
                'due_preset' => 'next_week',
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();

        $todo = Todo::query()->where('title', 'Next week task')->firstOrFail();

        $this->assertSame(
            '2026-08-10 11:00:00',
            $todo->due_at?->timezone('Asia/Kolkata')->toDateTimeString(),
        );
    }

    public function test_quick_store_custom_due_at_persists_exact_timestamp(): void
    {
        $user = $this->admin();

        $this->actingAs($user)
            ->post(route('todos.store'), [
                'title' => 'Custom due task',
                'priority' => TodoPriority::Normal->value,
                'quick' => '1',
                'panel' => '1',
                'due_preset' => 'custom',
                'due_at' => '2026-08-14T16:30',
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();

        $todo = Todo::query()->where('title', 'Custom due task')->firstOrFail();

        $this->assertSame(
            '2026-08-14 16:30:00',
            $todo->due_at?->timezone('Asia/Kolkata')->toDateTimeString(),
        );
    }

    public function test_panel_quick_add_uses_first_names_and_omits_logged_in_user_from_assignee_list(): void
    {
        $manager = $this->admin();
        $manager->forceFill([
            'name' => 'Ravi',
            'first_name' => 'Ravi',
            'last_name' => '',
        ])->save();

        $peer = User::factory()->create([
            'name' => 'Abhinav Jha',
            'first_name' => 'Abhinav',
            'last_name' => 'Jha',
            'is_active' => true,
        ]);
        $peer->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $html = $this->actingAs($manager)
            ->get(route('todos.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('value="next_week"', $html);
        $this->assertStringContainsString('Custom date', $html);
        $this->assertStringContainsString('data-todo-quick-add-custom-due', $html);
        $this->assertStringContainsString('>Abhinav<', $html);
        $this->assertStringNotContainsString('Abhinav Jha', $html);

        preg_match_all('/<select[^>]*name="assigned_to"[^>]*>.*?<\/select>/s', $html, $assigneeSelects);
        $this->assertNotEmpty($assigneeSelects[0]);
        $assigneeSelect = $assigneeSelects[0][0];
        $this->assertStringNotContainsString('value="'.$manager->id.'"', $assigneeSelect);
        $this->assertStringContainsString('value="'.$peer->id.'"', $assigneeSelect);
    }

    private function admin(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        return $user->fresh(['roles']);
    }
}