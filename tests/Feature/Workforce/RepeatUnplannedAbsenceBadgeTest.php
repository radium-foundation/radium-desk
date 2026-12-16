<?php

namespace Tests\Feature\Workforce;

use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Operations\TeamBroadcast\ShiftNoLoginTelegramService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RepeatUnplannedAbsenceBadgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 11:30:00', 'Asia/Kolkata'));
        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
        config([
            'workforce.leave_approver.email' => 'hr@radiumbox.com',
            'team_telegram_broadcasts.no_login_enabled' => true,
            'team_telegram_broadcasts.no_login_excluded_emails' => '',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_repeat_unplanned_absence_renders_and_is_noted_on_the_auto_leave_alert(): void
    {
        $hr = User::factory()->create([
            'name' => 'Shipra',
            'email' => 'hr@radiumbox.com',
        ]);
        $hr->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $repeat = $this->scheduledAgent('Repeat Agent');
        $once = $this->scheduledAgent('Once Agent');

        $this->autoLeave($repeat, '2026-12-02', submitted: true);
        $this->autoLeave($repeat, '2026-12-09', submitted: true);
        $this->autoLeave($once, '2026-12-04', submitted: false);
        WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $repeat->id,
            'work_date' => '2026-12-11',
            'shift_start' => '10:00',
            'grace_minutes' => 10,
            'prior_incidents' => 2,
            'marked_at' => now(),
            'reversed_at' => now(),
            'reversal_reason' => 'present',
        ]);

        $this->actingAs($hr)
            ->get(route('workforce-management.members.show', [
                'user' => $repeat->id,
                'month' => '2026-12',
            ]))
            ->assertOk()
            ->assertSee('Repeat Unplanned Absence (2x)', false)
            ->assertSee('Medical')
            ->assertSee('Informed manager Yes')
            ->assertSee('Fever kept me home from the shift.')
            ->assertSee('Family Emergency')
            ->assertSee('Informed manager No');

        $attendance = $this->actingAs($hr)
            ->get(route('workforce-management.attendance.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertSee('Repeat Unplanned Absence (2x)', false)
            ->assertSee('Fever kept me home from the shift.')
            ->assertSee('Family Emergency');

        $this->assertGreaterThanOrEqual(1, substr_count($attendance->getContent(), 'Repeat Unplanned Absence (2x)'));
        $this->assertStringNotContainsString('Repeat Unplanned Absence (1x)', $attendance->getContent());

        $alert = app(ShiftNoLoginTelegramService::class)->run('2026-12-16', '2026-12-16 11:30:00', true);

        $this->assertNotEmpty($alert['messages']);
        $this->assertStringContainsString('• Repeat — Marked Auto Leave due to non-login', $alert['messages'][0]);
        $this->assertStringContainsString('Repeat Unplanned Absence (3x)', $alert['messages'][0]);
        $this->assertStringContainsString('Repeat Unplanned Absence (2x)', $alert['messages'][0]);
    }

    private function scheduledAgent(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'effective_from' => '2000-01-01',
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'weekly_off_days' => [0],
        ]);

        return $user;
    }

    private function autoLeave(User $user, string $workDate, bool $submitted): void
    {
        WorkforceAutoLeaveIncident::query()->create([
            'user_id' => $user->id,
            'work_date' => $workDate,
            'shift_start' => '10:00',
            'grace_minutes' => 20,
            'prior_incidents' => 0,
            'marked_at' => Carbon::parse($workDate.' 10:30:00', 'Asia/Kolkata'),
            'explanation_category' => $submitted ? ($workDate === '2026-12-02' ? 'medical' : 'family_emergency') : null,
            'explanation_text' => $submitted
                ? ($workDate === '2026-12-02'
                    ? 'Fever kept me home from the shift.'
                    : 'Family emergency kept me away from the desk.')
                : null,
            'informed_manager' => $submitted ? $workDate === '2026-12-02' : null,
            'informed_manager_name' => $submitted && $workDate === '2026-12-02' ? 'Shipra' : null,
            'explanation_submitted_at' => $submitted ? Carbon::parse($workDate.' 18:00:00', 'Asia/Kolkata') : null,
        ]);
    }
}
