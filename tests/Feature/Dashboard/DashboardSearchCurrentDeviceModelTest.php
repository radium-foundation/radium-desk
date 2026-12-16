<?php

namespace Tests\Feature\Dashboard;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\AuditLog;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderDeviceModelService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DashboardSearchCurrentDeviceModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
    }

    public function test_ready_queue_search_uses_current_device_model_after_model_update(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $previousModel = $this->deviceModel('MFS 110');
        $currentModel = $this->deviceModel('MIS 100');

        $updated = $this->openCase($admin, [
            'order_id' => 'RDS12779',
            'serial_number' => '5482039',
            'customer_name' => 'Dileep Sen',
            'customer_phone' => '9811101277',
            'customer_email' => 'dileep@example.com',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'reference_no' => 'SC-12779',
        ]);

        app(OrderDeviceModelService::class)->assignDeviceModel(
            $updated->order,
            $currentModel,
            $admin,
        );

        $updated->order->refresh();
        $this->assertSame('MFS 110', $updated->order->product_name);
        $this->assertSame('MIS 100', $updated->order->device_model);
        $this->assertSame($currentModel->id, $updated->order->device_model_id);
        $this->assertTrue(
            AuditLog::query()
                ->where('event', 'device-model.assigned')
                ->where('auditable_id', $updated->order->id)
                ->exists(),
        );

        $stillPrevious = $this->openCase($admin, [
            'order_id' => 'RDS12780',
            'serial_number' => '5482040',
            'customer_name' => 'Still Previous',
            'customer_phone' => '9811101280',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'device_model_id' => $previousModel->id,
            'reference_no' => 'SC-12780',
        ]);

        $legacyNameOnly = $this->openCase($admin, [
            'order_id' => 'RDS12781',
            'serial_number' => '5482041',
            'customer_name' => 'Legacy Name',
            'customer_phone' => '9811101281',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'reference_no' => 'SC-12781',
        ]);

        $staleSearch = $this->search($admin, 'mfs 110');
        $staleHtml = $this->rowHtml($staleSearch);
        $this->assertStringNotContainsString('RDS12779', $staleHtml);
        $this->assertStringContainsString('RDS12780', $staleHtml);
        $this->assertStringContainsString('RDS12781', $staleHtml);

        $currentSearch = $this->search($admin, 'MIS 100');
        $currentHtml = $this->rowHtml($currentSearch);
        $this->assertStringContainsString('RDS12779', $currentHtml);
        $this->assertStringContainsString('>MIS 100<', $currentHtml);
        $this->assertStringContainsString('data-search-text="', $currentHtml);
        $this->assertStringContainsString('mis 100', strtolower($currentHtml));
        $this->assertStringNotContainsString('mfs 110', strtolower($currentHtml));
        $this->assertStringNotContainsString('RDS12780', $currentHtml);
        $this->assertStringNotContainsString('RDS12781', $currentHtml);

        foreach (['RDS12779', '5482039', 'Dileep', '9811101277', 'SC12779'] as $query) {
            $html = $this->rowHtml($this->search($admin, $query));
            $this->assertStringContainsString('RDS12779', $html, "Search [{$query}] should return the updated order.");
            $this->assertStringNotContainsString('RDS12780', $html);
        }

        $this->assertNotNull($stillPrevious->id);
        $this->assertNotNull($legacyNameOnly->id);
    }

    private function deviceModel(string $name): DeviceModel
    {
        return DeviceModel::query()->create([
            'name' => $name,
            'display_order' => 1,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function openCase(User $admin, array $attributes): Incident
    {
        $order = Order::query()->create([
            'order_id' => $attributes['order_id'],
            'serial_number' => $attributes['serial_number'],
            'customer_name' => $attributes['customer_name'],
            'customer_phone' => $attributes['customer_phone'],
            'customer_email' => $attributes['customer_email'] ?? null,
            'product_name' => $attributes['product_name'],
            'device_model' => $attributes['device_model'],
            'device_model_id' => $attributes['device_model_id'] ?? null,
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => $attributes['reference_no'],
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Device model '.$attributes['order_id'],
            'description' => 'Device model search case.',
            'status' => IncidentStatus::Open,
            'created_by' => $admin->id,
        ]);
    }

    private function search(User $admin, string $query): TestResponse
    {
        return $this->actingAs($admin)
            ->getJson(route('dashboard.service-cases.load-more', [
                'filter' => 'pending_admin',
                'offset' => 0,
                'q' => $query,
            ]));
    }

    private function rowHtml(TestResponse $response): string
    {
        $response->assertOk();

        return collect($response->json('rows'))
            ->pluck('html')
            ->implode("\n");
    }
}
