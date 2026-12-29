<?php

namespace Tests\Feature\CommunicationActions;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\CommunicationActions\CommunicationActionEligibilityService;
use App\Services\CommunicationActions\CommunicationActionRegistry;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeletedMetaBuyTemplatesDisabledTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_buy_templates_are_disabled_by_default_in_config_and_registry(): void
    {
        $this->assertFalse((bool) config('communication_actions.actions.buy_rd_service.enabled', true));
        $this->assertFalse((bool) config('communication_actions.actions.buy_product.enabled', true));
        $this->assertFalse((bool) config('interakt.templates.buy_rd_service.enabled', true));
        $this->assertFalse((bool) config('interakt.templates.buy_product.enabled', true));

        $registry = app(CommunicationActionRegistry::class);

        $this->assertFalse($registry->get('buy_rd_service')->enabled);
        $this->assertFalse($registry->get('buy_product')->enabled);
    }

    public function test_buy_actions_are_hidden_from_eligibility_menu_by_default(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $deviceModel = DeviceModel::query()->create([
            'name' => 'MFS 110',
            'buy_rd_service_url' => 'https://radiumbox.com/rd-service/mfs-110',
            'buy_device_url' => 'https://radiumbox.com/shop/mfs-110',
            'display_order' => 1,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'order_id' => 'RD3421888',
            'serial_number' => '7881888',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'device_model_id' => $deviceModel->id,
            'customer_phone' => '9123456788',
            'customer_email' => 'buyer@example.com',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Buy actions disabled',
            'description' => 'Buy actions disabled.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $menuKeys = collect(
            app(CommunicationActionEligibilityService::class)
                ->menuItems($incident->fresh(['order.deviceModel']), $agent),
        )->pluck('key')->all();

        $this->assertNotContains('buy_rd_service', $menuKeys);
        $this->assertNotContains('buy_product', $menuKeys);
    }
}
