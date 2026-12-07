<?php

namespace Tests\Feature\Pos;

use App\Models\InventoryBranch;
use App\Models\InventoryUserBranch;
use App\Models\User;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosCounterBranchAutoSelectTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private InventoryBranch $delhi;

    private InventoryBranch $mumbai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->delhi = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi',
            'is_active' => true,
        ]);
        $this->mumbai = InventoryBranch::query()->create([
            'code' => 'MUMBAI',
            'name' => 'Mumbai',
            'is_active' => true,
        ]);
    }

    public function test_counter_opens_on_the_primary_delhi_branch_without_a_dead_end(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('pos.counter.create'))
            ->assertOk()
            ->assertSee('Retail counter')
            ->assertSee('Selling from')
            ->assertSee('Product / SKU search')
            ->assertSee('id="operating_branch_id"', false)
            ->assertDontSee('Select a branch to start a sale')
            ->assertDontSee('>Switch branch<', false);

        $html = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/<option value="'.$this->delhi->id.'"[^>]*selected/',
            $html,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<option value="'.$this->mumbai->id.'"[^>]*selected/',
            $html,
        );
        $response->assertSessionHas('pos.operating_branch_id', $this->delhi->id);
    }

    public function test_last_used_session_branch_wins_over_delhi(): void
    {
        $html = $this->actingAs($this->admin)
            ->withSession(['pos.operating_branch_id' => $this->mumbai->id])
            ->get(route('pos.counter.create'))
            ->assertOk()
            ->assertSee('Product / SKU search')
            ->assertDontSee('Select a branch to start a sale')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<option value="'.$this->mumbai->id.'"[^>]*selected/',
            $html,
        );
    }

    public function test_header_switch_selects_the_requested_branch_and_remembers_it(): void
    {
        $this->actingAs($this->admin)
            ->get(route('pos.counter.create', ['branch_id' => $this->mumbai->id]))
            ->assertOk()
            ->assertSessionHas('pos.operating_branch_id', $this->mumbai->id);

        $html = $this->actingAs($this->admin)
            ->get(route('pos.counter.create'))
            ->assertOk()
            ->assertSee('Product / SKU search')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<option value="'.$this->mumbai->id.'"[^>]*selected/',
            $html,
        );
    }

    public function test_staff_without_delhi_access_open_their_own_active_branch(): void
    {
        $seller = User::factory()->create(['is_active' => true]);
        $seller->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        InventoryUserBranch::query()->create([
            'user_id' => $seller->id,
            'branch_id' => $this->mumbai->id,
        ]);

        $html = $this->actingAs($seller)
            ->get(route('pos.counter.create'))
            ->assertOk()
            ->assertSee('Product / SKU search')
            ->assertSee('MUMBAI — Mumbai')
            ->assertDontSee('DELHI-RETAIL')
            ->assertDontSee('Select a branch to start a sale')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<option value="'.$this->mumbai->id.'"[^>]*selected/',
            $html,
        );
    }
}
