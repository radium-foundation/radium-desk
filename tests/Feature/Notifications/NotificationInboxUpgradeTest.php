<?php

namespace Tests\Feature\Notifications;

use App\Enums\IncidentSource;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Notifications\HighPriorityServiceCaseNotification;
use App\Notifications\RefundRequestSubmittedNotification;
use App\Notifications\ServiceCaseAssignedNotification;
use App\Notifications\TransactionCompletedNotification;
use App\Services\IncidentReferenceService;
use App\Support\Notifications\NotificationCategoryMapper;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationInboxUpgradeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['notifications.minimal_in_app_mode' => false]);
        $this->withoutVite();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_mark_all_as_read_json_clears_unread_in_bulk(): void
    {
        $user = $this->createUserWithNotifications(unreadCount: 3);

        $this->assertSame(3, $user->unreadNotifications()->count());

        $this->actingAs($user)
            ->postJson(route('notifications.read-all'))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'unread_count' => 0,
            ]);

        $this->assertSame(0, $user->fresh()->unreadNotifications()->count());
    }

    public function test_mark_single_notification_read_json_returns_decremented_unread_count(): void
    {
        $user = $this->createUserWithNotifications(unreadCount: 2);

        $notificationId = $user->notifications()->whereNull('read_at')->oldest()->value('id');
        $this->assertNotNull($notificationId);

        $this->actingAs($user)
            ->postJson(route('notifications.read', $notificationId))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'unread_count' => 1,
            ]);

        $this->assertNotNull($user->notifications()->find($notificationId)?->read_at);
    }

    public function test_notifications_index_unread_filter_returns_only_unread_rows(): void
    {
        $user = $this->createUserWithNotifications(unreadCount: 2, readCount: 1);

        $this->actingAs($user)
            ->get(route('notifications.index', ['unread' => 1]))
            ->assertOk()
            ->assertViewHas('unreadOnly', true)
            ->assertSee('notification-list-item--unread', false);

        $response = $this->actingAs($user)->get(route('notifications.index', ['unread' => 1]));
        $this->assertSame(2, $response->viewData('notifications')->total());
    }

    public function test_notifications_index_category_filter_action_needed(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->seedNotificationOfType($user, RefundRequestSubmittedNotification::class, 'Refund submitted');
        $this->seedNotificationOfType($user, ServiceCaseAssignedNotification::class, 'Case assigned');
        $this->seedNotificationOfType($user, TransactionCompletedNotification::class, 'Transaction complete');

        $response = $this->actingAs($user)
            ->get(route('notifications.index', ['category' => NotificationCategoryMapper::CATEGORY_ACTION_NEEDED]))
            ->assertOk();

        $pageNotifications = $response->viewData('notifications');
        $this->assertSame(1, $pageNotifications->total());
        $this->assertSame(
            ['Refund submitted'],
            $pageNotifications->map(fn ($notification) => $notification->data['title'] ?? '')->values()->all(),
        );
    }

    public function test_notifications_index_exposes_category_unread_counts_in_one_view_payload(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->seedNotificationOfType($user, RefundRequestSubmittedNotification::class, 'Refund submitted');
        $this->seedNotificationOfType($user, ServiceCaseAssignedNotification::class, 'Case assigned');
        $this->seedNotificationOfType($user, TransactionCompletedNotification::class, 'System ping');

        $response = $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertViewHas('categoryUnreadCounts');

        /** @var array<string, int> $counts */
        $counts = $response->viewData('categoryUnreadCounts');

        $this->assertSame(3, $counts['all']);
        $this->assertSame(1, $counts[NotificationCategoryMapper::CATEGORY_ACTION_NEEDED]);
        $this->assertSame(1, $counts[NotificationCategoryMapper::CATEGORY_CASES_INBOX]);
        $this->assertSame(1, $counts[NotificationCategoryMapper::CATEGORY_OTHER]);
    }

    public function test_notifications_index_renders_date_group_headers_for_today_and_earlier(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        DB::table('notifications')->insert([
            'id' => (string) str()->uuid(),
            'type' => ServiceCaseAssignedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode([
                'title' => 'Today item',
                'message' => 'Today message',
                'url' => route('notifications.index'),
            ], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notifications')->insert([
            'id' => (string) str()->uuid(),
            'type' => ServiceCaseAssignedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode([
                'title' => 'Earlier item',
                'message' => 'Earlier message',
                'url' => route('notifications.index'),
            ], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('notif-inbox-date-header', false)
            ->assertSee('Today', false)
            ->assertSee('Earlier', false)
            ->assertSee('data-notifications-unread-pill', false)
            ->assertDontSee('>Open<', false);
    }

    public function test_notification_bell_preview_lists_unread_only(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->seedNotificationOfType($user, ServiceCaseAssignedNotification::class, 'Unread preview item');
        $this->seedNotificationOfType($user, TransactionCompletedNotification::class, 'Read preview item');
        $readId = $user->notifications()
            ->where('type', TransactionCompletedNotification::class)
            ->value('id');
        $user->notifications()->where('id', $readId)->update(['read_at' => now()]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Unread preview item', false)
            ->assertDontSee('Read preview item', false);
    }

    public function test_notification_bell_shows_mark_all_read_only_when_unread_exists(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->seedNotificationOfType($user, ServiceCaseAssignedNotification::class, 'Unread bell test');

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-notification-mark-all-read', false);

        $user->unreadNotifications()->update(['read_at' => now()]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-notification-mark-all-read', false);
    }

    private function createUserWithNotifications(int $unreadCount = 1, int $readCount = 0): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD-NOTIFY-'.uniqid('', true),
            'serial_number' => 'SN-NOTIFY',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Notification inbox test',
            'description' => 'Notification inbox test.',
            'status' => 'open',
            'created_by' => $user->id,
        ]);

        for ($i = 0; $i < $unreadCount; $i++) {
            $user->notify(new HighPriorityServiceCaseNotification($incident, $user));
        }

        for ($i = 0; $i < $readCount; $i++) {
            $user->notify(new ServiceCaseAssignedNotification($incident, $user));
        }

        if ($readCount > 0) {
            $user->notifications()->latest()->limit($readCount)->update(['read_at' => now()]);
        }

        return $user->fresh();
    }

    private function seedNotificationOfType(User $user, string $notificationClass, string $title): void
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