<?php

namespace Tests\Unit\Dashboard;

use App\Data\RecentActivityItem;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Dashboard\TeamActivityEntryPresenter;
use App\Support\Dashboard\TeamActivityLabelFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TeamActivityEntryPresenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_description_uses_preloaded_user_name(): void
    {
        $assignee = User::factory()->create(['name' => 'Shipra']);
        $actor = User::factory()->create();

        $audit = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'service_case.assigned',
            'auditable_type' => User::class,
            'auditable_id' => 1,
            'new_values' => ['assigned_to_user_id' => $assignee->id],
            'created_at' => Carbon::parse('2026-07-26 10:00:00'),
        ]);

        $presenter = app(TeamActivityEntryPresenter::class);
        $presenter->preloadAssigneeNamesForAudits([$audit]);

        $item = $this->activityItem('Assigned', 'Customer');

        $entry = $presenter->fromAudit($audit, [(int) $audit->id => $item]);

        $this->assertNotNull($entry);
        $this->assertSame('Assigned to Shipra', $entry->description);
    }

    public function test_assignment_description_falls_back_when_user_missing(): void
    {
        $actor = User::factory()->create();

        $audit = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'service_case.reassigned',
            'auditable_type' => User::class,
            'auditable_id' => 1,
            'new_values' => ['assigned_to_user_id' => 9999],
            'created_at' => Carbon::parse('2026-07-26 10:00:00'),
        ]);

        $presenter = app(TeamActivityEntryPresenter::class);
        $presenter->preloadAssigneeNamesForAudits([$audit]);

        $item = $this->activityItem('Reassigned');

        $entry = $presenter->fromAudit($audit, [(int) $audit->id => $item]);

        $this->assertNotNull($entry);
        $this->assertSame('Assigned to user #9999', $entry->description);
    }

    public function test_serial_assigned_description_shows_old_to_new_when_present_in_audit(): void
    {
        $actor = User::factory()->create();

        $audit = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'serial.assigned',
            'auditable_type' => User::class,
            'auditable_id' => 1,
            'old_values' => ['serial_number' => '10011111'],
            'new_values' => ['serial_number' => '10022222'],
            'created_at' => Carbon::parse('2026-07-26 10:00:00'),
        ]);

        $presenter = new TeamActivityEntryPresenter(new TeamActivityLabelFormatter);

        $item = $this->activityItem('Serial Updated', 'Fallback Customer');

        $entry = $presenter->fromAudit($audit, [(int) $audit->id => $item]);

        $this->assertNotNull($entry);
        $this->assertSame('10011111 → 10022222', $entry->description);
    }

    private function activityItem(string $title, ?string $customerName = null): RecentActivityItem
    {
        return new RecentActivityItem(
            stream: 'team',
            title: $title,
            typePill: 'Assignment',
            indicatorVariant: 'muted',
            incidentReference: 'SC-1',
            orderReference: 'RD1000999',
            customerName: $customerName,
            entityIncidentId: 1,
            entityReference: 'SC-1',
            occurredAt: Carbon::parse('2026-07-26 10:00:00'),
            compactTime: '1m',
            exactTime: '10:00',
            actorName: 'Agent',
            isAutomation: false,
        );
    }
}
