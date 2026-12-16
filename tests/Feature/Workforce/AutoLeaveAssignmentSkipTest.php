<?php

namespace Tests\Feature\Workforce;

use App\Data\Assignment\SupportAssignmentRequest;
use App\Enums\Assignment\AssignmentTrigger;
use App\Enums\TeamAvailabilityStatus;
use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Assignment\ReadyQueueAdminAssignmentService;
use App\Services\Assignment\SupportAssignmentEngine;
use App\Services\Assignment\UniversalAssignmentEngine;
use App\Services\Operations\PresenceEngineService;
use App\Services\Operations\SmartAssignmentService;
use App\Services\ServiceCaseAssignmentService;
use App\Services\SettingService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Cases\CreatesOpenServiceCase;
use Tests\TestCase;

class AutoLeaveAssignmentSkipTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 11:00:00', 'Asia/Kolkata'));
        $this->seedDeskRoles();
        $this->seed(SettingsSeeder::class);
        config([
            'service_case_assignment.round_robin_enabled' => true,
            'service_case_assignment.automation_grace_period_enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_auto_assignment_skips_an_agent_on_active_auto_leave_and_includes_them_after_reversal(): void
    {
        $absent = $this->loggedInAgent('Absent Agent');
        $cover = $this->loggedInAgent('Cover Agent');
        $this->markAutoLeave($absent, '2026-12-16');

        $supportIds = array_map(
            static fn (User $user): int => $user->id,
            app(ServiceCaseAssignmentService::class)->activeSupportAgents(now()),
        );
        $smartIds = array_map(
            static fn (User $user): int => $user->id,
            app(SmartAssignmentService::class)->eligibleCandidates(now()),
        );

        $this->assertNotContains($absent->id, $supportIds);
        $this->assertContains($cover->id, $supportIds);
        $this->assertNotContains($absent->id, $smartIds);
        $this->assertContains($cover->id, $smartIds);

        $actor = User::factory()->create();
        [, $incident] = $this->openCase($actor);
        $assigned = app(UniversalAssignmentEngine::class)->assignForUnassignedIntake($incident, $actor, now());

        $this->assertSame($cover->id, $assigned->assigned_to_user_id);

        $engineAssigned = app(SupportAssignmentEngine::class)->assign(new SupportAssignmentRequest(
            incident: $this->openCase($actor)[1],
            actor: $actor,
            trigger: AssignmentTrigger::CommunicationIntake,
        ));
        $this->assertNotSame($absent->id, $engineAssigned->incident->assigned_to_user_id);

        WorkforceAutoLeaveIncident::query()
            ->where('user_id', $absent->id)
            ->update([
                'reversed_at' => now(),
                'reversal_reason' => 'hr_present',
            ]);

        $restored = array_map(
            static fn (User $user): int => $user->id,
            app(ServiceCaseAssignmentService::class)->activeSupportAgents(now()),
        );

        $this->assertContains($absent->id, $restored);
        $this->assertContains($cover->id, $restored);
    }

    public function test_ready_queue_admin_on_auto_leave_is_skipped_until_the_incident_is_reversed(): void
    {
        $absent = User::factory()->create([
            'name' => 'Absent Admin',
            'is_active' => true,
        ]);
        $absent->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $cover = User::factory()->create([
            'name' => 'Cover Admin',
            'is_active' => true,
        ]);
        $cover->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        app(SettingService::class)->setMany([
            'assignment.timezone' => 'Asia/Kolkata',
            'assignment.day_shift_start' => '09:00',
            'assignment.day_shift_end' => '18:30',
            'assignment.day_shift_admin_user_id' => $absent->id,
            'assignment.fallback_admin_1_user_id' => $cover->id,
            'assignment.fallback_admin_2_user_id' => 0,
        ]);

        $this->markAutoLeave($absent, '2026-12-16');

        $readyQueue = app(ReadyQueueAdminAssignmentService::class);

        $this->assertSame($cover->id, $readyQueue->resolveEligibleAdmin(now())?->id);
        $this->assertFalse($readyQueue->isEligibleReadyQueueAdmin($absent, now()));

        WorkforceAutoLeaveIncident::query()->where('user_id', $absent->id)->update([
            'reversed_at' => now(),
        ]);

        $this->assertSame($absent->id, $readyQueue->resolveEligibleAdmin(now())?->id);
        $this->assertTrue($readyQueue->isEligibleReadyQueueAdmin($absent->fresh(), now()));
    }

    private function loggedInAgent(string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_active' => true,
            'availability_status' => TeamAvailabilityStatus::Available,
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        app(PresenceEngineService::class)->startSession($user, now());

        return $user->fresh();
    }

    private function markAutoLeave(User $user, string $workDate): void
    {
        WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'shift_start' => '10:00',
            'grace_minutes' => 20,
            'prior_incidents' => 0,
            'marked_at' => now(),
        ]);
    }
}
