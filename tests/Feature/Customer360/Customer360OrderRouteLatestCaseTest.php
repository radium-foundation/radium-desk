<?php

namespace Tests\Feature\Customer360;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Support\Customer360\Customer360IncidentResolver;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Customer360OrderRouteLatestCaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_order_route_resolves_latest_customer_order_with_service_case(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $email = 'ravithelavi@gmail.com';

        $olderOrder = Order::query()->create([
            'order_id' => 'RBP1000',
            'serial_number' => 'SN-OLD',
            'customer_name' => 'Ravi',
            'customer_email' => $email,
            'ordered_at' => now()->subDays(30),
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $newerOrder = Order::query()->create([
            'order_id' => 'RBP1869',
            'serial_number' => 'SN-NEW',
            'customer_name' => 'Ravi',
            'customer_email' => $email,
            'ordered_at' => now()->subDay(),
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        Incident::query()->create([
            'order_id' => $newerOrder->id,
            'reference_no' => 'SC90001',
            'category' => 'General',
            'source' => IncidentSource::Email,
            'title' => 'Latest case',
            'description' => 'Latest.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
        ]);

        $staleLinkedOrder = Order::query()->create([
            'order_id' => 'RBP0500',
            'serial_number' => 'SN-STALE',
            'customer_name' => 'Ravi',
            'customer_email' => $email,
            'ordered_at' => now()->subDays(60),
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = app(Customer360IncidentResolver::class)->incidentForOrderCustomer360($staleLinkedOrder);
        $this->assertNotNull($incident);
        $this->assertSame($newerOrder->id, $incident->order_id);

        $this->actingAs($agent)
            ->get(route('dashboard.orders.customer-360', $olderOrder))
            ->assertOk()
            ->assertSee('RBP1869', false)
            ->assertSee('data-customer-360-content', false);
    }
}