<?php

namespace Tests\Feature\CashBook;

use App\Enums\CashBookEntryStatus;
use App\Enums\CashBookEntryType;
use App\Enums\CashBookExpenseCategory;
use App\Enums\CashBookHandoverStatus;
use App\Enums\CashBookIncomeSource;
use App\Enums\FinanceExpenseStatus;
use App\Enums\FinanceJournalSourceType;
use App\Models\CashBookEntry;
use App\Models\CashBookHandover;
use App\Models\CashDailyClosing;
use App\Models\FinanceAccount;
use App\Models\FinanceExpenseCategory;
use App\Models\FinanceJournal;
use App\Models\FinanceJournalLine;
use App\Models\FinancePaymentMethod;
use App\Models\User;
use App\Services\Finance\FinanceDashboardKpiService;
use App\Services\Finance\GlCashOnHandBalanceService;
use App\Services\Storage\CloudflareR2Client;
use Database\Seeders\FinanceChartOfAccountsSeeder;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;

class CashBookP20RedesignTest extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    private User $superAdmin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->disableRequestForgeryProtection();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);

        $this->superAdmin = User::factory()->create(['is_active' => true, 'email' => 'ravi@example.com']);
        $this->superAdmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->agent = User::factory()->create(['is_active' => true, 'email' => 'agent@example.com']);
        $this->agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
    }

    public function test_gl_1000_balance_matches_dashboard_cash_book_and_cash_ledger(): void
    {
        $this->seedGlCashBalance('1300.00');

        $gl = app(GlCashOnHandBalanceService::class)->balance();
        $this->assertSame(1300.0, $gl);

        $html = $this->actingAs($this->superAdmin)
            ->get(route('finance.dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('₹1,300.00', $html);

        $this->actingAs($this->superAdmin)
            ->get(route('cash-book.index'))
            ->assertOk()
            ->assertSee('₹1,300.00', false);

        $this->actingAs($this->superAdmin)
            ->get(route('finance.cash.index'))
            ->assertOk()
            ->assertSee('1,300.00', false);
    }

    public function test_agent_sees_only_own_cash_book_and_forbidden_on_company_finance_routes(): void
    {
        CashBookEntry::query()->create([
            'entry_no' => 'CB-OWN',
            'type' => CashBookEntryType::Income,
            'amount' => '100.00',
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Mine',
            'entry_date' => now()->toDateString(),
            'created_by' => $this->agent->id,
            'status' => CashBookEntryStatus::Posted,
        ]);

        CashBookEntry::query()->create([
            'entry_no' => 'CB-OTHER',
            'type' => CashBookEntryType::Income,
            'amount' => '999.00',
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Other',
            'entry_date' => now()->toDateString(),
            'created_by' => $this->superAdmin->id,
            'status' => CashBookEntryStatus::Posted,
        ]);

        $this->actingAs($this->agent)
            ->get(route('cash-book.index'))
            ->assertOk()
            ->assertSee('My Cash & Expenses')
            ->assertSee('Mine')
            ->assertDontSee('Other');

        $this->actingAs($this->agent)->get(route('finance.dashboard'))->assertForbidden();
        $this->actingAs($this->agent)->get(route('finance.cash.index'))->assertForbidden();
        $this->actingAs($this->agent)->get(route('finance.closings.index'))->assertForbidden();

        $otherEntry = CashBookEntry::query()->where('entry_no', 'CB-OTHER')->firstOrFail();
        $this->actingAs($this->agent)
            ->get(route('cash-book.receipt', $otherEntry))
            ->assertForbidden();
    }

    public function test_receipt_threshold_and_local_upload_with_authorized_stream(): void
    {
        Storage::fake('local');
        $this->mock(CloudflareR2Client::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
        });

        $this->actingAs($this->agent)
            ->from(route('cash-book.create'))
            ->post(route('cash-book.store'), [
                'type' => CashBookEntryType::Expense->value,
                'amount' => '600.00',
                'category' => CashBookExpenseCategory::Tea->value,
                'remark' => 'Tea',
                'entry_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('receipt');

        $this->actingAs($this->agent)
            ->post(route('cash-book.store'), [
                'type' => CashBookEntryType::Expense->value,
                'amount' => '80.00',
                'category' => CashBookExpenseCategory::Tea->value,
                'remark' => 'Small tea',
                'entry_date' => now()->toDateString(),
                'confirmed' => '1',
            ])
            ->assertRedirect(route('cash-book.index'));

        $this->actingAs($this->agent)
            ->post(route('cash-book.store'), [
                'type' => CashBookEntryType::Expense->value,
                'amount' => '600.00',
                'category' => CashBookExpenseCategory::Tea->value,
                'remark' => 'Tea with bill',
                'entry_date' => now()->toDateString(),
                'receipt' => UploadedFile::fake()->image('bill.jpg'),
                'confirmed' => '1',
            ])
            ->assertRedirect(route('cash-book.index'));

        $entry = CashBookEntry::query()->where('amount', '600.00')->firstOrFail();
        $this->assertNotNull($entry->receipt_path);
        $this->assertSame('local', $entry->receipt_disk);
        Storage::disk('local')->assertExists($entry->receipt_path);

        $this->actingAs($this->agent)
            ->get(route('cash-book.receipt', $entry))
            ->assertOk();
    }

    public function test_two_step_review_then_confirm_persists_staged_pdf_receipt(): void
    {
        Storage::fake('local');
        $this->mock(CloudflareR2Client::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
        });

        $expensePayload = [
            'type' => CashBookEntryType::Expense->value,
            'amount' => '750.00',
            'category' => CashBookExpenseCategory::Tea->value,
            'remark' => 'Tea supplies with PDF bill',
            'entry_date' => now()->toDateString(),
            'receipt' => UploadedFile::fake()->create('bill.pdf', 120, 'application/pdf'),
            'confirmed' => '0',
        ];

        $reviewResponse = $this->actingAs($this->agent)
            ->post(route('cash-book.store'), $expensePayload)
            ->assertOk()
            ->assertSee('Review Entry')
            ->assertSee('bill.pdf');

        preg_match('/name="receipt_token" value="([^"]+)"/', $reviewResponse->getContent(), $tokenMatch);
        $receiptToken = $tokenMatch[1] ?? '';
        $this->assertNotSame('', $receiptToken);

        $this->actingAs($this->agent)
            ->post(route('cash-book.store'), [
                'type' => CashBookEntryType::Expense->value,
                'amount' => '750.00',
                'category' => CashBookExpenseCategory::Tea->value,
                'remark' => 'Tea supplies with PDF bill',
                'entry_date' => now()->toDateString(),
                'receipt_token' => $receiptToken,
                'confirmed' => '1',
            ])
            ->assertRedirect(route('cash-book.index'));

        $entry = CashBookEntry::query()->where('amount', '750.00')->firstOrFail();
        $this->assertNotNull($entry->receipt_path);
        $this->assertSame('local', $entry->receipt_disk);
        Storage::disk('local')->assertExists($entry->receipt_path);
    }

    public function test_two_step_confirm_without_receipt_or_token_fails_validation(): void
    {
        $this->actingAs($this->agent)
            ->from(route('cash-book.create'))
            ->post(route('cash-book.store'), [
                'type' => CashBookEntryType::Expense->value,
                'amount' => '750.00',
                'category' => CashBookExpenseCategory::Tea->value,
                'remark' => 'Missing receipt on confirm',
                'entry_date' => now()->toDateString(),
                'confirmed' => '1',
            ])
            ->assertSessionHasErrors('receipt');
    }

    public function test_high_value_expense_by_agent_pending_until_super_admin_approves(): void
    {
        $this->actingAs($this->agent)
            ->post(route('cash-book.store'), [
                'type' => CashBookEntryType::Expense->value,
                'amount' => '2500.00',
                'category' => CashBookExpenseCategory::Miscellaneous->value,
                'remark' => 'Auto fare',
                'entry_date' => now()->toDateString(),
                'receipt' => UploadedFile::fake()->image('fare.jpg'),
                'confirmed' => '1',
            ])
            ->assertRedirect(route('cash-book.index'));

        $entry = CashBookEntry::query()->latest('id')->firstOrFail();
        $this->assertSame(CashBookEntryStatus::PendingApproval, $entry->status);
        $this->assertNull($entry->journal_id);

        $this->actingAs($this->superAdmin)
            ->post(route('cash-book.entries.approve', $entry))
            ->assertRedirect();

        $entry->refresh();
        $this->assertSame(CashBookEntryStatus::Posted, $entry->status);
        $this->assertNotNull($entry->journal_id);
    }

    public function test_handover_updates_personal_cash_in_hand_after_confirmation(): void
    {
        CashBookEntry::query()->create([
            'entry_no' => 'CB-IN',
            'type' => CashBookEntryType::Income,
            'amount' => '10000.00',
            'category' => CashBookIncomeSource::CashSale->value,
            'remark' => 'Sales',
            'entry_date' => now()->toDateString(),
            'created_by' => $this->agent->id,
            'status' => CashBookEntryStatus::Posted,
        ]);

        $this->actingAs($this->agent)
            ->post(route('cash-book.handover.store'), [
                'to_user_id' => $this->superAdmin->id,
                'amount' => '8580.00',
                'handover_date' => now()->toDateString(),
            ])
            ->assertRedirect(route('cash-book.index'));

        $handover = CashBookHandover::query()->firstOrFail();
        $this->assertSame(CashBookHandoverStatus::Pending, $handover->status);

        $this->actingAs($this->agent)
            ->get(route('cash-book.index'))
            ->assertOk()
            ->assertSee('₹10,000.00', false);

        $this->actingAs($this->superAdmin)
            ->post(route('cash-book.handovers.confirm', $handover))
            ->assertRedirect();

        $this->actingAs($this->agent)
            ->get(route('cash-book.index'))
            ->assertOk()
            ->assertSee('₹1,420.00', false);
    }

    public function test_daily_closing_records_expected_actual_and_variance(): void
    {
        $this->seedGlCashBalance('5000.00');

        $this->actingAs($this->superAdmin)
            ->post(route('finance.closings.store'), [
                'closing_date' => now()->toDateString(),
                'actual_cash' => '4950.50',
                'notes' => 'Petty coins short',
            ])
            ->assertRedirect(route('finance.closings.index'));

        $closing = CashDailyClosing::query()->firstOrFail();
        $this->assertSame('5000.00', (string) $closing->expected_cash);
        $this->assertSame('4950.50', (string) $closing->actual_cash);
        $this->assertSame('-49.50', (string) $closing->variance);
    }

    public function test_todays_expense_includes_cash_book_on_dashboard(): void
    {
        $today = Carbon::now(FinanceDashboardKpiService::TIMEZONE)->toDateString();

        CashBookEntry::query()->create([
            'entry_no' => 'CB-E',
            'type' => CashBookEntryType::Expense,
            'amount' => '100.00',
            'category' => CashBookExpenseCategory::Tea->value,
            'remark' => 'Tea',
            'entry_date' => $today,
            'created_by' => $this->superAdmin->id,
            'status' => CashBookEntryStatus::Posted,
        ]);

        $category = FinanceExpenseCategory::query()->where('name', 'Office')->firstOrFail();
        $bank = \App\Models\FinanceBankAccount::query()->create([
            'bank_name' => 'HDFC',
            'account_name' => 'Ops',
            'last_four' => '1234',
            'is_active' => true,
        ]);
        $method = FinancePaymentMethod::query()->where('name', 'UPI')->firstOrFail();

        \App\Models\FinanceExpense::query()->create([
            'expense_no' => 'EXP-TEST-1',
            'expense_date' => $today,
            'expense_category_id' => $category->id,
            'amount' => '75.25',
            'payment_method_id' => $method->id,
            'bank_account_id' => $bank->id,
            'description' => 'Supplies',
            'status' => FinanceExpenseStatus::Posted,
            'created_by' => $this->superAdmin->id,
        ]);

        $cards = app(FinanceDashboardKpiService::class)->cards();
        $expenseCard = collect($cards)->firstWhere('key', 'todays_expense');
        $this->assertSame('₹175.25', $expenseCard['value']);
    }

    private function seedGlCashBalance(string $netDebit): void
    {
        $account = FinanceAccount::query()
            ->where('code', FinanceChartOfAccountsSeeder::CODE_CASH_ON_HAND)
            ->firstOrFail();

        $journal = FinanceJournal::query()->create([
            'journal_no' => 'TEST-'.uniqid(),
            'source_type' => FinanceJournalSourceType::OpeningBalance,
            'source_id' => 1,
            'idempotency_key' => 'test:opening:'.uniqid(),
            'memo' => 'Test opening',
            'entry_date' => now()->toDateString(),
            'posted_by' => $this->superAdmin->id,
            'posted_at' => now(),
        ]);

        FinanceJournalLine::query()->create([
            'journal_id' => $journal->id,
            'account_id' => $account->id,
            'line_no' => 1,
            'debit' => $netDebit,
            'credit' => '0.00',
            'description' => 'Test cash balance',
        ]);

        Cache::flush();
    }
}