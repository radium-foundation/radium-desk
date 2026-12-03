<?php

namespace Tests\Feature\Cases;

use App\Enums\BusinessHoldType;
use App\Enums\IncidentStatus;
use App\Enums\RefundStatus;
use App\Enums\ServiceCaseClosureSource;
use App\Models\BusinessHold;
use App\Models\Incident;
use App\Models\RefundRequest;
use App\Models\ServiceCaseClosureAttribution;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyBacklogCleanupCommandTest extends TestCase
{
    use CreatesOpenServiceCase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Asia/Kolkata'));
        config(['cashfree.system_user_email' => 'superadmin@radium.local']);
        $this->seedDeskRoles();
        $this->systemUser();
    }

    public function test_default_command_is_a_dry_run_with_zero_writes(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Legacy Owner');
        [, $old] = $this->openCase($agent, ['order_id' => 'RD-OLD'], ['assigned_to_user_id' => $agent->id]);
        [, $young] = $this->openCase($agent, ['order_id' => 'RD-YOUNG']);
        $this->age($old, now()->subDays(40));
        $this->age($young, now()->subDays(10));

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            $sql = ltrim(strtolower($query->sql));
            if (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete')) {
                $writes[] = $sql;
            }
        });

        $this->artisan('cases:legacy-backlog-cleanup')
            ->expectsOutputToContain('dry-run')
            ->expectsOutputToContain('eligible=1')
            ->assertSuccessful();

        $this->assertSame([], $writes);
        $this->assertSame(IncidentStatus::Open, $old->fresh()->status);
        $this->assertSame(0, ServiceCaseClosureAttribution::query()->count());
    }

    public function test_apply_requires_the_flag_and_then_closes_only_the_limited_minimum_age(): void
    {
        $agent = $this->staff(RolePermissionSeeder::ROLE_AGENT, 'Legacy Owner');
        [, $oldest] = $this->openCase($agent, ['order_id' => 'RD-1'], ['assigned_to_user_id' => $agent->id]);
        [, $middle] = $this->openCase($agent, ['order_id' => 'RD-2'], ['assigned_to_user_id' => $agent->id]);
        [, $young] = $this->openCase($agent, ['order_id' => 'RD-3'], ['assigned_to_user_id' => $agent->id]);
        [, $unassigned] = $this->openCase($agent, ['order_id' => 'RD-4']);
        [, $protected] = $this->openCase($agent, ['order_id' => 'RD-5'], ['assigned_to_user_id' => $agent->id]);
        $this->age($oldest, now()->subDays(50));
        $this->age($middle, now()->subDays(40));
        $this->age($young, now()->subDays(10));
        $this->age($unassigned, now()->subDays(35));
        $this->age($protected, now()->subDays(45));
        RefundRequest::query()->create([
            'order_id' => $protected->order_record_id,
            'incident_id' => $protected->id,
            'reference_no' => 'RR-LEGACY',
            'amount' => 25,
            'reason' => 'Pending refund.',
            'status' => RefundStatus::Pending,
            'requested_by' => $agent->id,
        ]);
        BusinessHold::query()->create([
            'incident_id' => $protected->id,
            'hold_type' => BusinessHoldType::Refund,
            'activated_at' => now()->subDay(),
            'activated_by' => $agent->id,
        ]);

        $this->artisan('cases:legacy-backlog-cleanup', ['--apply' => true, '--limit' => 2])
            ->expectsOutputToContain('apply is disabled')
            ->assertSuccessful();
        $this->assertSame(0, ServiceCaseClosureAttribution::query()->count());

        config(['case_auto_close.legacy_cleanup_apply_enabled' => true]);

        $this->artisan('cases:legacy-backlog-cleanup', [
            '--apply' => true,
            '--min-age-days' => 20,
            '--limit' => 2,
        ])->assertSuccessful();

        $this->assertSame(IncidentStatus::Closed, $oldest->fresh()->status);
        $this->assertSame(IncidentStatus::Closed, $middle->fresh()->status);
        $this->assertSame(IncidentStatus::Open, $young->fresh()->status);
        $this->assertSame(IncidentStatus::Open, $unassigned->fresh()->status);
        $this->assertSame(IncidentStatus::Open, $protected->fresh()->status);

        $sources = ServiceCaseClosureAttribution::query()->pluck('source')->unique()->all();
        $this->assertSame([ServiceCaseClosureSource::LegacyBacklogCleanup], $sources);
        $this->assertNull(
            ServiceCaseClosureAttribution::query()->where('incident_id', $unassigned->id)->value('missed_by_user_id'),
        );

        $this->artisan('cases:legacy-backlog-cleanup', [
            '--apply' => true,
            '--min-age-days' => 20,
        ])->expectsOutputToContain('closed=1')->assertSuccessful();

        $this->assertSame(IncidentStatus::Closed, $unassigned->fresh()->status);
        $this->assertNull(
            ServiceCaseClosureAttribution::query()->where('incident_id', $unassigned->id)->sole()->missed_by_user_id,
        );
        $this->assertSame(IncidentStatus::Open, $protected->fresh()->status);
        $this->assertSame(3, ServiceCaseClosureAttribution::query()->count());

        $this->artisan('cases:legacy-backlog-cleanup', ['--apply' => true])
            ->expectsOutputToContain('closed=0')
            ->assertSuccessful();
        $this->assertSame(3, ServiceCaseClosureAttribution::query()->count());
    }

    private function age(Incident $incident, Carbon $createdAt): void
    {
        DB::table('incidents')->where('id', $incident->id)->update([
            'created_at' => $createdAt,
            'updated_at' => now(),
        ]);
    }
}
