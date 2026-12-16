<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\OrderDeviceModelService;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TimelineUxPolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        config(['ira.business_timeline.enabled' => true]);
        Queue::fake();
        Notification::fake();
    }

    public function test_device_model_updated_is_a_top_level_timeline_row_with_actor_and_change(): void
    {
        $actor = User::factory()->create([
            'name' => 'Dileep Sen',
            'first_name' => 'Dileep',
        ]);
        $actor->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $previous = DeviceModel::query()->create([
            'name' => 'MFS 110',
            'code' => 'MFS110',
            'brand' => 'Mantra',
            'display_order' => 1,
            'is_active' => true,
        ]);
        $next = DeviceModel::query()->create([
            'name' => 'MIS 100',
            'code' => 'MIS100',
            'brand' => 'Mantra',
            'display_order' => 2,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'order_id' => 'RD-P9-MODEL',
            'serial_number' => 'SN-P9-MODEL',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'device_model_id' => $previous->id,
            'customer_name' => 'Model Buyer',
            'customer_phone' => '9876501122',
            'status' => 'active',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Model change',
            'description' => 'Model change.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        app(OrderDeviceModelService::class)->assignDeviceModel($order, $next, $actor);

        $viewModel = app(Customer360TimelineService::class)->businessForIncident($incident->fresh(), offset: 0, limit: 50);
        $rows = $viewModel->items()->filter(
            fn ($item): bool => str_contains($item->title, 'Device model updated'),
        );

        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertNotNull($row);
        $this->assertFalse($row->isCluster);
        $this->assertSame(1, $row->rawCount);
        $this->assertStringContainsString('Dileep', $row->title);
        $this->assertStringContainsString('MFS 110 → MIS 100', (string) $row->summary);
        $this->assertNotNull($row->occurredAt);
        $this->assertFalse($viewModel->items()->contains(
            fn ($item): bool => str_contains(strtolower($item->title), 'system updates')
                && str_contains(strtolower($item->summary), 'device model'),
        ));

        $html = view('customer-360.partials.timeline-page', [
            'viewModel' => $viewModel,
            'businessTimeline' => true,
            'loadMoreUrl' => '/timeline',
        ])->render();

        $this->assertStringContainsString('c360-timeline-line__details', $html);
        $this->assertStringContainsString('>Details<', $html);
        $this->assertStringNotContainsString('>Raw<', $html);
        $this->assertStringContainsString('MFS 110 → MIS 100', $html);
        $this->assertStringContainsString('Dileep', $html);
    }
}
