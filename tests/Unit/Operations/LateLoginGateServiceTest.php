<?php

namespace Tests\Unit\Operations;

use App\Enums\LateLoginBlockTrigger;
use App\Models\LateLoginUnblock;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Notifications\LateLoginGateNotification;
use App\Services\Operations\LateLoginGateService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LateLoginGateServiceTest extends TestCase
{
    use RefreshDatabase;

    private LateLoginGateService $gate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        $this->gate = app(LateLoginGateService::class);
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:16:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_kill_switch_allows_a_login_that_would_otherwise_block(): void
    {
        config(['presence.late_login_block_enabled' => false]);
        $agent = $this->scheduledAgent();

        $decision = $this->gate->evaluate($agent, Carbon::parse('2026-12-09 10:00:00', 'Asia/Kolkata'));

        $this->assertFalse($decision->blocked);
        $this->assertDatabaseCount('late_login_unblocks', 0);
    }

    public function test_support_specialist_and_explicit_permission_are_exempt(): void
    {
        $specialist = $this->scheduledAgent('specialist@example.com', RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        $permitted = $this->scheduledAgent('permitted@example.com');
        $permitted->givePermissionTo(RolePermissionSeeder::PERMISSION_LATE_LOGIN_UNBLOCK);

        $at = Carbon::parse('2026-12-09 10:00:00', 'Asia/Kolkata');

        $this->assertFalse($this->gate->evaluate($specialist, $at)->blocked);
        $this->assertFalse($this->gate->evaluate($permitted->fresh(), $at)->blocked);
        $this->assertDatabaseCount('late_login_unblocks', 0);
    }

    public function test_thirty_minutes_on_the_fifth_late_day_uses_the_severe_trigger(): void
    {
        $agent = $this->scheduledAgent();
        $this->seedPriorLateDays($agent, 4);

        $decision = $this->gate->evaluate($agent, Carbon::parse('2026-12-09 09:30:00', 'Asia/Kolkata'));

        $this->assertTrue($decision->blocked);
        $this->assertDatabaseHas('late_login_unblocks', [
            'user_id' => $agent->id,
            'trigger_type' => LateLoginBlockTrigger::Severe30->value,
            'monthly_late_count' => 5,
            'minutes_late' => 30,
        ]);
    }

    public function test_warning_copy_uses_the_configured_repeat_threshold(): void
    {
        $agent = $this->scheduledAgent();
        $shipra = User::factory()->create([
            'is_active' => true,
            'email' => 'shipra@radiumbox.com',
        ]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        $this->seedPriorLateDays($agent, 3);
        $at = Carbon::parse('2026-12-09 09:20:00', 'Asia/Kolkata');

        $decision = $this->gate->evaluate($agent, $at);
        $this->gate->evaluate($agent, $at);

        $this->assertFalse($decision->blocked);
        $this->assertSame(
            '4th late login this month — your next late login over 15 minutes will require Shipra\'s unblock',
            $decision->warningMessage,
        );
        $this->assertSame(0, LateLoginUnblock::query()->count());
        Notification::assertSentToTimes($agent, LateLoginGateNotification::class, 1);
        Notification::assertNotSentTo($shipra, LateLoginGateNotification::class);
    }

    public function test_operations_admin_can_unblock_and_an_agent_cannot(): void
    {
        $agent = $this->scheduledAgent();
        $shipra = User::factory()->create(['is_active' => true]);
        $shipra->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        $this->assertTrue($this->gate->canUnblock($shipra));
        $this->assertFalse($this->gate->canUnblock($agent));
    }

    private function scheduledAgent(string $email = 'agent@example.com', string $role = RolePermissionSeeder::ROLE_AGENT): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'email' => $email,
            'name' => 'Gate Agent',
        ]);
        $user->assignRole($role);
        TeamMemberWorkSchedule::query()->create([
            'user_id' => $user->id,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
            'weekly_off_days' => [Carbon::SUNDAY],
            'effective_from' => '2000-01-01',
        ]);

        return $user->fresh();
    }

    private function seedPriorLateDays(User $user, int $count): void
    {
        $dates = ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'];

        foreach (array_slice($dates, 0, $count) as $date) {
            WorkforceAttendanceDay::query()->create([
                'user_id' => $user->id,
                'work_date' => $date,
                'status' => 'late',
                'calendar_status' => 'working',
                'is_working_day' => true,
                'is_company_holiday' => false,
                'is_on_leave' => false,
                'has_schedule' => true,
                'minutes_late' => 20,
                'computed_at' => now(),
                'source_version' => 1,
            ]);
        }
    }
}
