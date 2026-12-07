<?php

namespace Tests\Feature\Pos;

use App\Enums\FinanceAccountType;
use App\Enums\FinanceJournalSourceType;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\InventorySaleStatus;
use App\Enums\InventorySerialStatus;
use App\Enums\PosCustomerRequestedSerialExchangeStatutoryTreatment;
use App\Enums\PosSerialSwapReturnedCondition;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\AuditLog;
use App\Models\FinanceAccount;
use App\Models\FinanceJournal;
use App\Models\FinanceJournalLine;
use App\Models\InventoryBranch;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;
use App\Models\InventoryProductVariant;
use App\Models\InventoryReservation;
use App\Models\InventorySale;
use App\Models\InventorySaleSerial;
use App\Models\InventorySerial;
use App\Models\InventoryStockBalance;
use App\Models\InventoryUserBranch;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosSaleSerialSwapTest extends TestCase
{
    use RefreshDatabase;

    private InventoryBranch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->branch = InventoryBranch::query()->create([
            'code' => 'DELHI-RETAIL',
            'name' => 'Delhi retail',
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function swapActors(): array
    {
        return [
            'admin resaleable' => [RolePermissionSeeder::ROLE_ADMIN, PosSerialSwapReturnedCondition::Resaleable->value],
            'admin defective' => [RolePermissionSeeder::ROLE_ADMIN, PosSerialSwapReturnedCondition::Defective->value],
            'superadmin resaleable' => [RolePermissionSeeder::ROLE_SUPERADMIN, PosSerialSwapReturnedCondition::Resaleable->value],
            'superadmin defective' => [RolePermissionSeeder::ROLE_SUPERADMIN, PosSerialSwapReturnedCondition::Defective->value],
        ];
    }

    #[DataProvider('swapActors')]
    public function test_admin_roles_swap_completed_pos_sale_without_touching_gst_or_finance(string $role, string $condition): void
    {
        [$sale, $actor, $assignment, $originalNo, $replacementNo, $invoice, $journal] = $this->pos6754Fixture($role);
        $this->revokeSerialExchangePermissions($role);
        $this->assertFalse($actor->fresh()->can(RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE));

        $availableBefore = $this->availableQty($sale);
        $invoiceCount = StatutoryInvoice::query()->count();
        $journalCount = FinanceJournal::query()->count();
        $invoiceBefore = $invoice->fresh()->getAttributes();
        $journalBefore = $journal->fresh()->getAttributes();
        $journalLinesBefore = FinanceJournalLine::query()->where('journal_id', $journal->id)->get()->map->getAttributes()->all();
        $saleTotal = (string) $sale->total;
        $assignmentId = $assignment->id;

        $this->actingAs($actor)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('Swap Serial');

        $this->actingAs($actor)
            ->getJson(route('pos.sales.swap-serials.search', $sale).'?'.http_build_query([
                'sale_serial_id' => $assignment->id,
                'q' => 'LN2505155964',
            ]))
            ->assertOk()
            ->assertJsonFragment(['serial_number' => $replacementNo])
            ->assertJsonMissing(['serial_number' => $originalNo]);

        $this->actingAs($actor)
            ->post(route('pos.sales.swap-serials.store', $sale), [
                'inventory_sale_serial_id' => $assignment->id,
                'replacement_serial_number' => $replacementNo,
                'returned_unit_condition' => $condition,
                'reason' => 'Customer brought the wrong unit back to the counter.',
                'idempotency_key' => 'swap-'.$role.'-'.$condition,
            ])
            ->assertRedirect(route('pos.sales.show', $sale));

        $sale->refresh();
        $invoice->refresh();
        $journal->refresh();
        $original = InventorySerial::query()->where('serial_number', $originalNo)->firstOrFail();
        $replacement = InventorySerial::query()->where('serial_number', $replacementNo)->firstOrFail();
        $expectedStatus = $condition === PosSerialSwapReturnedCondition::Defective->value
            ? InventorySerialStatus::Damaged
            : InventorySerialStatus::Available;

        $this->assertSame(InventorySaleStatus::Completed, $sale->status);
        $this->assertSame($saleTotal, (string) $sale->total);
        $this->assertSame($journal->id, $sale->finance_journal_id);
        $this->assertSame($invoice->id, $sale->statutory_invoice_id);
        $this->assertSame($invoiceBefore, $invoice->getAttributes());
        $this->assertSame($journalBefore, $journal->getAttributes());
        $this->assertSame($journalLinesBefore, FinanceJournalLine::query()->where('journal_id', $journal->id)->get()->map->getAttributes()->all());
        $this->assertSame('INV-0767321', $invoice->invoice_number);
        $this->assertSame(StatutoryInvoiceStatus::Issued, $invoice->status);
        $this->assertSame('31445', $journal->journal_no);
        $this->assertSame($invoiceCount, StatutoryInvoice::query()->count());
        $this->assertSame($journalCount, FinanceJournal::query()->count());

        $this->assertSame($expectedStatus, $original->status);
        $this->assertSame(InventorySerialStatus::Sold, $replacement->status);
        $this->assertSame($assignmentId, InventorySaleSerial::query()->where('sale_id', $sale->id)->value('id'));
        $this->assertSame($replacement->id, (int) InventorySaleSerial::query()->where('sale_id', $sale->id)->value('serial_id'));
        $this->assertSame(
            $condition === PosSerialSwapReturnedCondition::Defective->value ? $availableBefore - 1 : $availableBefore,
            $this->availableQty($sale),
        );

        $this->assertSame(
            1,
            InventoryMovement::query()
                ->where('type', InventoryMovementType::PosCustomerSerialExchangeRestore)
                ->where('serial_id', $original->id)
                ->where('to_status', $expectedStatus->value)
                ->count(),
        );
        $this->assertSame(
            1,
            InventoryMovement::query()
                ->where('type', InventoryMovementType::PosCustomerSerialExchangeAssign)
                ->where('serial_id', $replacement->id)
                ->where('qty', -1)
                ->count(),
        );

        $audit = AuditLog::query()->where('event', 'pos.sale.serial_swapped')->where('auditable_id', $sale->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame($actor->id, $audit->user_id);
        $this->assertSame($condition, $audit->new_values['condition']);
        $this->assertSame('Customer brought the wrong unit back to the counter.', $audit->new_values['reason']);
        $this->assertSame(
            PosCustomerRequestedSerialExchangeStatutoryTreatment::SerialOnlyNoInvoiceChange->value,
            $audit->new_values['statutory_treatment'],
        );

        $this->actingAs($actor)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('Swapped from '.$originalNo.' → '.$replacementNo.' by Avinash', false);
    }

    public function test_double_submit_does_not_swap_twice(): void
    {
        [$sale, $actor, $assignment, $originalNo, $replacementNo] = $this->pos6754Fixture(RolePermissionSeeder::ROLE_ADMIN);
        $payload = [
            'inventory_sale_serial_id' => $assignment->id,
            'replacement_serial_number' => $replacementNo,
            'returned_unit_condition' => PosSerialSwapReturnedCondition::Resaleable->value,
            'reason' => 'Counter double-click.',
            'idempotency_key' => 'swap-double-submit',
        ];

        $this->actingAs($actor)
            ->post(route('pos.sales.swap-serials.store', $sale), $payload)
            ->assertRedirect(route('pos.sales.show', $sale));

        $availableAfter = $this->availableQty($sale->fresh());

        $this->actingAs($actor)
            ->post(route('pos.sales.swap-serials.store', $sale), $payload)
            ->assertRedirect(route('pos.sales.show', $sale));

        $this->assertSame($availableAfter, $this->availableQty($sale->fresh()));
        $this->assertSame(1, InventoryMovement::query()->where('type', InventoryMovementType::PosCustomerSerialExchangeRestore)->count());
        $this->assertSame(1, InventoryMovement::query()->where('type', InventoryMovementType::PosCustomerSerialExchangeAssign)->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'pos.sale.serial_swapped')->count());
        $this->assertSame(InventorySerialStatus::Available, InventorySerial::query()->where('serial_number', $originalNo)->firstOrFail()->status);
        $this->assertSame(InventorySerialStatus::Sold, InventorySerial::query()->where('serial_number', $replacementNo)->firstOrFail()->status);
    }

    public function test_wrong_sku_branch_variant_reserved_and_sold_replacements_are_rejected(): void
    {
        [$sale, $actor, $assignment, $originalNo] = $this->pos6754Fixture(RolePermissionSeeder::ROLE_ADMIN);
        $product = InventoryProduct::query()->where('sku', 'RBPB1000L1')->firstOrFail();
        $stock = app(InventoryStockService::class);

        $otherProduct = InventoryProduct::query()->create([
            'sku' => 'OTHER-SKU',
            'name' => 'Other',
            'is_serialized' => true,
            'is_active' => true,
        ]);
        $stock->stockInSerialized($otherProduct, $this->branch, ['WRONG-SKU'], $actor);

        $otherBranch = InventoryBranch::query()->create([
            'code' => 'MUM-RETAIL',
            'name' => 'Mumbai retail',
            'is_active' => true,
        ]);
        $stock->stockInSerialized($product, $otherBranch, ['WRONG-BRANCH'], $actor);

        $variant = InventoryProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'RBPB1000L1-BLK',
            'name' => 'Black',
            'unit_price' => 3894,
            'is_active' => true,
        ]);
        $stock->stockInSerialized($product, $this->branch, ['WRONG-VARIANT'], $actor, $variant);

        $stock->stockInSerialized($product, $this->branch, ['RESERVED-SN'], $actor);
        $reservation = InventoryReservation::query()->create([
            'reservation_no' => 'RSV-SWAP-1',
            'branch_id' => $this->branch->id,
            'status' => InventoryReservationStatus::Active,
            'created_by' => $actor->id,
        ]);
        InventorySerial::query()->where('serial_number', 'RESERVED-SN')->update([
            'status' => InventorySerialStatus::Reserved,
            'reserved_reservation_id' => $reservation->id,
        ]);

        $stock->stockInSerialized($product, $this->branch, ['ALREADY-SOLD'], $actor);
        InventorySerial::query()->where('serial_number', 'ALREADY-SOLD')->update([
            'status' => InventorySerialStatus::Sold,
        ]);

        $search = $this->actingAs($actor)
            ->getJson(route('pos.sales.swap-serials.search', $sale).'?'.http_build_query([
                'sale_serial_id' => $assignment->id,
                'q' => '',
            ]))
            ->assertOk()
            ->json('serials');
        $numbers = collect($search)->pluck('serial_number')->all();
        $this->assertContains('LN2505155964', $numbers);
        $this->assertNotContains('WRONG-SKU', $numbers);
        $this->assertNotContains('WRONG-BRANCH', $numbers);
        $this->assertNotContains('WRONG-VARIANT', $numbers);
        $this->assertNotContains('RESERVED-SN', $numbers);
        $this->assertNotContains('ALREADY-SOLD', $numbers);
        $this->assertNotContains($originalNo, $numbers);

        foreach (['WRONG-SKU', 'WRONG-BRANCH', 'WRONG-VARIANT', 'RESERVED-SN', 'ALREADY-SOLD'] as $index => $serial) {
            $this->actingAs($actor)
                ->from(route('pos.sales.show', $sale))
                ->post(route('pos.sales.swap-serials.store', $sale), [
                    'inventory_sale_serial_id' => $assignment->id,
                    'replacement_serial_number' => $serial,
                    'returned_unit_condition' => PosSerialSwapReturnedCondition::Resaleable->value,
                    'reason' => 'Should be rejected.',
                    'idempotency_key' => 'reject-'.$index,
                ])
                ->assertRedirect(route('pos.sales.show', $sale))
                ->assertSessionHasErrors();
        }

        $this->assertSame(InventorySerialStatus::Sold, InventorySerial::query()->where('serial_number', $originalNo)->firstOrFail()->status);
        $this->assertSame(0, AuditLog::query()->where('event', 'pos.sale.serial_swapped')->count());
        $this->assertSame(
            0,
            InventoryMovement::query()->whereIn('type', [
                InventoryMovementType::PosCustomerSerialExchangeRestore,
                InventoryMovementType::PosCustomerSerialExchangeAssign,
            ])->count(),
        );
    }

    public function test_agent_is_forbidden_and_does_not_see_swap_serial(): void
    {
        [$sale, , $assignment] = $this->pos6754Fixture(RolePermissionSeeder::ROLE_ADMIN);

        $agent = User::factory()->create(['is_active' => true, 'name' => 'Counter Agent']);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $agent->givePermissionTo(RolePermissionSeeder::PERMISSION_POS_VIEW);
        InventoryUserBranch::query()->create([
            'user_id' => $agent->id,
            'branch_id' => $this->branch->id,
        ]);

        $this->actingAs($agent)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertDontSee('Swap Serial');

        $this->actingAs($agent)
            ->getJson(route('pos.sales.swap-serials.search', $sale).'?'.http_build_query([
                'sale_serial_id' => $assignment->id,
                'q' => 'LN',
            ]))
            ->assertForbidden();

        $this->actingAs($agent)
            ->post(route('pos.sales.swap-serials.store', $sale), [
                'inventory_sale_serial_id' => $assignment->id,
                'replacement_serial_number' => 'LN2505155964',
                'returned_unit_condition' => PosSerialSwapReturnedCondition::Resaleable->value,
                'reason' => 'Agent must not swap.',
                'idempotency_key' => 'agent-denied',
            ])
            ->assertForbidden();

        $operationsAdmin = User::factory()->create(['is_active' => true]);
        $operationsAdmin->assignRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);

        $this->actingAs($operationsAdmin)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertDontSee('Swap Serial');

        $this->actingAs($operationsAdmin)
            ->post(route('pos.sales.swap-serials.store', $sale), [
                'inventory_sale_serial_id' => $assignment->id,
                'replacement_serial_number' => 'LN2505155964',
                'returned_unit_condition' => PosSerialSwapReturnedCondition::Defective->value,
                'reason' => 'Operations admin must not swap.',
                'idempotency_key' => 'ops-denied',
            ])
            ->assertForbidden();

        $this->assertSame(0, AuditLog::query()->where('event', 'pos.sale.serial_swapped')->count());
    }

    private function revokeSerialExchangePermissions(string $roleName): void
    {
        $role = Role::findByName($roleName);
        $role->revokePermissionTo([
            RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_EXECUTE,
            RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_ATTEST,
            RolePermissionSeeder::PERMISSION_POS_CUSTOMER_SERIAL_EXCHANGE_STATUTORY,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function availableQty(InventorySale $sale): int
    {
        return (int) InventoryStockBalance::query()
            ->where('product_id', $sale->lines()->value('product_id'))
            ->where('branch_id', $sale->branch_id)
            ->whereNull('variant_id')
            ->value('available_qty');
    }

    /**
     * @return array{0: InventorySale, 1: User, 2: InventorySaleSerial, 3: string, 4: string, 5: StatutoryInvoice, 6: FinanceJournal}
     */
    private function pos6754Fixture(string $role): array
    {
        $actor = User::factory()->create([
            'is_active' => true,
            'name' => 'Avinash',
        ]);
        $actor->assignRole($role);

        $product = InventoryProduct::query()->create([
            'sku' => 'RBPB1000L1',
            'name' => 'Power bank',
            'gst_percentage' => 18,
            'unit_price' => 3894,
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $originalNo = 'LN2505154833';
        $replacementNo = 'LN2505155964';
        $stock = app(InventoryStockService::class);
        $stock->stockInSerialized($product, $this->branch, [$originalNo, $replacementNo], $actor);

        $sale = app(PosSaleService::class)->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Buyer', 'phone' => '99999006754'],
            lines: [['product_id' => $product->id, 'qty' => 1, 'serials' => [$originalNo]]],
            paymentMethod: 'Cash',
            actor: $actor,
        );
        $sale->update(['sale_no' => 'POS-6754']);
        $sale->refresh();

        $journal = $sale->financeJournal;
        if ($journal === null) {
            $account = FinanceAccount::query()->create([
                'code' => 'CASH-SWAP',
                'name' => 'Cash',
                'type' => FinanceAccountType::Asset,
                'is_system' => true,
                'is_active' => true,
            ]);
            $journal = FinanceJournal::query()->create([
                'journal_no' => '31445',
                'entry_date' => '2026-12-07',
                'memo' => 'POS-6754',
                'source_type' => FinanceJournalSourceType::PosSale,
                'source_id' => $sale->id,
                'idempotency_key' => 'journal-31445',
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            FinanceJournalLine::query()->create([
                'journal_id' => $journal->id,
                'account_id' => $account->id,
                'debit' => '15576.00',
                'credit' => '0.00',
                'description' => 'POS-6754',
                'line_no' => 1,
            ]);
            $sale->update(['finance_journal_id' => $journal->id]);
        } else {
            $journal->update(['journal_no' => '31445']);
        }

        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-0767321',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'inventory_sale_id' => $sale->id,
            'source_type' => StatutoryInvoiceSourceType::InventorySale,
            'source_id' => (string) $sale->id,
            'idempotency_key' => 'inv-0767321',
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Seller',
            'buyer_name' => 'Buyer',
            'billing_address' => 'Addr',
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => '3296.61',
            'tax_total' => '593.39',
            'invoice_value' => '3890.00',
            'finance_journal_id' => $journal->id,
            'issued_at' => now(),
        ]);
        $sale->update([
            'statutory_invoice_id' => $invoice->id,
            'finance_journal_id' => $journal->id,
        ]);

        $assignment = InventorySaleSerial::query()->where('sale_id', $sale->id)->firstOrFail();

        return [$sale->fresh(), $actor->fresh(), $assignment, $originalNo, $replacementNo, $invoice->fresh(), $journal->fresh()];
    }
}
