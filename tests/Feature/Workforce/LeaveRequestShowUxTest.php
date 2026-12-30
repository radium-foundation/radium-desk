<?php

namespace Tests\Feature\Workforce;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\Operations\LeaveRequestService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeaveRequestShowUxTest extends TestCase
{
    use RefreshDatabase;

    private LeaveRequestService $leaveService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->leaveService = app(LeaveRequestService::class);

        Carbon::setTestNow(Carbon::parse('2026-08-03 11:00:00', 'Asia/Kolkata'));
        config([
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
            'workforce_calendar.retroactive_leave_days' => 14,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_pending_leave_show_puts_details_above_collapsed_operational_impact(): void
    {
        $shipra = $this->createShipra();
        $agent = $this->createAgent('UX Agent');
        $this->createOpenCase($shipra, $agent);

        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-08-04',
            'end_date' => '2026-08-04',
            'reason' => 'UX leave',
        ]);
        $leave->forceFill(['requires_manual_review' => true])->save();

        $response = $this->actingAs($shipra)
            ->get(route('leave-requests.show', $leave))
            ->assertOk()
            ->assertSee('Manual review required')
            ->assertSee('Show full breakdown (13 items)')
            ->assertSee('Open service cases')
            ->assertSee('Approving leave will NOT automatically redistribute this work.');

        $html = $response->getContent();
        $detailsPos = strpos($html, 'Duration');
        $impactPos = strpos($html, 'Operational Impact Analysis');

        $this->assertNotFalse($detailsPos);
        $this->assertNotFalse($impactPos);
        $this->assertLessThan($impactPos, $detailsPos);
        $this->assertStringContainsString('<details>', $html);
    }

    public function test_approved_leave_hides_stale_manual_review_badge_and_redistribute_warning(): void
    {
        $shipra = $this->createShipra();
        $manager = $this->createLeaveManager();
        $agent = $this->createAgent('Approved UX Agent');
        $this->createOpenCase($shipra, $agent);

        $leave = $this->leaveService->submit($agent, [
            'start_date' => '2026-08-05',
            'end_date' => '2026-08-05',
            'reason' => 'Approved UX leave',
        ]);
        $leave->forceFill(['requires_manual_review' => true])->save();
        $leave = $this->leaveService->approve($leave->fresh(), $shipra, 'Approved for UX');

        $this->assertSame(LeaveRequestStatus::Approved, $leave->status);

        $this->actingAs($manager)
            ->get(route('leave-requests.show', $leave))
            ->assertOk()
            ->assertDontSee('Manual review required')
            ->assertDontSee('Approving leave will NOT automatically redistribute this work.')
            ->assertSee('Edit Dates')
            ->assertSee('Cancel Leave')
            ->assertSee('Update Leave')
            ->assertSee('name="proposed_start_date"', false)
            ->assertSee('name="proposed_end_date"', false);
    }

    private function createShipra(): User
    {
        $shipra = User::factory()->create([
            'email' => 'shipra@radiumbox.com',
            'name' => 'Shipra',
            'is_active' => true,
        ]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $shipra;
    }

    private function createLeaveManager(): User
    {
        $manager = User::factory()->create([
            'email' => 'hr-manager@radiumbox.com',
            'is_active' => true,
        ]);
        $manager->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        return $manager->fresh();
    }

    private function createAgent(string $name): User
    {
        $agent = User::factory()->create([
            'name' => $name,
            'is_active' => true,
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $agent;
    }

    private function createOpenCase(User $actor, User $assignee): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'RD-LUX-'.uniqid(),
            'serial_number' => 'SN-LUX-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Internal->value,
            'title' => 'Leave UX fixture',
            'description' => 'Leave UX fixture description.',
            'status' => IncidentStatus::Open->value,
            'created_by' => $actor->id,
            'assigned_to_user_id' => $assignee->id,
        ]);
    }
}
