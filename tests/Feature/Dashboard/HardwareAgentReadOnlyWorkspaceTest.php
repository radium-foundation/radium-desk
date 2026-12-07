<?php

namespace Tests\Feature\Dashboard;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\IncidentSource;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HardwareAgentReadOnlyWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->withoutVite();
    }

    public function test_agent_opens_hardware_workspace_and_rows_as_view_only(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $this->readyFulfilment('RDE360101');

        $this->actingAs($agent)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->assertSee('data-hardware-workspace', false)
            ->assertSee('data-hardware-read-only="1"', false)
            ->assertSee('>Review<', false)
            ->assertDontSee('>Delivered (7d)<', false)
            ->assertSee('Order ID, serial, phone, or name', false)
            ->assertDontSee('data-hardware-select-all', false)
            ->assertDontSee('data-hardware-selection-bar', false)
            ->assertDontSee('data-shiprocket-balance', false)
            ->assertDontSee('>Allocate Serial<', false)
            ->assertDontSee('>Ship<', false)
            ->assertDontSee('Swap Serial', false);

        $rows = $this->actingAs($agent)
            ->getJson(route('dashboard.hardware.rows'))
            ->assertOk()
            ->assertJsonPath('can_operate_hardware', false);

        $html = (string) $rows->json('rows_html');
        $this->assertStringContainsString('RDE360101', $html);
        $this->assertStringContainsString('data-hardware-view', $html);
        $this->assertStringContainsString('>View<', $html);
        $this->assertStringNotContainsString('data-hardware-select', $html);
        $this->assertStringNotContainsString('data-hardware-action-dialog', $html);
        $this->assertStringNotContainsString('>Allocate Serial<', $html);
        $this->assertStringNotContainsString('>Ship<', $html);
        $this->assertStringNotContainsString('Swap Serial', $html);
    }

    public function test_agent_hardware_fulfilment_mutations_are_forbidden(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $fulfilment = $this->readyFulfilment('RDE360102');

        foreach ([
            'inventory.hardware-fulfilments.ready.store',
            'inventory.hardware-fulfilments.serials.store',
            'inventory.hardware-fulfilments.awb.store',
            'inventory.hardware-fulfilments.ship-and-label.store',
            'inventory.hardware-fulfilments.label.store',
            'inventory.hardware-fulfilments.manifest.store',
        ] as $name) {
            $this->actingAs($agent)
                ->post(route($name, $fulfilment))
                ->assertForbidden();
        }

        $this->actingAs($agent)
            ->post(route('inventory.hardware-fulfilments.bulk.manifest'))
            ->assertForbidden();

        $this->actingAs($agent)
            ->post(route('inventory.hardware-fulfilments.bulk.labels'))
            ->assertForbidden();
    }

    public function test_admin_and_superadmin_keep_hardware_workspace_controls(): void
    {
        $this->readyFulfilment('RDE360103');

        foreach ([RolePermissionSeeder::ROLE_ADMIN, RolePermissionSeeder::ROLE_SUPERADMIN] as $role) {
            $user = $this->userWithRole($role);

            $this->actingAs($user)
                ->get(route('dashboard', ['workspace' => 'hardware']))
                ->assertOk()
                ->assertSee('data-hardware-select-all', false)
                ->assertSee('data-hardware-selection-bar', false)
                ->assertSee('data-shiprocket-balance', false)
                ->assertDontSee('data-hardware-read-only="1"', false);

            $rows = $this->actingAs($user)
                ->getJson(route('dashboard.hardware.rows'))
                ->assertOk()
                ->assertJsonPath('can_operate_hardware', true);

            $html = (string) $rows->json('rows_html');
            $this->assertStringContainsString('data-hardware-select', $html);
            $this->assertStringContainsString('data-hardware-action-dialog', $html);
            $this->assertStringContainsString('RDE360103', $html);
        }
    }

    public function test_support_specialist_is_still_redirected_from_hardware_workspace(): void
    {
        $specialist = $this->userWithRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        $this->actingAs($specialist)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertRedirect(route('dashboard', ['workspace' => 'my_work']));
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function readyFulfilment(string $orderId): HardwareFulfilment
    {
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '9810011122',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Hardware case '.$orderId,
            'description' => 'Hardware workspace case.',
            'status' => 'open',
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'statutory:p36:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
            'customer_name' => 'Hardware Buyer',
            'customer_phone' => '9810011122',
        ]);

        return HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::ReadyForFulfilment,
            'support_order_id' => $order->id,
            'ingested_at' => now(),
        ]);
    }
}
