<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Notifications\NewEmailReceivedNotification;
use App\Notifications\RefundRequestSubmittedNotification;
use App\Notifications\TodoAssignedNotification;
use App\Support\Notifications\NotificationCategoryMapper;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationPollCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_poll_new_notifications_include_category_for_action_needed_and_cases_inbox(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $since = now()->subSecond()->toIso8601String();

        $this->seedNotificationRow($user, TodoAssignedNotification::class, 'To-Do Assigned');
        $this->seedNotificationRow($user, RefundRequestSubmittedNotification::class, 'Refund Request Submitted');
        $this->seedNotificationRow($user, NewEmailReceivedNotification::class, 'New Email Received');

        $response = $this->actingAs($user)
            ->getJson(route('notifications.poll', ['since' => $since]))
            ->assertOk()
            ->assertJsonCount(3, 'new_notifications');

        $categoriesByTitle = collect($response->json('new_notifications'))
            ->mapWithKeys(fn (array $item) => [$item['title'] => $item['category']])
            ->all();

        $this->assertSame(NotificationCategoryMapper::CATEGORY_ACTION_NEEDED, $categoriesByTitle['To-Do Assigned']);
        $this->assertSame(NotificationCategoryMapper::CATEGORY_ACTION_NEEDED, $categoriesByTitle['Refund Request Submitted']);
        $this->assertSame(NotificationCategoryMapper::CATEGORY_CASES_INBOX, $categoriesByTitle['New Email Received']);
    }

    private function seedNotificationRow(User $user, string $notificationClass, string $title): void
    {
        DB::table('notifications')->insert([
            'id' => (string) str()->uuid(),
            'type' => $notificationClass,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode([
                'title' => $title,
                'message' => 'Test message',
                'url' => route('notifications.index'),
            ], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}