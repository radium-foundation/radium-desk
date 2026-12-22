<?php

namespace Tests\Feature;

use App\Enums\AssignmentOrigin;
use App\Enums\IncidentSource;
use App\Enums\TeamAvailabilityStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Notifications\ServiceCaseAssignedNotification;
use App\Notifications\ServiceCaseReassignedNotification;
use App\Services\AutomationIdentityService;
use App\Services\IncidentReferenceService;
use App\Services\Operations\PresenceEngineService;
use App\Services\ServiceCaseAssignmentService;
use App\Services\SettingService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ServiceCaseAssignmentNotificationPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        config([
            'cashfree.system_user_email' => 'superadmin@radium.local',
            'automation.display_name' => 'Ira',
            'service_case_assignment.automation_grace_period_enabled' => false,
        ]);
    }

    public function test_auto_assigned_service_case_sends_no_desk_assignment_notification(): void
    {
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Kolkata'));

        User::factory()->create([
            'name' => 'Ravi Kumar',
            'first_name' => 'Ravi',
            'email' => 'superadmin@radium.local',
            'is_active' => true,
        ]);

        $systemUser = app(AutomationIdentityService::class)->systemUser();
        $agent = $this->createAvailableAgent('auto-assign-agent@test.com', 'Avinash Agent');
        $incident = $this->createOpenIncident();

        $result = app(ServiceCaseAssignmentService::class)->assignOnCreate($incident, $systemUser);

        $this->assertSame($agent->id, $result->assigned_to_user_id);
        $this->assertSame(AssignmentOrigin::Support, $result->assignment_origin);

        Notification::assertNotSentTo($agent, ServiceCaseAssignedNotification::class);
        Notification::assertNotSentTo($agent, ServiceCaseReassignedNotification::class);

        Carbon::setTestNow();
    }

    public function test_system_actor_assignment_notification_uses_ira_not_human_fallback_name(): void
    {
        $systemUser = User::factory()->create([
            'name' => 'Ravi Kumar',
            'first_name' => 'Ravi',
            'email' => 'superadmin@radium.local',
        ]);

        $assignee = User::factory()->create(['name' => 'Avinash Agent']);
        $incident = $this->createOpenIncident();

        $notification = new ServiceCaseAssignedNotification($incident, $systemUser);
        $payload = $notification->toArray($assignee);

        $this->assertStringContainsString('by Ira.', $payload['message']);
        $this->assertStringNotContainsString('by Ravi.', $payload['message']);
    }

    public function test_manual_reassignment_sends_notification_with_assigning_teammate_name(): void
    {
        Notification::fake();

        $kanchan = User::factory()->create([
            'name' => 'Kanchan Sharma',
            'first_name' => 'Kanchan',
            'email' => 'kanchan@radiumbox.com',
        ]);
        $kanchan->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $avinash = User::factory()->create([
            'name' => 'Avinash Jha',
            'first_name' => 'Avinash',
            'email' => 'avinash@radiumbox.com',
        ]);
        $avinash->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $otherAdmin = User::factory()->create([
            'name' => 'Shipra Kumari',
            'first_name' => 'Shipra',
            'email' => 'shipra@radiumbox.com',
        ]);
        $otherAdmin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $incident = $this->createOpenIncident();
        $incident->update(['assigned_to_user_id' => $otherAdmin->id]);

        app(ServiceCaseAssignmentService::class)->reassign($incident->fresh(), $avinash, $kanchan);

        Notification::assertSentTo(
            $avinash,
            ServiceCaseReassignedNotification::class,
            function (ServiceCaseReassignedNotification $notification) use ($avinash, $incident): bool {
                $payload = $notification->toArray($avinash);

                return str_contains($payload['message'], $incident->reference_no)
                    && str_contains($payload['message'], 'by Kanchan.');
            },
        );
    }

    private function createAvailableAgent(string $email, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
            'availability_updated_at' => now(),
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        app(PresenceEngineService::class)->startSession($user);

        return $user->fresh();
    }

    private function createOpenIncident(): Incident
    {
        $actor = User::factory()->create();

        $order = Order::query()->create([
            'order_id' => 'RD-P19-'.uniqid(),
            'serial_number' => 'SN-P19-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'P19 notification policy',
            'description' => 'P19 notification policy.',
            'status' => 'open',
            'created_by' => $actor->id,
        ]);
    }
}