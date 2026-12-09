<?php

namespace Tests\Feature\Finance;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventoryCustomer;
use App\Models\PaymentAllocation;
use App\Models\StatutoryInvoice;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FinanceCustomerPaymentOlderInvoiceLookupTest extends TestCase
{
    use RefreshDatabase;

    private const OLDER_INVOICE_NUMBER = 'INV-0767727';

    private const OLDER_BUYER_NAME = 'SUN TECHNOLOGIES';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
    }

    public function test_older_invoice_outside_latest_hundred_stays_selected_and_can_be_paid(): void
    {
        [$customer, $older] = $this->seedOlderInvoiceBehindLatestHundred();

        $this->actingAs($this->admin)
            ->get(route('finance.payments.index'))
            ->assertOk()
            ->assertDontSee('INV-0767727 — Desk POS', false)
            ->assertSee('INV-NEW-0101', false)
            ->assertDontSee('INV-NEW-0001', false);

        $page = $this->actingAs($this->admin)
            ->get(route('finance.payments.index', ['invoice_id' => $older->id]));

        $page->assertOk()
            ->assertSee('INV-0767727 — Desk POS — SUN TECHNOLOGIES', false)
            ->assertSee('INV-NEW-0101', false)
            ->assertDontSee('INV-NEW-0001', false)
            ->assertSee('name="q"', false)
            ->assertSee('Search invoice # or buyer name (e.g. INV-0767727)', false)
            ->assertSee('Outstanding on selected invoice', false);

        $this->assertInvoiceOptionSelected($page, $older->id);

        $this->actingAs($this->admin)
            ->followingRedirects()
            ->post(route('finance.payments.store'), [
                'customer_id' => $customer->id,
                'statutory_invoice_id' => $older->id,
                'amount' => '118.00',
                'method' => 'Cash',
                'payment_date' => '2026-12-09',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertSee('Payment recorded. Outstanding: ₹0.00', false)
            ->assertSee('INV-0767727 — Desk POS — SUN TECHNOLOGIES', false);

        $this->assertTrue(
            PaymentAllocation::query()->where('statutory_invoice_id', $older->id)->where('amount', 118)->exists(),
        );

        $stillSelected = $this->actingAs($this->admin)
            ->get(route('finance.payments.index', ['invoice_id' => $older->id]));
        $stillSelected->assertOk();
        $this->assertInvoiceOptionSelected($stillSelected, $older->id);
    }

    public function test_invoice_search_finds_invoice_older_than_latest_hundred_by_number_or_buyer(): void
    {
        [, $older] = $this->seedOlderInvoiceBehindLatestHundred();

        StatutoryInvoice::query()->create([
            'invoice_number' => 'INV-BOX-0767727',
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => StatutoryInvoiceSourceType::External,
            'source_id' => 'box-sun-technologies',
            'idempotency_key' => 'box-sun-technologies',
            'buyer_name' => self::OLDER_BUYER_NAME,
            'invoice_value' => 118,
            'taxable_value' => 100,
            'issued_at' => Carbon::parse('2026-12-09 12:00:00'),
        ]);

        $byNumber = $this->actingAs($this->admin)
            ->get(route('finance.payments.index', ['q' => 'inv-0767727']));

        $byNumber->assertOk()
            ->assertSee('INV-0767727 — Desk POS — SUN TECHNOLOGIES', false)
            ->assertDontSee('INV-NEW-0101', false)
            ->assertDontSee('INV-BOX-0767727', false)
            ->assertSee('value="inv-0767727"', false);

        $this->assertStringContainsString('value="'.$older->id.'"', (string) $byNumber->getContent());

        $byBuyer = $this->actingAs($this->admin)
            ->get(route('finance.payments.index', ['q' => 'sun technologies']));

        $byBuyer->assertOk()
            ->assertSee('INV-0767727 — Desk POS — SUN TECHNOLOGIES', false)
            ->assertDontSee('INV-NEW-0101', false)
            ->assertDontSee('INV-BOX-0767727', false);

        $unmatched = $this->actingAs($this->admin)
            ->get(route('finance.payments.index', [
                'invoice_id' => $older->id,
                'q' => 'no-such-buyer',
            ]));

        $unmatched->assertOk()
            ->assertSee('INV-0767727 — Desk POS — SUN TECHNOLOGIES', false)
            ->assertDontSee('INV-NEW-0101', false);

        $this->assertInvoiceOptionSelected($unmatched, $older->id);
    }

    private function assertInvoiceOptionSelected(TestResponse $response, int $invoiceId): void
    {
        $this->assertMatchesRegularExpression(
            '/<option value="'.$invoiceId.'"\s+selected>/',
            (string) $response->getContent(),
        );
    }

    /**
     * @return array{0: InventoryCustomer, 1: StatutoryInvoice}
     */
    private function seedOlderInvoiceBehindLatestHundred(): array
    {
        $customer = InventoryCustomer::query()->create([
            'name' => self::OLDER_BUYER_NAME,
            'phone' => '9811107677',
        ]);

        $older = StatutoryInvoice::query()->create([
            'invoice_number' => self::OLDER_INVOICE_NUMBER,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::External,
            'source_id' => 'sun-technologies-0767727',
            'idempotency_key' => 'sun-technologies-0767727',
            'buyer_name' => self::OLDER_BUYER_NAME,
            'buyer_phone' => '9811107677',
            'invoice_value' => 118,
            'taxable_value' => 100,
            'issued_at' => Carbon::parse('2026-08-15 09:00:00'),
        ]);

        $rows = [];
        $now = now();
        for ($i = 1; $i <= 101; $i++) {
            $channel = $i % 2 === 0
                ? StatutoryInvoiceChannel::DeskService->value
                : StatutoryInvoiceChannel::DeskPos->value;

            $rows[] = [
                'invoice_number' => sprintf('INV-NEW-%04d', $i),
                'document_type' => StatutoryInvoiceDocumentType::TaxInvoice->value,
                'status' => StatutoryInvoiceStatus::Issued->value,
                'channel' => $channel,
                'source_type' => StatutoryInvoiceSourceType::External->value,
                'source_id' => 'newer-'.$i,
                'idempotency_key' => 'newer-'.$i,
                'buyer_name' => 'Newer Buyer '.$i,
                'invoice_value' => 10,
                'taxable_value' => 10,
                'issued_at' => Carbon::parse('2026-12-01 00:00:00')->addMinutes($i)->toDateTimeString(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        StatutoryInvoice::query()->insert($rows);

        return [$customer, $older];
    }
}
