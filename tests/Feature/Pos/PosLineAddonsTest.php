<?php

namespace Tests\Feature\Pos;

use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventoryUserBranch;
use App\Models\PosPaymentIntent;
use App\Models\StatutoryInvoiceItem;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\StatutoryInvoice\StatutoryInvoiceService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;

class PosLineAddonsTest extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    private User $seller;

    private InventoryBranch $branch;

    private InventoryProduct $serializedProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
        $this->disableRequestForgeryProtection();
        config([
            'statutory_invoices.auto_issue_on_pos_complete' => false,
            'statutory_invoices.worker_may_mint' => false,
            'statutory_invoices.post_finance_journals' => false,
            'statutory_invoices.einvoice.provider' => 'none',
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
        ]);

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi Retail',
            'is_active' => true,
        ]);
        InventoryUserBranch::query()->create([
            'user_id' => $this->seller->id,
            'branch_id' => $this->branch->id,
        ]);

        $this->serializedProduct = InventoryProduct::query()->create([
            'sku' => 'RBMIS-ADDON',
            'name' => 'Radium biometric scanner',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 2500,
            'is_serialized' => true,
            'is_active' => true,
            'rd_service_available' => true,
            'amc_available' => true,
        ]);
        app(InventoryStockService::class)->stockInSerialized(
            $this->serializedProduct,
            $this->branch,
            ['ADDON-001', 'ADDON-002', 'ADDON-003', 'ADDON-004'],
            $this->seller,
        );
    }

    public function test_counter_page_renders_add_on_selector_options(): void
    {
        $response = $this->actingAs($this->seller)
            ->get(route('pos.counter.create', ['branch_id' => $this->branch->id]));

        $response->assertOk();
        $response->assertSee('pos-addon-select', false);
        $response->assertSee('1 Yr RD', false);
        $response->assertSee('2 Yr RD', false);
        $response->assertSee('3 Yr RD', false);
        $response->assertSee('1 Yr Warranty', false);
        $response->assertSee('2 Yr Warranty', false);
        $response->assertSee('3 Yr Warranty', false);
        $response->assertSee('Type-C OTG', false);
        $response->assertSee('Micro-USB OTG', false);
        $response->assertSee('rd_service_available', false);
        $response->assertSee('amc_available', false);
    }

    public function test_completing_sale_persists_addons_on_sale_invoice_and_statutory_item(): void
    {
        $this->actingAs($this->seller)
            ->post(route('pos.counter.store'), $this->salePayload([
                'idempotency_key' => 'addon-sale-1',
                'lines' => [[
                    'product_id' => $this->serializedProduct->id,
                    'qty' => 1,
                    'serials' => "ADDON-001\n",
                    'addons' => [
                        'rd_service' => '3yr_rd',
                        'warranty' => '3yr_warranty',
                        'otg' => 'type_c_otg',
                    ],
                ]],
            ]))
            ->assertRedirect();

        $sale = InventorySale::query()->where('idempotency_key', 'addon-sale-1')->firstOrFail();
        $line = $sale->lines()->with(['product', 'variant'])->firstOrFail();
        $summary = '3 Yr RD · 3 Yr Warranty · Type-C OTG';

        $this->assertSame([
            'rd_service' => '3yr_rd',
            'warranty' => '3yr_warranty',
            'otg' => 'type_c_otg',
        ], $line->addons);
        $this->assertSame($summary, $line->addonsSummary());
        $this->assertStringContainsString('['.$summary.']', $line->catalogLabel());

        $this->actingAs($this->seller)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('['.$summary.']', false);

        $this->actingAs($this->seller)
            ->get(route('pos.sales.invoice', $sale))
            ->assertOk()
            ->assertSee('['.$summary.']', false);

        $invoice = app(StatutoryInvoiceService::class)->issueFromPosSale($sale->fresh(), $this->seller);
        $item = StatutoryInvoiceItem::query()->where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertStringContainsString('['.$summary.']', (string) $item->description);
    }

    public function test_invalid_addon_keys_are_rejected_with_422(): void
    {
        $this->actingAs($this->seller)
            ->postJson(route('pos.counter.store'), $this->salePayload([
                'idempotency_key' => 'addon-invalid-1',
                'lines' => [[
                    'product_id' => $this->serializedProduct->id,
                    'qty' => 1,
                    'serials' => "ADDON-001\n",
                    'addons' => [
                        'rd_service' => 'lifetime_rd',
                        'warranty' => 'lifetime_warranty',
                        'otg' => 'lightning_otg',
                    ],
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'lines.0.addons.rd_service',
                'lines.0.addons.warranty',
                'lines.0.addons.otg',
            ]);

        $this->assertSame(0, InventorySale::query()->count());
    }

    public function test_serialized_units_with_different_addons_stay_distinct_and_matching_addons_merge(): void
    {
        $this->actingAs($this->seller)
            ->post(route('pos.counter.store'), $this->salePayload([
                'idempotency_key' => 'addon-distinct-1',
                'lines' => [
                    [
                        'product_id' => $this->serializedProduct->id,
                        'qty' => 1,
                        'serials' => "ADDON-001\n",
                        'addons' => ['rd_service' => '1yr_rd'],
                    ],
                    [
                        'product_id' => $this->serializedProduct->id,
                        'qty' => 1,
                        'serials' => "ADDON-002\n",
                        'addons' => ['rd_service' => '3yr_rd'],
                    ],
                ],
            ]))
            ->assertRedirect();

        $distinct = InventorySale::query()->where('idempotency_key', 'addon-distinct-1')->firstOrFail();
        $this->assertSame(2, $distinct->lines()->count());
        $this->assertEqualsCanonicalizing(
            [
                ['rd_service' => '1yr_rd'],
                ['rd_service' => '3yr_rd'],
            ],
            $distinct->lines()->get()->map(fn ($line) => $line->addons)->all(),
        );

        $this->actingAs($this->seller)
            ->post(route('pos.counter.store'), $this->salePayload([
                'idempotency_key' => 'addon-merge-1',
                'customer_phone' => '9999900302',
                'lines' => [
                    [
                        'product_id' => $this->serializedProduct->id,
                        'qty' => 1,
                        'serials' => "ADDON-003\n",
                        'addons' => ['warranty' => '2yr_warranty'],
                    ],
                    [
                        'product_id' => $this->serializedProduct->id,
                        'qty' => 1,
                        'serials' => "ADDON-004\n",
                        'addons' => ['warranty' => '2yr_warranty'],
                    ],
                ],
            ]))
            ->assertRedirect();

        $merged = InventorySale::query()->where('idempotency_key', 'addon-merge-1')->firstOrFail();
        $line = $merged->lines()->firstOrFail();
        $this->assertSame(1, $merged->lines()->count());
        $this->assertSame(2, $line->qty);
        $this->assertSame(['warranty' => '2yr_warranty'], $line->addons);
    }

    public function test_upi_intent_preserves_line_addons(): void
    {
        $account = $this->receivingAccount();

        $this->actingAs($this->seller)
            ->post(route('pos.counter.store'), $this->salePayload([
                'payment_method' => 'UPI',
                'receiving_bank_account_id' => $account->id,
                'idempotency_key' => 'addon-upi-1',
                'lines' => [[
                    'product_id' => $this->serializedProduct->id,
                    'qty' => 1,
                    'serials' => "ADDON-001\n",
                    'addons' => [
                        'rd_service' => '3yr_rd',
                        'warranty' => '3yr_warranty',
                        'otg' => 'type_c_otg',
                    ],
                ]],
            ]))
            ->assertRedirect();

        $intent = PosPaymentIntent::query()->firstOrFail();
        $payloadLines = $intent->cart_payload['lines'] ?? [];

        $this->assertCount(1, $payloadLines);
        $this->assertSame([
            'rd_service' => '3yr_rd',
            'warranty' => '3yr_warranty',
            'otg' => 'type_c_otg',
        ], $payloadLines[0]['addons'] ?? null);
        $this->assertSame(0, InventorySale::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function salePayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'branch_id' => $this->branch->id,
            'customer_name' => 'Addon Buyer',
            'customer_phone' => '9999900301',
            'payment_method' => 'CASH',
            'idempotency_key' => 'addon-default',
            'place_of_supply_state' => 'Delhi',
            'lines' => [[
                'product_id' => $this->serializedProduct->id,
                'qty' => 1,
                'serials' => "ADDON-001\n",
            ]],
        ], $overrides);
    }

    private function receivingAccount(): FinanceBankAccount
    {
        $account = FinanceBankAccount::query()->create([
            'bank_name' => 'Addon Receive Bank',
            'account_name' => 'Addon Collection',
            'last_four' => '0000',
            'is_active' => true,
        ]);

        FinanceBankAccountUpiProfile::query()->create([
            'finance_bank_account_id' => $account->id,
            'vpa' => 'addon-desk@upi',
            'payee_name' => 'Addon Desk Payee',
            'is_enabled' => true,
        ]);

        return $account->fresh('upiProfile') ?? $account;
    }
}
