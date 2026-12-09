<?php

namespace Tests\Feature\Finance;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\CustomerPayment;
use App\Models\InventoryCustomer;
use App\Models\PaymentAllocation;
use App\Models\StatutoryInvoice;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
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
            ->assertSee('Outstanding on selected invoice', false)
            ->assertSee('id="payment-amount-input"', false)
            ->assertSee('value="118.00"', false)
            ->assertSee('HDFC M', false)
            ->assertSee('IndusInd', false)
            ->assertDontSee('name="bank_name"', false)
            ->assertDontSee('name="bank_branch"', false);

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

    /**
     * @return array<string, array{0: string, 1: ?string, 2: ?string}>
     */
    public static function receiptMethods(): array
    {
        return [
            'HDFC M' => ['HDFC M', 'HDFC', 'Mumbai'],
            'HDFC D' => ['HDFC D', 'HDFC', 'Delhi'],
            'IndusInd' => ['IndusInd', 'IndusInd', null],
            'Cash' => ['Cash', null, null],
            'UPI' => ['UPI', null, null],
        ];
    }

    #[DataProvider('receiptMethods')]
    public function test_receipt_method_stores_bank_defaults_and_returns_to_finance(string $method, ?string $bankName, ?string $bankBranch): void
    {
        [$customer, $invoice] = $this->payableInvoice('INV-METHOD-'.substr(md5($method), 0, 6), 250);

        $this->actingAs($this->admin)
            ->post(route('finance.payments.store'), [
                'customer_id' => $customer->id,
                'statutory_invoice_id' => $invoice->id,
                'amount' => '250.00',
                'method' => $method,
                'payment_date' => '2026-12-09',
                'reference' => 'UTR-'.$method,
                'notes' => 'Counter receipt',
                'return_to' => '/finance/receivables?status=open',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect('/finance/receivables?status=open')
            ->assertSessionHas('status');

        $payment = CustomerPayment::query()->where('customer_id', $customer->id)->first();
        $this->assertNotNull($payment);
        $this->assertSame($method, $payment->method);
        $this->assertSame($bankName, $payment->bank_name);
        $this->assertSame($bankBranch, $payment->bank_branch);
        $this->assertSame('UTR-'.$method, $payment->reference);
        $this->assertSame('Counter receipt', $payment->notes);
        $this->assertSame('250.00', number_format((float) $payment->amount, 2, '.', ''));
    }

    public function test_explicit_bank_fields_and_legacy_bank_transfer_are_preserved(): void
    {
        [$customer, $invoice] = $this->payableInvoice('INV-LEGACY-BANK', 80);

        $this->actingAs($this->admin)
            ->post(route('finance.payments.store'), [
                'customer_id' => $customer->id,
                'statutory_invoice_id' => $invoice->id,
                'amount' => '40.00',
                'method' => 'HDFC M',
                'bank_name' => 'Custom Bank',
                'bank_branch' => 'Custom Branch',
                'payment_date' => '2026-12-09',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect();

        $overridden = CustomerPayment::query()->whereNull('reference')->where('method', 'HDFC M')->first();
        $this->assertNotNull($overridden);
        $this->assertSame('Custom Bank', $overridden->bank_name);
        $this->assertSame('Custom Branch', $overridden->bank_branch);

        $this->actingAs($this->admin)
            ->post(route('finance.payments.store'), [
                'customer_id' => $customer->id,
                'statutory_invoice_id' => $invoice->id,
                'amount' => '40.00',
                'method' => 'Bank Transfer',
                'reference' => 'NEFT-LEGACY-1',
                'bank_name' => 'HDFC Bank',
                'bank_branch' => 'Connaught Place',
                'payment_date' => '2026-12-09',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $legacy = CustomerPayment::query()->where('reference', 'NEFT-LEGACY-1')->first();
        $this->assertNotNull($legacy);
        $this->assertSame('Bank Transfer', $legacy->method);
        $this->assertSame('HDFC Bank', $legacy->bank_name);
        $this->assertSame('Connaught Place', $legacy->bank_branch);
    }

    public function test_unknown_method_and_external_return_to_are_rejected(): void
    {
        [$customer, $invoice] = $this->payableInvoice('INV-REJECT-RETURN', 90);

        $this->actingAs($this->admin)
            ->from(route('finance.payments.index', ['invoice_id' => $invoice->id]))
            ->post(route('finance.payments.store'), [
                'customer_id' => $customer->id,
                'statutory_invoice_id' => $invoice->id,
                'amount' => '90.00',
                'method' => 'CARD',
                'payment_date' => '2026-12-09',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('finance.payments.index', ['invoice_id' => $invoice->id]))
            ->assertSessionHasErrors('method');

        foreach (['https://evil.example/phish', '//evil.example/finance/receivables', '/admin/users', '/finance/../admin'] as $returnTo) {
            $this->actingAs($this->admin)
                ->from(route('finance.payments.index', ['invoice_id' => $invoice->id]))
                ->post(route('finance.payments.store'), [
                    'customer_id' => $customer->id,
                    'statutory_invoice_id' => $invoice->id,
                    'amount' => '90.00',
                    'method' => 'Cash',
                    'payment_date' => '2026-12-09',
                    'return_to' => $returnTo,
                    'idempotency_key' => (string) Str::uuid(),
                ])
                ->assertRedirect(route('finance.payments.index', ['invoice_id' => $invoice->id]))
                ->assertSessionHasErrors('return_to');
        }

        $this->assertSame(0, CustomerPayment::query()->count());
    }

    public function test_customer_query_scopes_the_invoice_list_and_prefills_customer_id(): void
    {
        [$customer, $invoice] = $this->payableInvoice('INV-SCOPE-OWN', 40);
        [$otherCustomer, $otherInvoice] = $this->payableInvoice('INV-SCOPE-OTHER', 70);

        $page = $this->actingAs($this->admin)
            ->get(route('finance.payments.index', ['customer_id' => $customer->id]));

        $page->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringContainsString($invoice->invoice_number, $html);
        $this->assertStringNotContainsString($otherInvoice->invoice_number, $html);
        $this->assertMatchesRegularExpression(
            '/name="customer_id"[^>]*value="'.$customer->id.'"/',
            $html,
        );
        $this->assertNotSame($customer->id, $otherCustomer->id);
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
    private function payableInvoice(string $number, float $value): array
    {
        $phone = '9'.str_pad((string) (abs(crc32($number)) % 1000000000), 9, '0', STR_PAD_LEFT);
        $customer = InventoryCustomer::query()->create([
            'name' => 'Buyer '.$number,
            'phone' => $phone,
        ]);
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => $number,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskPos,
            'source_type' => StatutoryInvoiceSourceType::External,
            'source_id' => $number,
            'idempotency_key' => $number,
            'buyer_name' => $customer->name,
            'buyer_phone' => $phone,
            'invoice_value' => $value,
            'taxable_value' => $value,
            'issued_at' => Carbon::parse('2026-12-01 10:00:00'),
        ]);

        return [$customer, $invoice];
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
