<?php

namespace Tests\Feature\ServicePos;

use App\Models\InventoryBranch;
use App\Models\ServiceItem;
use App\Models\ServiceQuote;
use App\Models\User;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\ServiceCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServicePosPlaceOfSupplyTest extends TestCase
{
    use RefreshDatabase;

    private const RAJASTHAN_GSTIN = '08AAAAA0000A1Z5';

    private const DELHI_GSTIN = '07AAAAA0000A1Z5';

    private User $admin;

    private InventoryBranch $branch;

    private ServiceItem $serviceItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->seed(ServiceCatalogSeeder::class);
        $this->configureLocationSellerIdentity();

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'gstin' => '07AAICP1128M1Z9',
            'is_active' => true,
        ]);

        $this->serviceItem = ServiceItem::query()->where('code', 'DEV-RD-1Y')->firstOrFail();
    }

    public function test_counter_checks_place_of_supply_same_as_billing_by_default(): void
    {
        $this->withoutVite();

        $this->actingAs($this->admin)
            ->get(route('service-pos.counter.create'))
            ->assertOk()
            ->assertSee('Place of supply same as billing', false)
            ->assertSee('id="svc-place-same-as-billing"', false)
            ->assertSee('name="place_of_supply_same_as_billing"', false)
            ->assertSee('Using billing state:', false)
            ->assertDontSee('Same as billing', false);
    }

    public function test_b2b_same_as_billing_stores_the_billing_state(): void
    {
        $this->actingAs($this->admin)
            ->post(route('service-pos.quotes.store'), $this->payload([
                'buyer_gstin' => self::RAJASTHAN_GSTIN,
                'billing_address' => 'MI Road',
                'billing_city' => 'Jaipur',
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_same_as_billing' => '1',
            ]))
            ->assertRedirect();

        $quote = ServiceQuote::query()->firstOrFail();
        $this->assertSame('Rajasthan', $quote->billing_state);
        $this->assertSame('Rajasthan', $quote->place_of_supply_state);
        $this->assertSame(self::RAJASTHAN_GSTIN, $quote->buyer_gstin);
    }

    public function test_empty_place_of_supply_resolves_to_billing_state_for_b2b(): void
    {
        $this->actingAs($this->admin)
            ->post(route('service-pos.quotes.store'), $this->payload([
                'buyer_gstin' => self::RAJASTHAN_GSTIN,
                'billing_address' => 'MI Road',
                'billing_city' => 'Jaipur',
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_same_as_billing' => '0',
                'place_of_supply_state' => '',
            ]))
            ->assertRedirect();

        $quote = ServiceQuote::query()->firstOrFail();
        $this->assertSame('Rajasthan', $quote->place_of_supply_state);
    }

    public function test_validation_failure_keeps_submitted_service_lines_in_the_form(): void
    {
        $this->withoutVite();

        $this->actingAs($this->admin)
            ->from(route('service-pos.counter.create'))
            ->post(route('service-pos.quotes.store'), $this->payload([
                'buyer_gstin' => self::RAJASTHAN_GSTIN,
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_same_as_billing' => '1',
                'lines' => [[
                    'service_item_id' => $this->serviceItem->id,
                    'description' => 'RD service renewal',
                    'sac_code' => '998313',
                    'qty' => 2,
                    'unit_price_ex_gst' => '422.88',
                    'discount' => '10',
                    'gst_rate' => '18',
                ]],
            ]))
            ->assertRedirect(route('service-pos.counter.create'))
            ->assertSessionHasErrors('billing_city');

        $this->assertSame(0, ServiceQuote::query()->count());

        $this->actingAs($this->admin)
            ->get(route('service-pos.counter.create'))
            ->assertOk()
            ->assertSee('name="lines[0][service_item_id]"', false)
            ->assertSee('value="'.$this->serviceItem->id.'"', false)
            ->assertSee('name="lines[0][description]"', false)
            ->assertSee('RD service renewal', false)
            ->assertSee('name="lines[0][sac_code]"', false)
            ->assertSee('998313', false)
            ->assertSee('name="lines[0][qty]"', false)
            ->assertSee('value="2"', false)
            ->assertSee('name="lines[0][discount]"', false)
            ->assertSee('value="10"', false)
            ->assertSee('422.88', false)
            ->assertSee('value="18"', false);
    }

    public function test_b2c_can_store_an_explicit_place_of_supply(): void
    {
        $this->actingAs($this->admin)
            ->post(route('service-pos.quotes.store'), $this->payload([
                'billing_state' => 'Rajasthan',
                'place_of_supply_same_as_billing' => '0',
                'place_of_supply_state' => 'Delhi',
            ]))
            ->assertRedirect();

        $quote = ServiceQuote::query()->firstOrFail();
        $this->assertSame('Rajasthan', $quote->billing_state);
        $this->assertSame('Delhi', $quote->place_of_supply_state);
        $this->assertNull($quote->buyer_gstin);
    }

    public function test_b2b_rejects_a_place_of_supply_that_differs_from_billing_and_keeps_lines(): void
    {
        $this->withoutVite();

        $this->actingAs($this->admin)
            ->from(route('service-pos.counter.create'))
            ->post(route('service-pos.quotes.store'), $this->payload([
                'buyer_gstin' => self::RAJASTHAN_GSTIN,
                'billing_address' => 'MI Road',
                'billing_city' => 'Jaipur',
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_same_as_billing' => '0',
                'place_of_supply_state' => 'Gujarat',
                'lines' => [[
                    'service_item_id' => $this->serviceItem->id,
                    'description' => 'RD service renewal',
                    'sac_code' => '998313',
                    'qty' => 1,
                    'unit_price_ex_gst' => '422.88',
                    'discount' => '0',
                    'gst_rate' => '18',
                ]],
            ]))
            ->assertRedirect(route('service-pos.counter.create'))
            ->assertSessionHasErrors([
                'billing_state' => 'Billing state must match the selected place of supply.',
            ]);

        $this->assertSame(0, ServiceQuote::query()->count());

        $this->actingAs($this->admin)
            ->get(route('service-pos.counter.create'))
            ->assertOk()
            ->assertSee('RD service renewal', false)
            ->assertSee('name="lines[0][service_item_id]"', false);
    }

    public function test_b2b_rejects_a_billing_state_that_does_not_match_the_gstin(): void
    {
        $this->actingAs($this->admin)
            ->from(route('service-pos.counter.create'))
            ->post(route('service-pos.quotes.store'), $this->payload([
                'buyer_gstin' => self::DELHI_GSTIN,
                'billing_address' => 'MI Road',
                'billing_city' => 'Jaipur',
                'billing_state' => 'Rajasthan',
                'billing_pincode' => '302001',
                'place_of_supply_same_as_billing' => '1',
            ]))
            ->assertSessionHasErrors([
                'billing_state' => 'Billing state must match the GSTIN registered state.',
            ]);

        $this->assertSame(0, ServiceQuote::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'branch_id' => $this->branch->id,
            'customer_name' => 'Jaipur Services',
            'customer_phone' => '9829000111',
            'billing_state' => 'Rajasthan',
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [[
                'service_item_id' => $this->serviceItem->id,
                'description' => 'RD service renewal',
                'qty' => 1,
                'unit_price_ex_gst' => (float) $this->serviceItem->price_ex_gst,
                'discount' => 0,
                'sac_code' => $this->serviceItem->sac_code,
                'gst_rate' => (float) $this->serviceItem->gst_rate,
            ]],
        ], $overrides);
    }
}
