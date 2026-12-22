<?php

namespace Tests\Feature\LegacyOrder;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\DeviceModel;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\DeviceModelCorrection\DeviceModelCorrectionEligibilityService;
use App\Services\SerialCorrection\SerialCorrectionEligibilityService;
use Database\Seeders\DeviceModelSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegacyOrderCorrectDeviceIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(DeviceModelSeeder::class);
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    }

    public function test_legacy_imported_service_order_supports_correct_device_identity_with_audit_trail(): void
    {
        [$agent, $incident] = $this->createLegacyServiceIncident('2031I043714', 'MSO E3');
        $agent->givePermissionTo(RolePermissionSeeder::PERMISSION_CORRECT_ORDER_IDENTITY);

        $replacementModel = DeviceModel::query()->where('name', 'L1')->firstOrFail();

        $this->assertTrue($agent->can('correctOrderIdentity', $incident->order));
        $this->assertTrue(
            app(SerialCorrectionEligibilityService::class)->evaluate($incident, $agent)->allowed
        );

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Correct Device Identity', $html);
        $this->assertStringContainsString('data-workspace-trigger="correct-device-identity"', $html);

        $this->actingAs($agent)
            ->patchJson(route('incidents.workspace.correct-device-identity', $incident), [
                'device_model_id' => $replacementModel->id,
                'serial_number' => '7881953',
                'reason' => 'Customer confirmed the correct device identity on a verified call.',
                'workspace_context' => 'customer',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $order = $incident->order->fresh();
        $this->assertSame($replacementModel->id, $order->device_model_id);
        $this->assertSame('L1', $order->device_model);
        $this->assertSame('7881953', $order->serial_number);

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'device-model.assigned',
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'user_id' => $agent->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'serial.assigned',
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'user_id' => $agent->id,
        ]);
    }

    public function test_non_legacy_unpaid_service_order_remains_denied(): void
    {
        [$agent, $incident] = $this->createServiceIncident('RD-UNPAID-LEGACY', '7881953', legacy: false, paid: false);
        $agent->givePermissionTo(RolePermissionSeeder::PERMISSION_CORRECT_ORDER_IDENTITY);

        $this->assertFalse($agent->can('correctOrderIdentity', $incident->order));

        $serial = app(SerialCorrectionEligibilityService::class)->evaluate($incident, $agent);
        $this->assertFalse($serial->allowed);
        $this->assertSame('Identity correction is only available for paid orders.', $serial->reason);
    }

    public function test_legacy_inquiry_order_remains_denied(): void
    {
        [$agent, $incident] = $this->createServiceIncident('INQ-SC91925', '7881953', legacy: true, paid: false);
        $agent->givePermissionTo(RolePermissionSeeder::PERMISSION_CORRECT_ORDER_IDENTITY);

        $serial = app(SerialCorrectionEligibilityService::class)->evaluate($incident, $agent);
        $deviceModel = app(DeviceModelCorrectionEligibilityService::class)->evaluate($incident, $agent);

        $this->assertFalse($serial->allowed);
        $this->assertSame('Identity correction is not available for inquiry orders.', $serial->reason);
        $this->assertFalse($deviceModel->allowed);
        $this->assertSame('Identity correction is not available for inquiry orders.', $deviceModel->reason);
    }

    public function test_legacy_hardware_order_remains_denied(): void
    {
        [$agent, $incident] = $this->createServiceIncident('RBP123456', '7881953', legacy: true, paid: false);
        $agent->givePermissionTo(RolePermissionSeeder::PERMISSION_CORRECT_ORDER_IDENTITY);

        $serial = app(SerialCorrectionEligibilityService::class)->evaluate($incident, $agent);

        $this->assertFalse($serial->allowed);
        $this->assertSame('Identity correction is not available for hardware orders.', $serial->reason);
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function createLegacyServiceIncident(string $serial, string $deviceModelName): array
    {
        return $this->createServiceIncident('RD3379180', $serial, legacy: true, paid: false, deviceModelName: $deviceModelName);
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function createServiceIncident(
        string $orderId,
        string $serial,
        bool $legacy,
        bool $paid,
        string $deviceModelName = 'MFS110',
    ): array {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $deviceModel = DeviceModel::query()->where('name', $deviceModelName)->firstOrFail();

        $orderAttributes = [
            'order_id' => $orderId,
            'serial_number' => $serial,
            'serial_entered_at' => now(),
            'serial_entered_by_user_id' => $user->id,
            'product_name' => $deviceModelName,
            'device_model' => $deviceModel->name,
            'device_model_id' => $deviceModel->id,
            'device_model_assigned_at' => now(),
            'device_model_assigned_by_user_id' => $user->id,
            'customer_name' => 'Legacy Customer',
            'customer_email' => 'legacy@example.com',
            'customer_phone' => '9123456789',
            'cashfree_payment_id' => $paid ? 'cf_pay_'.uniqid() : null,
            'status' => 'active',
            'created_by' => $user->id,
        ];

        if ($legacy) {
            $orderAttributes['legacy_source'] = 'radiumbox';
            $orderAttributes['legacy_imported_at'] = now();
            $orderAttributes['legacy_imported_by_user_id'] = $user->id;
        }

        $order = Order::query()->create($orderAttributes);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => 'SC91925',
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Legacy identity correction case',
            'description' => 'Legacy identity correction case.',
            'status' => IncidentStatus::Open,
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'assigned_to_user_id' => $user->id,
        ]);

        return [$user, $incident];
    }
}