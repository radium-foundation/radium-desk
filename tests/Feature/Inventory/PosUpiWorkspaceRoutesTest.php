<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosUpiWorkspaceRoutesTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    private User $verifier;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->superadmin = User::factory()->create(['is_active' => true]);
        $this->superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->verifier = User::factory()->create(['is_active' => true, 'name' => 'Shipra']);
        $this->verifier->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->verifier->givePermissionTo(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY);

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        $this->seller->givePermissionTo(RolePermissionSeeder::PERMISSION_POS_SELL);
    }

    public function test_superadmin_can_open_pos_upi_queues_without_direct_verify_permission(): void
    {
        $this->assertFalse($this->superadmin->can(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY));

        $this->actingAs($this->superadmin)->get(route('pos.upi.intents.index'))->assertOk();
        $this->actingAs($this->superadmin)->get(route('pos.upi.payments.index'))->assertOk();
        $this->actingAs($this->superadmin)->get(route('pos.upi.customer-requests.index'))->assertOk();
    }

    public function test_verifier_can_open_pos_upi_queues(): void
    {
        $this->actingAs($this->verifier)->get(route('pos.upi.intents.index'))->assertOk();
        $this->actingAs($this->verifier)->get(route('pos.upi.payments.index'))->assertOk();
        $this->actingAs($this->verifier)->get(route('pos.upi.customer-requests.index'))->assertOk();
    }

    public function test_seller_without_verify_permission_cannot_open_verify_queues(): void
    {
        $this->actingAs($this->seller)->get(route('pos.upi.intents.index'))->assertOk();

        $this->actingAs($this->seller)->get(route('pos.upi.payments.index'))->assertForbidden();
        $this->actingAs($this->seller)->get(route('pos.upi.customer-requests.index'))->assertForbidden();
    }
}
