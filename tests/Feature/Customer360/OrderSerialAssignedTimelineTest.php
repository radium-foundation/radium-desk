<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\TimelineActorKind;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OrderSerialAssignedTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_customer_360_timeline_includes_serial_assigned_with_actor_timestamp_and_serial(): void
    {
        $actor = User::factory()->create([
            'name' => 'Jayram Kumar',
            'first_name' => 'Jayram',
            'last_name' => 'Kumar',
        ]);
        $actor->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RB2837',
            'serial_number' => '2437I018037',
            'product_name' => 'MFS110',
            'device_model' => 'MFS110',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Serial timeline case',
            'description' => 'Serial assigned timeline.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'assigned_to_user_id' => $actor->id,
        ]);

        $occurredAt = Carbon::parse('2026-12-15 13:57:00', 'Asia/Kolkata');

        $auditLog = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'serial.assigned',
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'old_values' => ['serial_number' => 'OLD-SERIAL'],
            'new_values' => ['serial_number' => '2437I018037'],
        ]);
        $auditLog->forceFill(['created_at' => $occurredAt])->save();
        $auditLog->refresh();

        $events = app(Customer360TimelineService::class)->operatorVisibleEventsForIncident($incident);
        $serialEvents = $events->filter(
            fn ($event): bool => $event->dedupeKey === 'audit:'.$auditLog->id
                || str_starts_with($event->dedupeKey, 'serial-assigned:'),
        );

        $this->assertCount(1, $events->filter(fn ($event): bool => $event->title === 'Serial number updated'));

        $event = $events->first(fn ($item): bool => $item->title === 'Serial number updated');
        $this->assertNotNull($event);
        $this->assertSame('Jayram Kumar', $event->actor->displayName);
        $this->assertSame(TimelineActorKind::Agent, $event->actor->kind);
        $this->assertTrue($event->occurredAt->equalTo($occurredAt));
        $this->assertSame(
            [
                ['label' => 'New serial', 'value' => '2437I018037'],
                ['label' => 'Previous serial', 'value' => 'OLD-SERIAL'],
            ],
            $event->summaryFields,
        );
        $this->assertSame(['serial', 'system'], $event->filterTags);
        $this->assertSame('audit:'.$auditLog->id, $event->dedupeKey);
        $this->assertCount(1, $serialEvents);
    }
}
