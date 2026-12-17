<?php

namespace Tests\Feature;

use App\CentralWallet\Application\CentralWalletCustomerIdentityEnsureService;
use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Domain\Enums\AccountLinkStatus;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryStatus;
use App\CentralWallet\Domain\Enums\ReservationState;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletAccountLink;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletReservation;
use App\Enums\ApprovedRefundMethod;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\IncomingEmailMessageStatus;
use App\Enums\RefundStatus;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\IncidentReferenceService;
use App\Services\Wallet\WalletLedgerReadService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class Customer360WalletLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'ravithelavi@gmail.com';

    private const CUSTOMER_ID = '46c69a65-7fb9-4d36-948f-32d00475fd0e';

    private const CWID = '50ff2e87-6030-4ae8-b93a-163884db90c5';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_agent_sees_the_verified_customers_unified_wallet(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->createVerifiedFiveEntries();

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('c360-wallet-kicker', $html);
        $this->assertStringContainsString('Radium Money', $html);
        $this->assertStringNotContainsString('c360-wallet-balance', $html);
        $this->assertStringNotContainsString('One customer wallet', $html);
        $this->assertStringNotContainsString('Active reservations', $html);
        $this->assertStringContainsString('+₹499.00', $html);
        $this->assertStringNotContainsString('<code>', $html);
        $this->assertStringContainsString('····90c5', $html);
        $this->assertStringNotContainsString(self::CWID, $html);
        $this->assertStringContainsString('#55', $html);
        $this->assertStringContainsString('#56', $html);
        $this->assertStringContainsString('#57', $html);
        $this->assertStringContainsString('#58', $html);
        $this->assertStringContainsString('#59', $html);
        $this->assertStringContainsString('REF-2026-000300', $html);
        $this->assertStringContainsString('RD13874', $html);
        $this->assertStringContainsString('RN172', $html);
        $this->assertStringContainsString('PROBE-NO-OP', $html);
        $this->assertStringContainsString('PROBE-NO-OP-CORRECTION', $html);
        $this->assertStringContainsString('rdservice.in', $html);
        $this->assertStringContainsString('rdservice.net', $html);
        $this->assertStringContainsString('Reverses #58', $html);
        $this->assertStringContainsString('data-entry-type="credit"', $html);
        $this->assertStringContainsString('data-entry-type="debit"', $html);
        $this->assertStringContainsString('data-entry-type="reversal"', $html);
        $this->assertStringContainsString('>Credit<', $html);
        $this->assertStringContainsString('>Debit<', $html);
        $this->assertStringContainsString('>Reversal<', $html);
        $this->assertStringContainsString('users_wallet:2540', $html);
        $this->assertStringNotContainsString('data-wallet-ledger-filter-form', $html);
    }

    public function test_wallet_tab_explains_authority_gap_without_inflating_balance(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $reference = 'REF-'.Str::upper(Str::random(6));

        RefundRequest::query()->create([
            'order_id' => $incident->order_id,
            'incident_id' => $incident->id,
            'reference_no' => $reference,
            'amount' => '597.00',
            'refund_amount' => '597.00',
            'reason' => 'Regression gap notice',
            'status' => RefundStatus::Closed,
            'approved_refund_method' => ApprovedRefundMethod::Wallet,
            'execution_transaction_id' => '2667',
            'requested_by' => $agent->id,
            'reviewed_by' => $agent->id,
            'reviewed_at' => now(),
            'communication_channels' => [],
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('₹0.00', $html);
        $this->assertStringContainsString('Refund reconciliation required', $html);
        $this->assertStringContainsString($reference, $html);
        $this->assertStringContainsString('original website\'s wallet', $html);
        $this->assertStringContainsString('Do not issue another credit', $html);
        $this->assertStringNotContainsString('c360-wallet-balance', $html);
    }

    public function test_browser_supplied_cwid_cannot_open_another_wallet(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->createVerifiedFiveEntries();

        $otherCwid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeaaaa';
        $this->walletFor($otherCwid);
        $this->ledgerRow($otherCwid, [
            'entry_type' => 'credit',
            'amount' => '999.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'OTHER-WALLET-SECRET',
            'posted_at' => '2026-10-07 12:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident, [
            'central_wallet_id' => $otherCwid,
            'cwid' => $otherCwid,
            'customer_email' => 'other-customer@example.com',
        ]);

        $this->assertStringContainsString('+₹499.00', $html);
        $this->assertStringContainsString('RN172', $html);
        $this->assertStringNotContainsString('OTHER-WALLET-SECRET', $html);
        $this->assertStringNotContainsString($otherCwid, $html);
        $this->assertStringNotContainsString('₹999.00', $html);
    }

    public function test_radiumbox_source_is_labeled_without_splitting_the_wallet(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->ledgerRow(self::CWID, [
            'entry_type' => 'credit',
            'amount' => '10.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'RB-ONE-WALLET',
            'posted_at' => '2026-10-01 10:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('RadiumBox', $html);
        $this->assertStringContainsString('RB-ONE-WALLET', $html);
        $this->assertStringNotContainsString('separate wallet', strtolower($html));
    }

    public function test_history_paginates_with_next_cursor_newest_first(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);

        for ($index = 1; $index <= 26; $index++) {
            $this->ledgerRow(self::CWID, [
                'entry_type' => 'credit',
                'amount' => '1.00',
                'source_system' => 'rdservice.in',
                'business_reference' => sprintf('ROW-%03d', $index),
                'posted_at' => now()->subMinutes(27 - $index),
            ]);
        }

        $first = $this->walletHtml($agent, $incident);
        $this->assertStringContainsString('ROW-026', $first);
        $this->assertStringNotContainsString('ROW-001', $first);
        $this->assertMatchesRegularExpression('/data-next-cursor="[^"]+"/', $first);

        preg_match('/data-next-cursor="([^"]+)"/', $first, $matches);
        $second = $this->walletHtml($agent, $incident, ['cursor' => html_entity_decode($matches[1])]);

        $this->assertStringContainsString('ROW-001', $second);
        $this->assertStringNotContainsString('ROW-026', $second);
    }

    public function test_empty_wallet_is_an_empty_state(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringNotContainsString('c360-wallet-balance', $html);
        $this->assertStringContainsString('No wallet transactions yet.', $html);
        $this->assertStringNotContainsString('No Central Wallet transactions recorded yet', $html);
        $this->assertStringNotContainsString('another website', $html);
        $this->assertStringNotContainsString('wallet are not included', $html);
        $this->assertStringNotContainsString('data-wallet-ledger-filter-form', $html);
        $this->assertStringNotContainsString('Active reservations', $html);
        $this->assertStringNotContainsString('temporarily unavailable', $html);
        $this->assertStringNotContainsString('not linked to a Desk customer for this order', $html);
    }

    public function test_filtered_ledger_with_no_matches_shows_filter_empty_state(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->ledgerRow(self::CWID, [
            'entry_type' => 'credit',
            'amount' => '10.00',
            'source_system' => 'rdservice.in',
            'business_reference' => 'REF-VISIBLE-ROW',
            'posted_at' => '2026-10-01 10:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident, ['business_reference' => 'REF-NO-MATCH']);

        $this->assertStringContainsString('No transactions match the current filters', $html);
        $this->assertStringContainsString('data-wallet-ledger-filter-form', $html);
        $this->assertStringNotContainsString('No Central Wallet transactions recorded yet', $html);
        $this->assertStringNotContainsString('No wallet transactions yet.', $html);
        $this->assertStringNotContainsString('REF-VISIBLE-ROW', $html);
    }

    public function test_reconciled_refund_with_posted_desk_credit_shows_no_authority_gap(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $reference = 'REF-RECONCILED-9001';

        RefundRequest::query()->create([
            'order_id' => $incident->order_id,
            'incident_id' => $incident->id,
            'reference_no' => $reference,
            'amount' => '120.00',
            'refund_amount' => '120.00',
            'reason' => 'Reconciled fixture',
            'status' => RefundStatus::Closed,
            'approved_refund_method' => ApprovedRefundMethod::Wallet,
            'execution_transaction_id' => '88001',
            'requested_by' => $agent->id,
            'reviewed_by' => $agent->id,
            'reviewed_at' => now(),
            'communication_channels' => [],
        ]);

        $this->ledgerRow(self::CWID, [
            'entry_type' => 'credit',
            'amount' => '120.00',
            'source_system' => 'rdservice.in',
            'business_reference' => $reference,
            'posted_at' => '2026-10-02 12:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString($reference, $html);
        $this->assertStringContainsString('₹120.00', $html);
        $this->assertStringNotContainsString('Refund reconciliation required', $html);
        $this->assertStringNotContainsString('Do not issue another credit', $html);
    }

    public function test_ref_67395_shaped_authority_gap_shows_zero_balance_and_duplicate_credit_warning(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);

        RefundRequest::query()->create([
            'order_id' => $incident->order_id,
            'incident_id' => $incident->id,
            'reference_no' => 'REF-67395',
            'amount' => '597.00',
            'refund_amount' => '597.00',
            'reason' => 'Regression-shaped fixture',
            'status' => RefundStatus::Closed,
            'approved_refund_method' => ApprovedRefundMethod::Wallet,
            'execution_transaction_id' => '2667',
            'requested_by' => $agent->id,
            'reviewed_by' => $agent->id,
            'reviewed_at' => now(),
            'communication_channels' => [],
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringNotContainsString('c360-wallet-balance', $html);
        $this->assertStringContainsString('REF-67395', $html);
        $this->assertStringContainsString('597.00', $html);
        $this->assertStringContainsString('Refund reconciliation required', $html);
        $this->assertStringContainsString('Do not issue another credit', $html);
        $this->assertStringNotContainsString('temporarily unavailable', $html);
    }

    public function test_central_wallet_failure_does_not_render_zero_balance(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->createVerifiedFiveEntries();
        config(['central_wallet.ledger_read.customer_history.authorized_source_systems' => []]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('temporarily unavailable', $html);
        $this->assertStringContainsString('The balance is not shown.', $html);
        $this->assertStringNotContainsString('₹', $html);
        $this->assertStringNotContainsString('399.00', $html);
        $this->assertStringNotContainsString('0.00', $html);
    }

    public function test_unresolved_customer_is_not_shown_as_zero_and_account_links_are_not_guessed(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($agent, 'unlinked-customer@example.com', 'RD1');

        $otherCwid = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';
        $this->walletFor($otherCwid);
        CentralWalletAccountLink::query()->create([
            'central_wallet_id' => $otherCwid,
            'desk_customer_id' => null,
            'site_code' => 'rdservice.net',
            'local_user_id' => '3',
            'status' => AccountLinkStatus::Active,
            'verification_method' => 'verified_email',
            'created_by' => 'test',
        ]);
        $this->ledgerRow($otherCwid, [
            'entry_type' => 'credit',
            'amount' => '50.00',
            'source_system' => 'rdservice.net',
            'business_reference' => 'UNLINKED-SHOULD-NOT-SHOW',
            'posted_at' => '2026-10-02 22:51:49',
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('not linked to a Desk customer for this order', $html);
        $this->assertStringNotContainsString('₹', $html);
        $this->assertStringNotContainsString('UNLINKED-SHOULD-NOT-SHOW', $html);
        $this->assertStringNotContainsString($otherCwid, $html);
    }

    public function test_duplicate_verified_email_credentials_do_not_open_either_wallet(): void
    {
        Schema::table('central_customer_identity_credentials', function ($table): void {
            $table->dropUnique('central_customer_credentials_subject_uq');
        });

        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->ledgerRow(self::CWID, [
            'entry_type' => 'credit',
            'amount' => '399.00',
            'source_system' => 'rdservice.in',
            'business_reference' => 'KNOWN-WALLET',
            'posted_at' => '2026-10-02 11:55:57',
        ]);

        $otherCustomerId = '11111111-2222-4333-8444-555555555555';
        $otherCwid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeaaaa';
        $this->walletFor($otherCwid);
        CentralCustomer::query()->create([
            'id' => $otherCustomerId,
            'central_wallet_id' => $otherCwid,
            'status' => 'active',
        ]);
        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => $otherCustomerId,
            'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
            'provider' => 'desk_email',
            'subject_hash' => app(CustomerIdentitySubjectHasher::class)->hashVerifiedEmail(self::EMAIL),
            'verified_at' => now(),
        ]);
        $this->ledgerRow($otherCwid, [
            'entry_type' => 'credit',
            'amount' => '999.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'OTHER-WALLET-SECRET',
            'posted_at' => '2026-10-07 12:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('not linked to a Desk customer for this order', $html);
        $this->assertStringNotContainsString('₹', $html);
        $this->assertStringNotContainsString('KNOWN-WALLET', $html);
        $this->assertStringNotContainsString('OTHER-WALLET-SECRET', $html);
    }

    public function test_disagreeing_recorded_desk_customer_does_not_open_either_wallet(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->createVerifiedFiveEntries();

        $otherCustomerId = '11111111-2222-4333-8444-555555555555';
        $otherCwid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeaaaa';
        $this->walletFor($otherCwid);
        CentralCustomer::query()->create([
            'id' => $otherCustomerId,
            'central_wallet_id' => $otherCwid,
            'status' => 'active',
        ]);
        $this->ledgerRow($otherCwid, [
            'entry_type' => 'credit',
            'amount' => '999.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'OTHER-WALLET-SECRET',
            'posted_at' => '2026-10-07 12:00:00',
        ]);
        $incident->order?->update(['customer_id' => $otherCustomerId]);

        $html = $this->walletHtml($agent, $incident->fresh());

        $this->assertStringContainsString('not linked to a Desk customer for this order', $html);
        $this->assertStringNotContainsString('₹', $html);
        $this->assertStringNotContainsString('RN172', $html);
        $this->assertStringNotContainsString('OTHER-WALLET-SECRET', $html);
        $this->assertStringNotContainsString($otherCwid, $html);
    }

    public function test_matching_recorded_desk_customer_keeps_the_verified_wallet(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->createVerifiedFiveEntries();
        $incident->order?->update(['customer_id' => self::CUSTOMER_ID]);

        $html = $this->walletHtml($agent, $incident->fresh());

        $this->assertStringContainsString('+₹499.00', $html);
        $this->assertStringContainsString('····90c5', $html);
        $this->assertStringContainsString('RN172', $html);
        $this->assertStringNotContainsString(self::CWID, $html);
    }

    public function test_legacy_order_customer_id_is_not_a_wallet_key(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->createVerifiedFiveEntries();
        $incident->order?->update(['customer_id' => 'BOX-USER-3']);

        $html = $this->walletHtml($agent, $incident->fresh());

        $this->assertStringContainsString('+₹499.00', $html);
        $this->assertStringContainsString('····90c5', $html);
        $this->assertStringNotContainsString(self::CWID, $html);
    }

    public function test_verified_customer_without_a_central_wallet_id_stays_unresolved(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);

        Schema::table('central_customers', function ($table): void {
            $table->uuid('central_wallet_id')->nullable()->change();
        });
        CentralCustomer::query()->whereKey(self::CUSTOMER_ID)->update([
            'central_wallet_id' => null,
        ]);

        config(['central_wallet.ledger_read.customer_history.authorized_source_systems' => []]);

        $otherCwid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeaaaa';
        $this->walletFor($otherCwid);
        $this->ledgerRow($otherCwid, [
            'entry_type' => 'credit',
            'amount' => '999.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'OTHER-WALLET-SECRET',
            'posted_at' => '2026-10-07 12:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('not linked to a Desk customer for this order', $html);
        $this->assertStringNotContainsString('temporarily unavailable', $html);
        $this->assertStringNotContainsString('₹', $html);
        $this->assertStringNotContainsString('0.00', $html);
        $this->assertStringNotContainsString('OTHER-WALLET-SECRET', $html);
        $this->assertStringNotContainsString($otherCwid, $html);
        $this->assertStringNotContainsString(self::CWID, $html);
        $this->assertStringNotContainsString('····90c5', $html);
    }

    public function test_active_reservation_reduces_available_balance(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $this->ledgerRow(self::CWID, [
            'entry_type' => 'credit',
            'amount' => '10.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'HOLD-CREDIT',
            'posted_at' => '2026-10-01 10:00:00',
        ]);
        CentralWalletReservation::query()->create([
            'id' => (string) Str::uuid(),
            'central_wallet_id' => self::CWID,
            'caller_id' => 'radiumbox.com',
            'amount' => '4.00',
            'currency' => 'INR',
            'state' => ReservationState::Active,
            'business_reference' => 'HOLD-1',
            'correlation_id' => (string) Str::uuid(),
            'expires_at' => now()->addHour(),
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('+₹10.00', $html);
        $this->assertStringContainsString('Reserved ₹', $html);
        $this->assertStringContainsString('₹4.00', $html);
        $this->assertStringNotContainsString('c360-wallet-balance', $html);
    }

    public function test_operations_admin_and_superadmin_keep_wallet_access(): void
    {
        $this->verifiedCustomerCase($this->userWithRole(RolePermissionSeeder::ROLE_AGENT));
        $this->createVerifiedFiveEntries();
        $incident = Incident::query()->firstOrFail();

        foreach ([
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ] as $role) {
            $html = $this->walletHtml($this->userWithRole($role), $incident);
            $this->assertStringContainsString('+₹499.00', $html);
            $this->assertStringContainsString('RN172', $html);
        }
    }

    public function test_user_without_wallet_permission_cannot_open_the_tab(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('incidents.view');
        $incident = $this->incidentFor($viewer, self::EMAIL, 'RD2');

        $this->actingAs($viewer)
            ->getJson(route('dashboard.service-cases.customer-360.wallet-ledger', $incident).'?tab=1')
            ->assertForbidden();

        $this->actingAs($viewer)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertDontSee('data-wallet-tab-url', false);
    }

    public function test_wallet_permission_without_incident_access_is_forbidden(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(RolePermissionSeeder::PERMISSION_FINANCE_WALLET_VIEW);
        $owner = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($owner, self::EMAIL, 'RD3');

        $this->actingAs($viewer)
            ->getJson(route('dashboard.service-cases.customer-360.wallet-ledger', $incident).'?tab=1')
            ->assertForbidden();
    }

    public function test_agent_drawer_includes_the_wallet_tab(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($agent, self::EMAIL, 'RD4');

        $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-wallet-tab-url', false);
    }

    public function test_escalation_specialist_sees_central_wallet_in_c360_without_finance_module_access(): void
    {
        $specialist = User::factory()->create([
            'email' => 'shubhanshi@radiumbox.com',
            'is_active' => true,
        ]);
        $specialist->assignRole(RolePermissionSeeder::ROLE_ESCALATION_SPECIALIST);

        $this->assertTrue($specialist->can(RolePermissionSeeder::PERMISSION_FINANCE_WALLET_VIEW));
        $this->assertFalse($specialist->can(RolePermissionSeeder::PERMISSION_FINANCE_VIEW));
        $this->assertFalse($specialist->can('refunds.execute'));

        $incident = $this->verifiedCustomerCase($specialist);
        $this->createVerifiedFiveEntries();

        $this->actingAs($specialist)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->assertSee('data-wallet-tab-url', false);

        $html = $this->walletHtml($specialist, $incident);
        $this->assertStringNotContainsString('c360-wallet-balance', $html);
        $this->assertStringContainsString('+₹499.00', $html);
        $this->assertStringNotContainsString('One customer wallet', $html);
    }

    public function test_support_specialist_and_coordinator_roles_receive_wallet_view_only(): void
    {
        foreach ([
            RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST,
            RolePermissionSeeder::ROLE_CUSTOMER_COORDINATOR,
        ] as $role) {
            $user = $this->userWithRole($role);
            $this->assertTrue($user->can(RolePermissionSeeder::PERMISSION_FINANCE_WALLET_VIEW));
            $this->assertFalse($user->can(RolePermissionSeeder::PERMISSION_FINANCE_VIEW));
        }
    }

    public function test_compact_drawer_rows_keep_long_identifiers_available(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->verifiedCustomerCase($agent);
        $businessReference = 'RB-'.str_repeat('LONG-REF-', 8);
        $reservationId = 'b288a7b9-1d37-4501-84a0-69c7d1074822';
        $sourceReference = 'users_wallet:2540-with-a-very-long-source-reference';
        $correlationId = 'corr-'.str_repeat('abc123', 8);

        $this->ledgerRow(self::CWID, [
            'entry_type' => 'debit',
            'amount' => '50.00',
            'currency' => 'INR',
            'source_system' => 'rdservice.net',
            'source_reference' => $sourceReference,
            'business_reference' => $businessReference,
            'reservation_id' => $reservationId,
            'correlation_id' => $correlationId,
            'posted_at' => '2026-10-02 22:51:49',
        ]);

        $html = $this->walletHtml($agent, $incident);
        $css = (string) file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('data-c360-wallet-layout="compact"', $html);
        $this->assertStringContainsString('data-entry-type="debit"', $html);
        $this->assertStringContainsString('−₹50.00', $html);
        $this->assertStringContainsString($businessReference, $html);
        $this->assertStringContainsString('title="'.$businessReference.'"', $html);
        $this->assertStringContainsString('data-copy-value="'.$reservationId.'"', $html);
        $this->assertStringContainsString('b288a7b9…4822', $html);
        $this->assertStringContainsString('data-copy-value="'.$sourceReference.'"', $html);
        $this->assertStringContainsString('data-copy-value="'.$correlationId.'"', $html);
        $this->assertStringNotContainsString('<dt>Currency</dt>', $html);
        $this->assertStringContainsString('rdservice.net', $html);
        $this->assertStringContainsString('<dt>Business ref</dt>', $html);
        $this->assertStringContainsString('02 Oct 2026, 22:51', $html);
        $this->assertStringNotContainsString('<table', $html);
        $this->assertStringContainsString('.c360-wallet-line', $css);
        $this->assertStringContainsString('.c360-wallet-ref', $css);
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 479\.98px\) \{.*\.c360-wallet-filters/s',
            $css,
        );
    }

    public function test_cohort_linked_customer_wallet_opens_after_identity_ensure_backfill(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $email = 'rd9064-equivalent@example.com';
        $incident = $this->incidentFor($agent, $email, 'RD9064');
        $linkedCustomerId = 'c85258e3-fa6b-4213-97ef-305cb0496238';
        $linkedWalletId = 'dddddddd-eeee-4fff-8aaa-bbbbbbbbd406';

        $this->walletFor($linkedWalletId);
        CentralCustomer::query()->create([
            'id' => $linkedCustomerId,
            'central_wallet_id' => $linkedWalletId,
            'status' => 'active',
        ]);
        DB::table('central_customer_identity_credentials')->insert([
            'desk_customer_id' => $linkedCustomerId,
            'credential_type' => 'migration_cohort_anchor',
            'provider' => 'owner_migration_cohort',
            'subject_hash' => hash('sha256', 'migration-anchor-not-an-email'),
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        CentralWalletAccountLink::query()->create([
            'central_wallet_id' => $linkedWalletId,
            'desk_customer_id' => $linkedCustomerId,
            'site_code' => 'rdservice.in',
            'local_user_id' => '557730',
            'status' => AccountLinkStatus::Active,
            'verification_method' => 'owner_migration_cohort',
            'created_by' => 'test',
        ]);
        $this->ledgerRow($linkedWalletId, [
            'entry_type' => 'credit',
            'amount' => '499.00',
            'source_system' => 'rdservice.in',
            'business_reference' => 'REF-67345',
            'posted_at' => '2026-09-25 14:38:32',
        ]);

        $hidden = $this->walletHtml($agent, $incident);
        $this->assertStringContainsString('not linked to a Desk customer for this order', $hidden);

        app(CentralWalletCustomerIdentityEnsureService::class)->ensure(
            'rdservice.in',
            '557730',
            $email,
            '9123450555',
        );

        $html = $this->walletHtml($agent, $incident);
        $this->assertStringContainsString('₹499.00', $html);
        $this->assertStringContainsString('REF-67345', $html);
        $this->assertStringNotContainsString('not linked to a Desk customer for this order', $html);
    }

    public function test_case_without_verified_email_stays_hidden_when_an_account_link_exists(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($agent, 'rd9064-unverified@example.com', 'RD9064');
        $linkedCustomerId = 'c85258e3-fa6b-4213-97ef-305cb0496238';
        $linkedWalletId = 'dddddddd-eeee-4fff-8aaa-bbbbbbbbd406';

        $this->walletFor($linkedWalletId);
        CentralCustomer::query()->create([
            'id' => $linkedCustomerId,
            'central_wallet_id' => $linkedWalletId,
            'status' => 'active',
        ]);
        DB::table('central_customer_identity_credentials')->insert([
            'desk_customer_id' => $linkedCustomerId,
            'credential_type' => 'migration_cohort_anchor',
            'provider' => 'owner_migration_cohort',
            'subject_hash' => hash('sha256', 'migration-anchor-not-an-email'),
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        CentralWalletAccountLink::query()->create([
            'central_wallet_id' => $linkedWalletId,
            'desk_customer_id' => $linkedCustomerId,
            'site_code' => 'rdservice.in',
            'local_user_id' => '557730',
            'status' => AccountLinkStatus::Active,
            'verification_method' => 'canonical_account',
            'created_by' => 'test',
        ]);
        $this->ledgerRow($linkedWalletId, [
            'entry_type' => 'credit',
            'amount' => '499.00',
            'source_system' => 'rdservice.in',
            'business_reference' => 'LINKED-WALLET-MUST-STAY-HIDDEN',
            'posted_at' => '2026-10-07 12:00:00',
        ]);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('not linked to a Desk customer for this order', $html);
        $this->assertStringNotContainsString('₹', $html);
        $this->assertStringNotContainsString('499.00', $html);
        $this->assertStringNotContainsString('LINKED-WALLET-MUST-STAY-HIDDEN', $html);
        $this->assertStringNotContainsString($linkedWalletId, $html);
    }

    public function test_enquiry_without_customer_email_resolves_radium_money_from_one_verified_case_email(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $email = 'enquiry-wallet@example.com';
        $incident = $this->enquiryIncident($agent, 'mail@radiumbox.com');
        $customerId = 'c31d4653-b828-48ed-aff0-179da842ab49';
        $walletId = '915aa847-9af5-4040-8a93-d67ededf73af';
        $this->verifiedWalletCustomer($email, $customerId, $walletId, trustedLink: true);
        $this->ledgerRow($walletId, [
            'entry_type' => 'credit',
            'amount' => '125.00',
            'source_system' => 'radiumbox.com',
            'business_reference' => 'ENQ-RADIUM-MONEY',
            'posted_at' => '2026-12-17 10:12:35',
        ]);
        $this->linkInboundEmail($incident, 'mail@radiumbox.com');
        $this->linkInboundEmail($incident, $email);

        $ledger = app(WalletLedgerReadService::class)->forIncident($incident->fresh(), $agent);

        $this->assertSame('ready', $ledger['state']);
        $this->assertSame('125.00', $ledger['wallet']['available']);
        $this->assertCount(1, $ledger['transactions']);

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringNotContainsString('c360-wallet-balance', $html);
        $this->assertStringContainsString('+₹125.00', $html);
        $this->assertStringContainsString('ENQ-RADIUM-MONEY', $html);
        $this->assertStringNotContainsString('so Radium Money is not shown', $html);
        $this->assertStringNotContainsString('temporarily unavailable', $html);
    }

    public function test_enquiry_case_email_stays_unresolved_without_email_verification_or_when_ambiguous(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);

        $blank = $this->enquiryIncident($agent, null);
        $this->assertStringContainsString(
            'so Radium Money is not shown',
            $this->walletHtml($agent, $blank),
        );

        $unverified = $this->enquiryIncident($agent, null);
        $unverifiedEmail = 'unverified-enquiry@example.com';
        $unverifiedCustomer = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeaa01';
        $unverifiedWallet = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeaa02';
        $this->verifiedWalletCustomer($unverifiedEmail, $unverifiedCustomer, $unverifiedWallet, verified: false, trustedLink: true);
        $this->ledgerRow($unverifiedWallet, [
            'entry_type' => 'credit',
            'amount' => '80.00',
            'business_reference' => 'UNVERIFIED-MUST-STAY-HIDDEN',
            'posted_at' => '2026-12-17 10:00:00',
        ]);
        $this->linkInboundEmail($unverified, $unverifiedEmail);
        $unverifiedHtml = $this->walletHtml($agent, $unverified);
        $this->assertStringContainsString('so Radium Money is not shown', $unverifiedHtml);
        $this->assertStringNotContainsString('UNVERIFIED-MUST-STAY-HIDDEN', $unverifiedHtml);

        $ambiguous = $this->enquiryIncident($agent, 'mail@radiumbox.com');
        $this->verifiedWalletCustomer(
            'first-customer@example.com',
            'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff',
            'bbbbbbbb-cccc-4ddd-8eee-ffffffff0001',
            trustedLink: true,
        );
        $this->verifiedWalletCustomer(
            'second-customer@example.com',
            'cccccccc-dddd-4eee-8fff-000000000001',
            'cccccccc-dddd-4eee-8fff-000000000002',
            trustedLink: true,
        );
        $this->ledgerRow('bbbbbbbb-cccc-4ddd-8eee-ffffffff0001', [
            'entry_type' => 'credit',
            'amount' => '11.00',
            'business_reference' => 'AMBIGUOUS-FIRST',
            'posted_at' => '2026-12-17 09:00:00',
        ]);
        $this->ledgerRow('cccccccc-dddd-4eee-8fff-000000000002', [
            'entry_type' => 'credit',
            'amount' => '22.00',
            'business_reference' => 'AMBIGUOUS-SECOND',
            'posted_at' => '2026-12-17 09:05:00',
        ]);
        $this->linkInboundEmail($ambiguous, 'first-customer@example.com');
        $this->linkInboundEmail($ambiguous, 'second-customer@example.com');
        $ambiguousHtml = $this->walletHtml($agent, $ambiguous);
        $this->assertStringContainsString('so Radium Money is not shown', $ambiguousHtml);
        $this->assertStringNotContainsString('AMBIGUOUS-FIRST', $ambiguousHtml);
        $this->assertStringNotContainsString('AMBIGUOUS-SECOND', $ambiguousHtml);

        Schema::table('central_customer_identity_credentials', function ($table): void {
            $table->dropUnique('central_customer_credentials_subject_uq');
        });
        $sharedEmail = 'shared-enquiry@example.com';
        $shared = $this->enquiryIncident($agent, null);
        $this->verifiedWalletCustomer(
            $sharedEmail,
            'dddddddd-eeee-4fff-8aaa-111111111111',
            'dddddddd-eeee-4fff-8aaa-111111111112',
            trustedLink: true,
        );
        $this->verifiedWalletCustomer(
            $sharedEmail,
            'eeeeeeee-ffff-4aaa-8bbb-222222222222',
            'eeeeeeee-ffff-4aaa-8bbb-222222222223',
            trustedLink: true,
        );
        $this->linkInboundEmail($shared, $sharedEmail);
        $this->ledgerRow('dddddddd-eeee-4fff-8aaa-111111111112', [
            'entry_type' => 'credit',
            'amount' => '33.00',
            'business_reference' => 'SHARED-EMAIL-HIDDEN',
            'posted_at' => '2026-12-17 09:10:00',
        ]);
        $sharedHtml = $this->walletHtml($agent, $shared);
        $this->assertStringContainsString('so Radium Money is not shown', $sharedHtml);
        $this->assertStringNotContainsString('SHARED-EMAIL-HIDDEN', $sharedHtml);

        $revoked = $this->enquiryIncident($agent, null);
        $revokedEmail = 'revoked-enquiry@example.com';
        $revokedWallet = 'ffffffff-aaaa-4bbb-8ccc-333333333333';
        $this->verifiedWalletCustomer(
            $revokedEmail,
            'ffffffff-aaaa-4bbb-8ccc-333333333334',
            $revokedWallet,
            trustedLink: true,
            linkStatus: AccountLinkStatus::Revoked,
        );
        $this->linkInboundEmail($revoked, $revokedEmail);
        $this->ledgerRow($revokedWallet, [
            'entry_type' => 'credit',
            'amount' => '44.00',
            'business_reference' => 'REVOKED-LINK-HIDDEN',
            'posted_at' => '2026-12-17 09:15:00',
        ]);
        $revokedHtml = $this->walletHtml($agent, $revoked);
        $this->assertStringContainsString('so Radium Money is not shown', $revokedHtml);
        $this->assertStringNotContainsString('REVOKED-LINK-HIDDEN', $revokedHtml);
    }

    public function test_real_order_email_does_not_fall_through_to_a_different_inbound_address(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($agent, 'order-customer@example.com', 'RD-ORDER-EMAIL');
        $walletId = '12121212-3434-4545-8656-787878787878';
        $this->verifiedWalletCustomer('inbound-only@example.com', '12121212-3434-4545-8656-787878787879', $walletId, trustedLink: true);
        $this->ledgerRow($walletId, [
            'entry_type' => 'credit',
            'amount' => '77.00',
            'business_reference' => 'INBOUND-MUST-NOT-OVERRIDE-ORDER',
            'posted_at' => '2026-12-17 11:00:00',
        ]);
        $this->linkInboundEmail($incident, 'inbound-only@example.com');

        $html = $this->walletHtml($agent, $incident);

        $this->assertStringContainsString('so Radium Money is not shown', $html);
        $this->assertStringNotContainsString('INBOUND-MUST-NOT-OVERRIDE-ORDER', $html);
        $this->assertStringNotContainsString('₹77.00', $html);
    }

    public function test_drawer_renders_radium_money_mark(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $incident = $this->incidentFor($agent, self::EMAIL, 'RD-MARK');

        $html = $this->actingAs($agent)
            ->get(route('dashboard.service-cases.customer-360', $incident))
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertStringContainsString('data-c360-stitch-wallet', $html);
        $this->assertStringContainsString('data-c360-stitch-wallet-summary', $html);
        $this->assertStringContainsString('title="Radium Money"', $html);
        $this->assertStringContainsString('aria-label="Radium Money"', $html);
        $this->assertStringContainsString('c360-radium-money-icon', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('fill="currentColor"', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString('>Radium Money</span>', $html);
        $this->assertStringNotContainsString('bi bi-wallet2', $html);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function walletHtml(User $viewer, Incident $incident, array $query = []): string
    {
        $query = ['tab' => '1', ...$query];
        Http::fake();

        $response = $this->actingAs($viewer)
            ->getJson(route('dashboard.service-cases.customer-360.wallet-ledger', $incident).'?'.http_build_query($query))
            ->assertOk();

        Http::assertNothingSent();

        return (string) $response->json('html');
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function verifiedCustomerCase(User $actor): Incident
    {
        $this->walletFor(self::CWID);
        CentralCustomer::query()->create([
            'id' => self::CUSTOMER_ID,
            'central_wallet_id' => self::CWID,
            'status' => 'active',
        ]);
        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => self::CUSTOMER_ID,
            'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
            'provider' => 'desk_email',
            'subject_hash' => app(CustomerIdentitySubjectHasher::class)->hashVerifiedEmail(self::EMAIL),
            'verified_at' => now(),
        ]);

        return $this->incidentFor($actor, self::EMAIL, 'RN172');
    }

    private function incidentFor(User $actor, string $email, string $orderCode): Incident
    {
        $order = Order::query()->create([
            'order_id' => $orderCode,
            'customer_email' => $email,
            'customer_name' => 'Ravi',
            'customer_phone' => '9123456780',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Wallet case',
            'description' => 'Wallet case.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'assigned_to_user_id' => $actor->id,
        ]);
    }

    private function enquiryIncident(User $actor, ?string $orderEmail): Incident
    {
        $order = Order::query()->create([
            'order_id' => 'INQ-'.Str::upper(Str::random(8)),
            'customer_email' => $orderEmail,
            'customer_name' => 'Enquiry customer',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'Sales Lead',
            'source' => IncidentSource::Email,
            'title' => 'Buy device inquiry',
            'description' => 'Enquiry case.',
            'status' => IncidentStatus::Open,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'assigned_to_user_id' => $actor->id,
        ]);
    }

    private function verifiedWalletCustomer(
        string $email,
        string $customerId,
        string $walletId,
        bool $verified = true,
        bool $trustedLink = false,
        AccountLinkStatus $linkStatus = AccountLinkStatus::Active,
    ): void {
        $this->walletFor($walletId);
        CentralCustomer::query()->create([
            'id' => $customerId,
            'central_wallet_id' => $walletId,
            'status' => 'active',
        ]);
        if ($verified) {
            CentralCustomerIdentityCredential::query()->create([
                'desk_customer_id' => $customerId,
                'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
                'provider' => 'desk_email',
                'subject_hash' => app(CustomerIdentitySubjectHasher::class)->hashVerifiedEmail($email),
                'verified_at' => now(),
            ]);
        }

        if (! $trustedLink && $linkStatus === AccountLinkStatus::Active) {
            return;
        }

        CentralWalletAccountLink::query()->create([
            'central_wallet_id' => $walletId,
            'desk_customer_id' => $customerId,
            'site_code' => 'radiumbox.com',
            'local_user_id' => (string) random_int(100000, 999999),
            'status' => $linkStatus,
            'verification_method' => 'verified_email',
            'linked_at' => $linkStatus === AccountLinkStatus::Active ? now() : null,
            'revoked_at' => $linkStatus === AccountLinkStatus::Revoked ? now() : null,
            'created_by' => 'test',
        ]);
    }

    private function linkInboundEmail(Incident $incident, string $fromEmail): void
    {
        IncomingEmailMessage::query()->create([
            'mailbox' => 'mail@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => 'p11-'.Str::uuid(),
            'from_email' => $fromEmail,
            'subject' => 'Enquiry',
            'preview' => 'Enquiry',
            'received_at' => now(),
            'status' => IncomingEmailMessageStatus::Linked,
            'incident_id' => $incident->id,
            'order_id' => $incident->order_id,
        ]);
    }

    private function walletFor(string $cwid): void
    {
        CentralWallet::query()->create([
            'id' => $cwid,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ledgerRow(string $cwid, array $attributes = []): CentralWalletLedgerEntry
    {
        $entry = new CentralWalletLedgerEntry;
        $entry->forceFill(array_merge([
            'central_wallet_id' => $cwid,
            'entry_type' => 'credit',
            'amount' => '1.00',
            'currency' => 'INR',
            'status' => LedgerEntryStatus::Posted,
            'source_system' => 'rdservice.in',
            'source_reference' => null,
            'correlation_id' => (string) Str::uuid(),
            'business_reference' => null,
            'posted_at' => now(),
        ], $attributes));
        $entry->save();

        return $entry;
    }

    private function createVerifiedFiveEntries(): void
    {
        $this->ledgerRow(self::CWID, [
            'id' => 55,
            'entry_type' => 'credit',
            'amount' => '499.00',
            'source_system' => 'rdservice.in',
            'source_reference' => 'users_wallet:2540',
            'business_reference' => 'REF-2026-000300',
            'posted_at' => '2026-10-02 11:55:57',
        ]);
        $this->ledgerRow(self::CWID, [
            'id' => 56,
            'entry_type' => 'debit',
            'amount' => '50.00',
            'source_system' => 'rdservice.in',
            'source_reference' => 'checkout:rd_service',
            'business_reference' => 'RD13874',
            'posted_at' => '2026-10-02 15:56:47',
        ]);
        $this->ledgerRow(self::CWID, [
            'id' => 57,
            'entry_type' => 'debit',
            'amount' => '50.00',
            'source_system' => 'rdservice.net',
            'source_reference' => 'checkout:rd_service',
            'business_reference' => 'RN172',
            'posted_at' => '2026-10-02 22:51:49',
        ]);
        $this->ledgerRow(self::CWID, [
            'id' => 58,
            'entry_type' => 'debit',
            'amount' => '1.00',
            'source_system' => 'rdservice.in',
            'business_reference' => 'PROBE-NO-OP',
            'posted_at' => '2026-10-04 20:12:29',
        ]);
        $this->ledgerRow(self::CWID, [
            'id' => 59,
            'entry_type' => 'reversal',
            'amount' => '1.00',
            'source_system' => 'rdservice.in',
            'source_reference' => 'corrective_reversal:ledger_entry:58',
            'business_reference' => 'PROBE-NO-OP-CORRECTION',
            'original_ledger_entry_id' => 58,
            'posted_at' => '2026-10-04 20:17:02',
        ]);
    }
}
