<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360OperationsHeaderOrderNoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_operations_header_shows_order_number_when_present(): void
    {
        [$agent, $incident] = $this->caseWithOrder('RBP3689');

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/data-customer-360-section="operations-header"[\\s\\S]*?c360-ops-header-sc[^>]*>RBP3689</',
            $html,
        );
        $this->assertStringContainsString('c360-snapshot-field-label me-1">Ref. No.', $html);
        $this->assertStringContainsString($incident->display_reference, $html);
        $this->assertStringNotContainsString(
            'c360-ops-header-sc font-monospace">#'.$incident->display_reference,
            $html,
        );
    }

    public function test_operations_header_falls_back_to_case_reference_for_inquiry_order(): void
    {
        $agent = $this->agent();
        $reference = app(IncidentReferenceService::class)->generate();
        $order = Order::query()->create([
            'order_id' => 'INQ-'.$reference,
            'product_name' => 'Inquiry',
            'customer_name' => 'Inquiry Customer',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => $reference,
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'Inquiry without commerce order',
            'description' => 'Inquiry.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(
            'c360-ops-header-sc font-monospace">#'.$incident->display_reference,
            $html,
        );
    }

    /**
     * @return array{0: User, 1: Incident}
     */
    private function caseWithOrder(string $orderId): array
    {
        $agent = $this->agent();

        $order = Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.Str::upper(Str::random(6)),
            'product_name' => 'MFS 110 E3',
            'device_model' => 'MFS 110 E3',
            'customer_name' => 'Header Order Customer',
            'customer_phone' => '9123456789',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Header order case',
            'description' => 'Header order case.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        return [$agent, $incident];
    }

    private function agent(): User
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $agent;
    }
}