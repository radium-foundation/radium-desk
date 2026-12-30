<?php

namespace Tests\Feature\Workforce;

use App\Enums\LeaveDuration;
use App\Enums\LeaveRequestStatus;
use App\Models\User;
use App\Services\Operations\LeaveRequestAmendmentService;
use App\Services\Operations\LeaveRequestService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeavePolicyAmendmentHalfDayManageTest extends TestCase
{
    use RefreshDatabase;

    private const THURSDAY = '2026-08-06';

    private LeaveRequestService $leaveService;

    private LeaveRequestAmendmentService $amendmentService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->leaveService = app(LeaveRequestService::class);
        $this->amendmentService = app(LeaveRequestAmendmentService::class);

        Carbon::setTestNow(Carbon::parse('2026-08-04 10:00:00', 'Asia/Kolkata'));

        config([
            'leave_policy.coverage.triad_emails' => [],
            'leave_policy.coverage.admin_pair_emails' => [],
            'leave_policy.coverage.support_max_one_emails' => [
                'support-one@test.com',
                'support-two@test.com',
            ],
            'leave_policy.coverage.mumbai_pair_emails' => [],
            'leave_policy.auto_approval.enabled' => true,
            'workforce.leave_approver.email' => 'manager@test.com',
        ]);

        foreach (['support-one@test.com', 'support-two@test.com'] as $email) {
            User::factory()->create(['email' => $email, 'is_active' => true])
                ->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_hr_can_change_approved_manual_exception_full_day_to_half_day_despite_coverage_peer(): void
    {
        $manager = User::factory()->create(['email' => 'manager@test.com', 'is_active' => true]);
        $manager->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        $first = User::query()->where('email', 'support-one@test.com')->firstOrFail();
        $second = User::query()->where('email', 'support-two@test.com')->firstOrFail();

        $this->leaveService->submit($first, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'First on leave',
        ]);

        $exceptionLeave = $this->leaveService->submit($second, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Manual exception',
            'manual_exception' => true,
        ]);
        $this->assertSame(LeaveRequestStatus::Pending, $exceptionLeave->status);

        $approved = $this->leaveService->approve($exceptionLeave, $manager, 'Override coverage', [
            'authorized_override' => true,
            'authorized_override_reason' => 'Medical exception',
        ]);
        $this->assertTrue($approved->is_manual_exception);
        $this->assertSame(LeaveDuration::FullDay, $approved->duration);

        $this->amendmentService->manageDateChange($manager, $approved->fresh(), [
            'proposed_start_date' => self::THURSDAY,
            'proposed_end_date' => self::THURSDAY,
            'proposed_duration' => LeaveDuration::HalfDay->value,
            'half_day_exception' => true,
            'reason' => 'Only needed half day',
            'review_notes' => 'HR half-day exception',
        ]);

        $approved->refresh();
        $this->assertSame(LeaveDuration::HalfDay, $approved->duration);
        $this->assertTrue($approved->is_half_day_exception);
    }
}
