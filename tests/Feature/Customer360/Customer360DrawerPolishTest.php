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
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class Customer360DrawerPolishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_active_cases_link_follows_the_existing_count(): void
    {
        $agent = $this->agent();

        $hidden = $this->drawerHtml($agent, 'RD-POLISH-1', 1, IncidentStatus::Open);
        $this->assertStringNotContainsString('c360-stitch-active-cases', $hidden);
        $this->assertStringNotContainsString('Active Case', $hidden);

        $two = $this->drawerHtml($agent, 'RD-POLISH-2', 2, IncidentStatus::Open);
        $this->assertStringContainsString('2 Active Cases →', $two);
        $this->assertStringContainsString('data-c360-snapshot-action="open-timeline"', $two);
        $this->assertStringContainsString('data-timeline-filter="support"', $two);

        $three = $this->drawerHtml($agent, 'RD-POLISH-3', 3, IncidentStatus::Open);
        $this->assertStringContainsString('3 Active Cases →', $three);

        $none = $this->drawerHtml($agent, 'RD-POLISH-0', 1, IncidentStatus::Closed);
        $this->assertStringNotContainsString('c360-stitch-active-cases', $none);
        $this->assertStringNotContainsString('Active Case', $none);
    }

    public function test_unavailable_active_case_count_hides_the_link(): void
    {
        $agent = $this->agent();
        $order = $this->order($agent, 'RD-POLISH-NULL');
        $incident = $this->incident($agent, $order, IncidentStatus::Open);

        $html = Blade::render(
            '<x-c360.operations-header :incident="$incident" :order="$order" :summary="$summary" :health-card="$healthCard" />',
            [
                'incident' => $incident,
                'order' => $order,
                'summary' => ['open_cases' => null],
                'healthCard' => ['name' => 'Null Count'],
            ],
        );

        $this->assertStringNotContainsString('c360-stitch-active-cases', $html);
        $this->assertStringNotContainsString('Active Case', $html);
    }

    public function test_owner_is_inline_and_empty_warranty_values_read_no(): void
    {
        $agent = $this->agent();
        $html = $this->drawerHtml($agent, 'RD-POLISH-OWNER', 1, IncidentStatus::Open);

        $this->assertStringContainsString('bi-person', $html);
        $this->assertStringContainsString('c360-stitch-owner', $html);
        $this->assertStringContainsString('>Shipra<', $html);
        $this->assertStringNotContainsString('c360-ops-header-meta-label">Owner', $html);
        $this->assertStringNotContainsString('c360-agent-initials', $html);
        $this->assertStringNotContainsString('No Warranty Found', $html);
        $this->assertStringNotContainsString('No AMC', $html);
        $this->assertStringContainsString('>Warranty</span>', $html);
        $this->assertStringContainsString('>AMC</span>', $html);
        $this->assertMatchesRegularExpression('/Warranty<\/span>\s*<span>No<\/span>/', $html);
        $this->assertMatchesRegularExpression('/AMC<\/span>\s*<span>No<\/span>/', $html);
        $invoice = file_get_contents(resource_path('views/customer-360/partials/statutory-invoice.blade.php'));
        $payment = file_get_contents(resource_path('views/customer-360/partials/payment-invoice-refund.blade.php'));
        $this->assertStringContainsString('data-c360-invoice-view', $invoice);
        $this->assertStringContainsString('data-c360-invoice-download', $invoice);
        $this->assertStringContainsString('data-c360-invoice-share', $invoice);
        $this->assertStringContainsString('c360-paid-mark', $payment);
        $this->assertStringContainsString('title="Paid"', $payment);
        $this->assertStringContainsString('aria-label="Paid"', $payment);
        $this->assertStringContainsString('>P</span>', $payment);
        $this->assertStringNotContainsString('text-bg-success">Paid', $payment);
        $this->assertStringContainsString('c360-invoice-number', $invoice);
        $this->assertStringContainsString('data-c360-v2-payment-amount', $payment);
        $this->assertStringNotContainsString('bi-telephone', $html);
        $this->assertStringNotContainsString('>Call<', $html);
    }

    private function drawerHtml(User $agent, string $orderId, int $openCount, IncidentStatus $firstStatus): string
    {
        $order = $this->order($agent, $orderId);
        $first = $this->incident($agent, $order, $firstStatus);

        for ($index = 1; $index < $openCount; $index++) {
            $this->incident($agent, $order, IncidentStatus::Open);
        }

        return $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $first))
            ->assertOk()
            ->getContent();
    }

    private function agent(): User
    {
        $agent = User::factory()->create([
            'first_name' => 'Shipra',
            'last_name' => 'Nair',
            'name' => 'Shipra Nair',
        ]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $agent;
    }

    private function order(User $agent, string $orderId): Order
    {
        return Order::query()->create([
            'order_id' => $orderId,
            'serial_number' => 'SN-'.$orderId,
            'product_name' => 'MFS 110 E3',
            'device_model' => 'MFS 110 E3',
            'customer_name' => 'Polish Customer',
            'customer_phone' => '9000000'.substr(md5($orderId), 0, 3),
            'status' => 'active',
            'created_by' => $agent->id,
        ]);
    }

    private function incident(User $agent, Order $order, IncidentStatus $status): Incident
    {
        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Polish case',
            'description' => 'Polish case.',
            'status' => $status,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);
    }
}
