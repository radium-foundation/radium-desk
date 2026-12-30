<?php

namespace Tests\Feature\Workforce;

use App\Enums\LeaveApprovalSource;
use App\Enums\LeaveRequestStatus;
use App\Enums\WorkforceAuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Operations\LeaveRequestService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeavePolicySupportMumbaiCoverageTest extends TestCase
{
    use RefreshDatabase;

    private const THURSDAY = '2026-08-06';

    /** @var list<string> */
    private const SUPPORT_EMAILS = [
        'support-one@test.com',
        'support-two@test.com',
        'support-three@test.com',
        'support-four@test.com',
        'sushant@test.com',
    ];

    private LeaveRequestService $leaveService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->leaveService = app(LeaveRequestService::class);

        Carbon::setTestNow(Carbon::parse('2026-08-04 10:00:00', 'Asia/Kolkata'));

        config([
            'leave_policy.coverage.triad_emails' => [
                'triad-one@test.com',
                'triad-two@test.com',
                'triad-three@test.com',
            ],
            'leave_policy.coverage.admin_pair_emails' => [],
            'leave_policy.coverage.support_max_one_emails' => self::SUPPORT_EMAILS,
            'leave_policy.coverage.mumbai_pair_emails' => [
                'abhinav@test.com',
                'sushant@test.com',
            ],
            'leave_policy.auto_approval.enabled' => true,
            'workforce.leave_approver.email' => 'shipra@radiumbox.com',
            'workforce_calendar.retroactive_leave_days' => 14,
        ]);

        User::factory()->create(['email' => 'shipra@radiumbox.com', 'is_active' => true])
            ->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        foreach (['triad-one@test.com', 'triad-two@test.com', 'triad-three@test.com'] as $email) {
            User::factory()->create(['email' => $email, 'is_active' => true]);
        }

        foreach (self::SUPPORT_EMAILS as $email) {
            $user = User::factory()->create(['email' => $email, 'is_active' => true]);
            $user->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        }

        User::factory()->create(['email' => 'abhinav@test.com', 'is_active' => true])
            ->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_support_first_member_auto_approves_on_thursday(): void
    {
        $first = User::query()->where('email', 'support-one@test.com')->firstOrFail();

        $leave = $this->leaveService->submit($first, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'First come',
        ]);

        $this->assertSame(LeaveRequestStatus::Approved, $leave->status);
    }

    public function test_support_second_member_same_day_rejected_with_coverage_message(): void
    {
        $first = User::query()->where('email', 'support-one@test.com')->firstOrFail();
        $second = User::query()->where('email', 'support-two@test.com')->firstOrFail();

        $this->leaveService->submit($first, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'First come',
        ]);

        try {
            $this->leaveService->submit($second, [
                'start_date' => self::THURSDAY,
                'end_date' => self::THURSDAY,
                'reason' => 'Second blocked',
            ]);
            $this->fail('Expected ValidationException for support coverage conflict.');
        } catch (ValidationException $exception) {
            $message = (string) data_get($exception->errors(), 'start_date.0', '');
            $this->assertStringContainsString('Support team coverage rule', $message);
            $this->assertStringContainsString(self::THURSDAY, $message);
        }
    }

    public function test_support_second_member_manual_exception_submits_pending_for_review(): void
    {
        $first = User::query()->where('email', 'support-one@test.com')->firstOrFail();
        $second = User::query()->where('email', 'support-two@test.com')->firstOrFail();

        $this->leaveService->submit($first, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'First come',
        ]);

        $exceptionLeave = $this->leaveService->submit($second, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Manual exception',
            'manual_exception' => true,
        ]);

        $this->assertSame(LeaveRequestStatus::Pending, $exceptionLeave->status);
        $this->assertTrue($exceptionLeave->is_manual_exception);
        $this->assertStringContainsString(
            'Support team coverage rule',
            (string) data_get($exceptionLeave->policy_metadata, 'coverage_conflict', ''),
        );
    }

    public function test_mumbai_abhinav_on_leave_blocks_sushant_auto_approval(): void
    {
        $abhinav = User::query()->where('email', 'abhinav@test.com')->firstOrFail();
        $sushant = User::query()->where('email', 'sushant@test.com')->firstOrFail();

        $this->leaveService->submit($abhinav, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Mumbai pair first',
        ]);

        try {
            $this->leaveService->submit($sushant, [
                'start_date' => self::THURSDAY,
                'end_date' => self::THURSDAY,
                'reason' => 'Blocked by Mumbai pair',
            ]);
            $this->fail('Expected ValidationException for Mumbai office coverage conflict.');
        } catch (ValidationException $exception) {
            $message = (string) data_get($exception->errors(), 'start_date.0', '');
            $this->assertStringContainsString('Mumbai office coverage rule', $message);
        }
    }

    public function test_sushant_on_leave_blocks_abhinav_and_other_support_members(): void
    {
        $sushant = User::query()->where('email', 'sushant@test.com')->firstOrFail();
        $abhinav = User::query()->where('email', 'abhinav@test.com')->firstOrFail();
        $otherSupport = User::query()->where('email', 'support-three@test.com')->firstOrFail();

        $this->leaveService->submit($sushant, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Sushant out',
        ]);

        foreach ([$abhinav, $otherSupport] as $blocked) {
            try {
                $this->leaveService->submit($blocked, [
                    'start_date' => self::THURSDAY,
                    'end_date' => self::THURSDAY,
                    'reason' => 'Should conflict',
                ]);
                $this->fail('Expected ValidationException for coverage conflict.');
            } catch (ValidationException $exception) {
                $message = (string) data_get($exception->errors(), 'start_date.0', '');
                $this->assertTrue(
                    str_contains($message, 'Mumbai office coverage rule')
                    || str_contains($message, 'Support team coverage rule'),
                    'Unexpected message: '.$message,
                );
            }
        }
    }

    public function test_support_coverage_blocks_normal_approve_but_authorized_override_succeeds(): void
    {
        $approver = User::query()->where('email', 'shipra@radiumbox.com')->firstOrFail();
        $first = User::query()->where('email', 'support-one@test.com')->firstOrFail();
        $second = User::query()->where('email', 'support-two@test.com')->firstOrFail();

        $this->leaveService->submit($first, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'First come',
        ]);

        $pending = $this->leaveService->submit($second, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'MEDICAL URGENCY',
            'manual_exception' => true,
        ]);

        $this->expectException(ValidationException::class);
        $this->leaveService->approve($pending, $approver, 'Coverage blocks standard approval');

        $overrideReason = 'Medical urgency — Support coverage exception authorized';
        $approved = $this->leaveService->approve($pending, $approver, 'Shipra authorized override', [
            'authorized_override' => true,
            'authorized_override_reason' => $overrideReason,
        ]);

        $this->assertSame(LeaveRequestStatus::Approved, $approved->status);
        $this->assertSame(LeaveApprovalSource::AuthorizedOverride, $approved->approval_source);
        $this->assertTrue($approved->authorized_override);
        $this->assertSame($overrideReason, $approved->authorized_override_reason);

        $audit = AuditLog::query()
            ->where('auditable_id', $approved->id)
            ->where('event', WorkforceAuditEvent::LeaveApproved->value)
            ->first();

        $this->assertNotNull($audit);
        $this->assertTrue((bool) data_get($audit->new_values, 'authorized_override'));
        $this->assertSame($overrideReason, data_get($audit->new_values, 'authorized_override_reason'));
    }

    public function test_authorized_override_on_approve_requires_reason(): void
    {
        $approver = User::query()->where('email', 'shipra@radiumbox.com')->firstOrFail();
        $agent = User::query()->where('email', 'support-one@test.com')->firstOrFail();

        $pending = $this->leaveService->submit($agent, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Pending review',
            'manual_exception' => true,
        ]);

        $this->expectException(ValidationException::class);
        $this->leaveService->approve($pending, $approver, '', [
            'authorized_override' => true,
            'authorized_override_reason' => '',
        ]);
    }

    public function test_authorized_override_approve_uses_review_notes_when_override_reason_omitted(): void
    {
        $approver = User::query()->where('email', 'shipra@radiumbox.com')->firstOrFail();
        $first = User::query()->where('email', 'support-one@test.com')->firstOrFail();
        $second = User::query()->where('email', 'support-two@test.com')->firstOrFail();

        $this->leaveService->submit($first, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'First come',
        ]);

        $pending = $this->leaveService->submit($second, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'MEDICAL URGENCY',
            'manual_exception' => true,
        ]);

        $this->expectException(ValidationException::class);
        $this->leaveService->approve($pending, $approver, 'Coverage blocks standard approval');

        $reviewNotes = 'Medical urgency — notes-only override reason';
        $approved = $this->leaveService->approve($pending, $approver, $reviewNotes, [
            'authorized_override' => true,
        ]);

        $this->assertSame(LeaveRequestStatus::Approved, $approved->status);
        $this->assertSame($reviewNotes, $approved->authorized_override_reason);
        $this->assertSame($reviewNotes, $approved->review_notes);
    }

    public function test_authorized_override_can_approve_rejected_leave_request(): void
    {
        $approver = User::query()->where('email', 'shipra@radiumbox.com')->firstOrFail();
        $agent = User::query()->where('email', 'support-one@test.com')->firstOrFail();

        $pending = $this->leaveService->submit($agent, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Accidental rejection recovery',
            'manual_exception' => true,
        ]);

        $this->leaveService->reject($pending, $approver, 'Rejected in error');

        $approved = $this->leaveService->approve($pending->fresh(), $approver, 'Correcting accidental rejection', [
            'authorized_override' => true,
        ]);

        $this->assertSame(LeaveRequestStatus::Approved, $approved->status);
        $this->assertSame(LeaveApprovalSource::AuthorizedOverride, $approved->approval_source);
        $this->assertTrue($approved->authorized_override);

        $audit = AuditLog::query()
            ->where('auditable_id', $approved->id)
            ->where('event', WorkforceAuditEvent::LeaveApproved->value)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('rejected', data_get($audit->new_values, 'previous_status'));
    }

    public function test_normal_approve_fails_on_rejected_leave_request(): void
    {
        $approver = User::query()->where('email', 'shipra@radiumbox.com')->firstOrFail();
        $agent = User::query()->where('email', 'support-one@test.com')->firstOrFail();

        $pending = $this->leaveService->submit($agent, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Should stay rejected',
            'manual_exception' => true,
        ]);

        $this->leaveService->reject($pending, $approver, 'Rejected');

        $this->expectException(ValidationException::class);
        $this->leaveService->approve($pending->fresh(), $approver, 'Should not approve without override');
    }

    public function test_authorized_override_on_approve_requires_manage_permission(): void
    {
        config(['workforce.leave_approver.email' => 'reviewer-no-manage@test.com']);

        $reviewer = User::factory()->create([
            'email' => 'reviewer-no-manage@test.com',
            'is_active' => true,
        ]);
        $reviewer->givePermissionTo('leave-requests.review');

        $approverWithManage = User::query()->where('email', 'shipra@radiumbox.com')->firstOrFail();
        $agent = User::query()->where('email', 'support-one@test.com')->firstOrFail();

        $pending = $this->leaveService->submit($agent, [
            'start_date' => self::THURSDAY,
            'end_date' => self::THURSDAY,
            'reason' => 'Needs override',
            'manual_exception' => true,
        ]);

        $this->expectException(ValidationException::class);
        $this->leaveService->approve($pending, $reviewer, 'No manage permission', [
            'authorized_override' => true,
            'authorized_override_reason' => 'Should be rejected',
        ]);

        $this->assertFalse($reviewer->can('leave-requests.manage'));
        $this->assertTrue($approverWithManage->can('leave-requests.manage'));
    }
}
