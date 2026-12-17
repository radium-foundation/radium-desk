<?php

namespace Tests\Feature;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\DashboardService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DashboardServiceCaseModelQuickSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Cache::flush();
    }

    public function test_mfs_110_query_does_not_match_mis_100_case(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $mfsModel = $this->createDeviceModel('MFS 110');
        $misModel = $this->createDeviceModel('MIS 100');

        $mfsIncident = $this->createIncidentForModel($agent, $mfsModel, 'MFS User', 'RD-MFS-110');
        $misIncident = $this->createIncidentForModel($agent, $misModel, 'Other User', 'RD-MIS-100');

        $service = app(DashboardService::class);

        $this->assertTrue($service->incidentMatchesQuickSearch($mfsIncident->fresh(['order.deviceModel']), 'mfs 110'));
        $this->assertFalse($service->incidentMatchesQuickSearch($misIncident->fresh(['order.deviceModel']), 'mfs 110'));
    }

    public function test_mis_query_does_not_match_mishra_customer_on_mso_e3(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $misModel = $this->createDeviceModel('MIS 100');
        $msoModel = $this->createDeviceModel('MSO E3');

        $misIncident = $this->createIncidentForModel($agent, $misModel, 'Plain Customer', 'RD-MIS-CUST');
        $mishraIncident = $this->createIncidentForModel($agent, $msoModel, 'Amit Mishra', 'RD-MSO-MISHRA');

        $service = app(DashboardService::class);

        $this->assertTrue($service->incidentMatchesQuickSearch($misIncident->fresh(['order.deviceModel']), 'mis'));
        $this->assertFalse($service->incidentMatchesQuickSearch($mishraIncident->fresh(['order.deviceModel']), 'mis'));
    }

    public function test_customer_name_and_order_id_search_still_use_general_matching(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $model = $this->createDeviceModel('MFS 110');

        $incident = $this->createIncidentForModel($agent, $model, 'Ravi Sharma', 'RD3421999', serial: 'SN-ABC-123');

        $service = app(DashboardService::class);
        $fresh = $incident->fresh(['order.deviceModel']);

        $this->assertTrue($service->incidentMatchesQuickSearch($fresh, 'sharma'));
        $this->assertTrue($service->incidentMatchesQuickSearch($fresh, 'RD3421999'));
        $this->assertTrue($service->incidentMatchesQuickSearch($fresh, 'SN-ABC-123'));
    }

    private function createDeviceModel(string $name): DeviceModel
    {
        return DeviceModel::query()->create([
            'name' => $name,
            'display_order' => 1,
            'is_active' => true,
        ]);
    }

    private function createIncidentForModel(
        User $agent,
        DeviceModel $model,
        string $customerName,
        string $orderId,
        string $serial = 'SN-DEFAULT',
    ): Incident {
        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => $serial,
            'product_name' => $model->name,
            'device_model' => $model->name,
            'device_model_id' => $model->id,
            'customer_name' => $customerName,
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC-'.substr(md5($orderId), 0, 8),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => "Case {$orderId}",
            'description' => "Case {$orderId}.",
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);
    }
}