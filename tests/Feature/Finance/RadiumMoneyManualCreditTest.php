<?php

namespace Tests\Feature\Finance;

use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Application\LedgerEntryReadService;
use App\CentralWallet\Application\LedgerService;
use App\CentralWallet\Domain\Cwid;
use App\CentralWallet\Domain\Enums\AccountLinkStatus;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletAccountLink;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Models\CentralWalletManualCreditRequest;
use App\Models\User;
use App\Services\Finance\RadiumMoneyManualCreditService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RadiumMoneyManualCreditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_finance_user_can_view_search_and_submit_a_pending_cash_credit(): void
    {
        $user = $this->financeUser();
        $email = 'linked.customer@example.com';
        $wallet = $this->seedWallet($email, '40.00', linked: true);

        $this->actingAs($user)
            ->get(route('finance.radium-money.index'))
            ->assertOk()
            ->assertSee('Radium Money')
            ->assertDontSee('Request manual credit');

        $this->actingAs($user)
            ->get(route('finance.radium-money.index', ['customer' => $email]))
            ->assertOk()
            ->assertSee('₹40.00')
            ->assertSee('available')
            ->assertSee('Linked · radiumbox.com')
            ->assertSee('Transaction history')
            ->assertSee('Request manual credit')
            ->assertSee('PRIOR-'.$wallet['reference']);

        $this->actingAs($user)
            ->get(route('finance.radium-money.index', ['q' => $email]))
            ->assertOk()
            ->assertSee('₹40.00');

        $this->actingAs($user)
            ->get(route('finance.radium-money.index', ['customer' => 'new.person@example.com']))
            ->assertOk()
            ->assertSee('No Radium Money wallet found for')
            ->assertSee(RadiumMoneyManualCreditService::WALLET_MISSING_MESSAGE)
            ->assertSee('Request manual credit for this email', false);

        $this->actingAs($user)
            ->post(route('finance.radium-money.requests.store'), [
                'customer_email' => 'New.Person@Example.com',
                'customer_phone' => '9876543210',
                'amount' => '25.50',
                'reason_category' => CentralWalletManualCreditRequest::REASON_GOODWILL_RESOLUTION,
                'reason_note' => 'Goodwill for a delayed replacement.',
                'business_reference' => 'SC24924',
            ])
            ->assertRedirect(route('finance.radium-money.index', ['customer' => 'new.person@example.com']));

        $request = CentralWalletManualCreditRequest::query()->firstOrFail();
        $this->assertSame('new.person@example.com', $request->customer_email);
        $this->assertSame(CentralWalletManualCreditRequest::CREDIT_TYPE_CASH_BALANCE, $request->credit_type);
        $this->assertSame(CentralWalletManualCreditRequest::STATUS_PENDING, $request->status);
        $this->assertSame('25.50', (string) $request->amount);
        $this->assertSame('SC24924', $request->business_reference);
        $this->assertSame($user->id, $request->requested_by);
        $this->assertStringStartsWith('finance-manual-credit-', $request->idempotency_key);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'finance.manual_credit.requested',
            'auditable_id' => $request->id,
        ]);
    }

    public function test_user_without_wallet_permission_cannot_open_the_page(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo(RolePermissionSeeder::PERMISSION_FINANCE_VIEW);

        $this->actingAs($user)
            ->get(route('finance.radium-money.index'))
            ->assertForbidden();
    }

    public function test_non_superadmin_finance_user_cannot_approve_or_reject(): void
    {
        $user = $this->financeUser();
        $request = $this->pendingRequest($user);

        $this->actingAs($user)
            ->post(route('finance.radium-money.requests.approve', $request))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('finance.radium-money.requests.reject', $request), [
                'rejection_reason' => 'Not this one.',
            ])
            ->assertForbidden();

        $request->refresh();
        $this->assertSame(CentralWalletManualCreditRequest::STATUS_PENDING, $request->status);
        $this->assertSame(0, CentralWalletLedgerEntry::query()->count());
    }

    public function test_superadmin_approval_creates_wallet_and_posts_one_credit(): void
    {
        $maker = $this->financeUser();
        $checker = $this->superadmin();
        $request = $this->pendingRequest($maker, [
            'customer_email' => 'brand.new@example.com',
            'amount' => '250.00',
            'business_reference' => 'SC24924',
        ]);

        $this->actingAs($checker)
            ->post(route('finance.radium-money.requests.approve', $request))
            ->assertRedirect(route('finance.radium-money.index'));

        $request->refresh();
        $this->assertSame(CentralWalletManualCreditRequest::STATUS_APPROVED, $request->status);
        $this->assertSame($checker->id, $request->reviewed_by);
        $this->assertNotNull($request->reviewed_at);
        $this->assertNotNull($request->central_customer_id);
        $this->assertNotNull($request->central_wallet_id);
        $this->assertNotNull($request->ledger_entry_id);

        $this->assertSame(1, CentralCustomer::query()->count());
        $this->assertSame(1, CentralWallet::query()->count());
        $this->assertSame(1, CentralWalletLedgerEntry::query()->count());
        $this->assertDatabaseHas('central_customer_identity_credentials', [
            'desk_customer_id' => $request->central_customer_id,
            'provider' => 'desk_email',
            'credential_type' => CustomerIdentityCredentialType::VerifiedEmail->value,
        ]);

        $entry = CentralWalletLedgerEntry::query()->firstOrFail();
        $this->assertSame($request->ledger_entry_id, $entry->id);
        $this->assertSame(LedgerEntryType::Credit, $entry->entry_type);
        $this->assertSame('250.00', bcadd((string) $entry->amount, '0', 2));
        $this->assertSame('radiumbox.com', $entry->source_system);
        $this->assertSame($request->idempotency_key, $entry->source_reference);
        $this->assertSame('SC24924', $entry->business_reference);
        $this->assertSame('finance_manual_credit', $entry->metadata['origin'] ?? null);
        $this->assertSame('cash_balance', $entry->metadata['credit_type'] ?? null);
        $this->assertSame($maker->id, $entry->metadata['requested_by'] ?? null);
        $this->assertSame($checker->id, $entry->metadata['approved_by'] ?? null);
        $this->assertSame('250.00', app(LedgerService::class)->availableBalance((string) $request->central_wallet_id));

        $history = app(LedgerEntryReadService::class)->listCustomerHistoryForWallet(
            (string) $request->central_wallet_id,
            $this->customerHistoryParameters(),
        );
        $historyEntryIds = collect($history['data'])
            ->pluck('ledger_entry_id')
            ->map(static fn (mixed $id): int => (int) $id);
        $this->assertTrue($historyEntryIds->contains($entry->id));

        $this->actingAs($checker)
            ->post(route('finance.radium-money.requests.approve', $request))
            ->assertSessionHasErrors('status');

        $this->assertSame(1, CentralWalletLedgerEntry::query()->count());
        $this->assertSame('250.00', app(LedgerService::class)->availableBalance((string) $request->central_wallet_id));
    }

    public function test_superadmin_approval_adds_to_an_existing_wallet(): void
    {
        $maker = $this->financeUser();
        $checker = $this->superadmin();
        $email = 'existing.wallet@example.com';
        $seed = $this->seedWallet($email, '10.00', linked: false);
        $request = $this->pendingRequest($maker, [
            'customer_email' => $email,
            'amount' => '5.00',
            'business_reference' => null,
        ]);

        $this->actingAs($checker)
            ->post(route('finance.radium-money.requests.approve', $request))
            ->assertRedirect();

        $request->refresh();
        $this->assertSame(CentralWalletManualCreditRequest::STATUS_APPROVED, $request->status);
        $this->assertSame($seed['customer_id'], $request->central_customer_id);
        $this->assertSame($seed['wallet_id'], $request->central_wallet_id);
        $this->assertSame(1, CentralCustomer::query()->count());
        $this->assertSame(1, CentralWallet::query()->count());
        $this->assertSame(2, CentralWalletLedgerEntry::query()->count());
        $this->assertSame('15.00', app(LedgerService::class)->availableBalance($seed['wallet_id']));
        $this->assertDatabaseHas('central_wallet_ledger_entries', [
            'id' => $request->ledger_entry_id,
            'source_system' => 'radiumbox.com',
            'business_reference' => 'MANUAL-CREDIT-'.$request->id,
            'source_reference' => $request->idempotency_key,
        ]);
    }

    public function test_superadmin_rejection_does_not_touch_the_ledger(): void
    {
        $maker = $this->financeUser();
        $checker = $this->superadmin();
        $request = $this->pendingRequest($maker);

        $this->actingAs($checker)
            ->post(route('finance.radium-money.requests.reject', $request), [
                'rejection_reason' => 'Duplicate of an earlier goodwill credit.',
            ])
            ->assertRedirect(route('finance.radium-money.index'));

        $request->refresh();
        $this->assertSame(CentralWalletManualCreditRequest::STATUS_REJECTED, $request->status);
        $this->assertSame($checker->id, $request->reviewed_by);
        $this->assertSame('Duplicate of an earlier goodwill credit.', $request->rejection_reason);
        $this->assertNull($request->ledger_entry_id);
        $this->assertSame(0, CentralWalletLedgerEntry::query()->count());
        $this->assertSame(0, CentralCustomer::query()->count());
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'finance.manual_credit.rejected',
            'auditable_id' => $request->id,
        ]);
    }

    /**
     * @return array{
     *     limit: int,
     *     cursor: null,
     *     source_reference: null,
     *     business_reference: null,
     *     correlation_id: null,
     *     entry_type: null,
     *     status: null,
     *     status_explicit: false,
     *     posted_from: null,
     *     posted_to: null,
     *     central_wallet_id: null,
     *     ledger_entry_id: null,
     * }
     */
    private function customerHistoryParameters(): array
    {
        return [
            'limit' => 25,
            'cursor' => null,
            'source_reference' => null,
            'business_reference' => null,
            'correlation_id' => null,
            'entry_type' => null,
            'status' => null,
            'status_explicit' => false,
            'posted_from' => null,
            'posted_to' => null,
            'central_wallet_id' => null,
            'ledger_entry_id' => null,
        ];
    }

    private function financeUser(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo([
            RolePermissionSeeder::PERMISSION_FINANCE_VIEW,
            RolePermissionSeeder::PERMISSION_FINANCE_WALLET_VIEW,
        ]);

        return $user;
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pendingRequest(User $maker, array $overrides = []): CentralWalletManualCreditRequest
    {
        return CentralWalletManualCreditRequest::query()->create(array_merge([
            'credit_type' => CentralWalletManualCreditRequest::CREDIT_TYPE_CASH_BALANCE,
            'customer_email' => 'pending.customer@example.com',
            'customer_phone' => null,
            'amount' => '20.00',
            'reason_category' => CentralWalletManualCreditRequest::REASON_GOODWILL_RESOLUTION,
            'reason_note' => 'Manual goodwill credit.',
            'business_reference' => 'SC10001',
            'status' => CentralWalletManualCreditRequest::STATUS_PENDING,
            'requested_by' => $maker->id,
            'idempotency_key' => 'finance-manual-credit-'.Str::uuid(),
        ], $overrides));
    }

    /**
     * @return array{wallet_id: string, customer_id: string, reference: string}
     */
    private function seedWallet(string $email, string $amount, bool $linked): array
    {
        $walletId = Cwid::generate()->value;
        $customerId = (string) Str::uuid();
        $reference = strtoupper(Str::random(6));

        CentralWallet::query()->create([
            'id' => $walletId,
            'status' => 'active',
        ]);
        CentralCustomer::query()->create([
            'id' => $customerId,
            'central_wallet_id' => $walletId,
            'status' => 'active',
        ]);
        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => $customerId,
            'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
            'provider' => 'desk_email',
            'subject_hash' => app(CustomerIdentitySubjectHasher::class)->hashVerifiedEmail($email),
            'verified_at' => now(),
        ]);

        if ($linked) {
            CentralWalletAccountLink::query()->create([
                'central_wallet_id' => $walletId,
                'desk_customer_id' => $customerId,
                'site_code' => 'radiumbox.com',
                'local_user_id' => '88421',
                'status' => AccountLinkStatus::Active,
                'verification_method' => 'verified_email',
                'linked_at' => now(),
                'created_by' => 'test',
            ]);
        }

        app(LedgerService::class)->appendEntry(
            centralWalletId: $walletId,
            entryType: LedgerEntryType::Credit,
            amount: $amount,
            sourceSystem: 'radiumbox.com',
            correlationId: (string) Str::uuid(),
            businessReference: 'PRIOR-'.$reference,
        );

        return [
            'wallet_id' => $walletId,
            'customer_id' => $customerId,
            'reference' => $reference,
        ];
    }
}
