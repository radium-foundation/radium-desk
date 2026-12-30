<?php

namespace Tests\Feature\Upi;

use App\CentralWallet\Application\CashfreeCentralCustomerBinder;
use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\UpiPaymentRequestStatus;
use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Notifications\UpiPaymentVerifierPingNotification;
use App\Services\IncidentReferenceService;
use App\Services\Upi\UpiPaymentRequestService;
use App\Services\Wallet\WalletLedgerReadService;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class UpiPaymentRequestV2Test extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $verifier;

    private FinanceBankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->staff = User::factory()->create(['is_active' => true]);
        $this->staff->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);

        $this->verifier = User::factory()->create(['is_active' => true, 'name' => 'Shipra']);
        $this->verifier->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->verifier->givePermissionTo(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY);

        $this->account = FinanceBankAccount::query()->create([
            'bank_name' => 'HDFC Bank',
            'account_name' => 'Phil Technologies',
            'last_four' => '4343',
            'is_active' => true,
        ]);
        FinanceBankAccountUpiProfile::query()->create([
            'finance_bank_account_id' => $this->account->id,
            'vpa' => '8434384343@upi',
            'payee_name' => 'Phil Technologies',
            'is_enabled' => true,
        ]);
    }

    public function test_whatsapp_delivery_uses_direct_media_inside_service_window(): void
    {
        $message = $this->fakeOutboundMessage();

        $inbox = Mockery::mock(WhatsAppCloudInboxService::class);
        $inbox->shouldReceive('customerPhoneWithin24HourServiceWindow')->once()->andReturnTrue();
        $this->app->instance(WhatsAppCloudInboxService::class, $inbox);

        $client = Mockery::mock(WhatsAppCloudClient::class);
        $client->shouldReceive('sendMedia')->once()->andReturn($message);
        $this->app->instance(WhatsAppCloudClient::class, $client);

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Window Customer',
            '9888877776',
            150,
            $this->account->id,
        );

        $sent = app(UpiPaymentRequestService::class)->sendViaWhatsApp($request, $this->staff);

        $this->assertSame('whatsapp_direct_media', $sent->sent_via);
    }

    public function test_whatsapp_delivery_uses_utility_template_outside_service_window(): void
    {
        $message = $this->fakeOutboundMessage('template');

        $inbox = Mockery::mock(WhatsAppCloudInboxService::class);
        $inbox->shouldReceive('customerPhoneWithin24HourServiceWindow')->once()->andReturnFalse();
        $this->app->instance(WhatsAppCloudInboxService::class, $inbox);

        $client = Mockery::mock(WhatsAppCloudClient::class);
        $client->shouldReceive('sendTemplateWithImageHeader')->once()->andReturn($message);
        $this->app->instance(WhatsAppCloudClient::class, $client);

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Cold Customer',
            '9777766665',
            200,
            $this->account->id,
        );

        $sent = app(UpiPaymentRequestService::class)->sendViaWhatsApp($request, $this->staff);

        $this->assertSame('whatsapp_utility_template', $sent->sent_via);
    }

    public function test_whatsapp_delivery_falls_back_to_template_when_meta_rejects_direct_media(): void
    {
        $message = $this->fakeOutboundMessage('template');

        $inbox = Mockery::mock(WhatsAppCloudInboxService::class);
        $inbox->shouldReceive('customerPhoneWithin24HourServiceWindow')->once()->andReturnTrue();
        $this->app->instance(WhatsAppCloudInboxService::class, $inbox);

        $client = Mockery::mock(WhatsAppCloudClient::class);
        $client->shouldReceive('sendMedia')->once()->andThrow(new RuntimeException('Meta WhatsApp send failed: HTTP 400 (#131047) re-engagement message'));
        $client->shouldReceive('sendTemplateWithImageHeader')->once()->andReturn($message);
        $this->app->instance(WhatsAppCloudClient::class, $client);

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Fallback Customer',
            '9666655554',
            250,
            $this->account->id,
        );

        $sent = app(UpiPaymentRequestService::class)->sendViaWhatsApp($request, $this->staff);

        $this->assertSame('whatsapp_utility_template', $sent->sent_via);
    }

    public function test_verification_idempotently_credits_radium_money_wallet(): void
    {
        $this->seedWalletForPhone('9111222333');

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Wallet Customer',
            '9111222333',
            100,
            $this->account->id,
        );

        $verified = app(UpiPaymentRequestService::class)->verifyPayment(
            $request,
            $this->verifier,
            'UTRWALLET1',
            '100.00',
            true,
            true,
        );

        $this->assertSame(UpiPaymentRequestStatus::Verified, $verified->status);

        $this->assertDatabaseHas('central_wallet_ledger_entries', [
            'source_reference' => 'upi_payment_request:'.$request->id,
            'entry_type' => LedgerEntryType::Credit->value,
            'amount' => '100.00',
        ]);

        app(UpiPaymentRequestService::class)->verifyPayment(
            $verified,
            $this->verifier,
            'UTRWALLET1',
            '100.00',
            true,
            true,
        );

        $this->assertSame(
            1,
            CentralWalletLedgerEntry::query()
                ->where('source_reference', 'upi_payment_request:'.$request->id)
                ->where('entry_type', LedgerEntryType::Credit)
                ->count(),
        );
    }

    public function test_verification_credits_customer_360_wallet_for_order_bound_phone_without_mobile_credential(): void
    {
        config([
            'central_wallet.ledger_read.customer_history.authorized_source_systems' => [
                'radiumbox.com',
                'rdservice.in',
                'rdservice.net',
                'radium_desk',
            ],
        ]);

        $customerId = (string) Str::uuid();
        $walletId = '74f1021d-8acc-43ed-8b8d-c0bf790235d8';
        $email = 'dileepsen12@gmail.com';
        $phone = '9266166524';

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
            'provider' => CashfreeCentralCustomerBinder::PROVIDER_DESK_EMAIL,
            'subject_hash' => app(CustomerIdentitySubjectHasher::class)->hashVerifiedEmail($email),
            'verified_at' => now(),
            'metadata' => [
                'source' => 'cashfree_webhook',
                'order_id' => 'RA3506774',
            ],
        ]);

        Order::query()->create([
            'order_id' => 'RA3506774',
            'customer_id' => $customerId,
            'customer_email' => $email,
            'customer_name' => 'DILEEP SEN',
            'customer_phone' => $phone,
            'status' => 'active',
            'created_by' => $this->staff->id,
        ]);

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'DILEEP SEN',
            $phone,
            1,
            $this->account->id,
        );

        app(UpiPaymentRequestService::class)->verifyPayment(
            $request,
            $this->verifier,
            '322207493630',
            '1.00',
            true,
            true,
        );

        $this->assertDatabaseHas('central_wallet_ledger_entries', [
            'central_wallet_id' => $walletId,
            'source_reference' => 'upi_payment_request:'.$request->id,
            'entry_type' => LedgerEntryType::Credit->value,
            'amount' => '1.00',
            'business_reference' => $request->public_ref,
        ]);

        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);
        $order = Order::query()->where('order_id', 'RA3506774')->firstOrFail();
        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Wallet visibility',
            'description' => 'Wallet visibility.',
            'status' => IncidentStatus::Open,
            'created_by' => $agent->id,
            'updated_by' => $agent->id,
            'assigned_to_user_id' => $agent->id,
        ]);

        $ledger = app(WalletLedgerReadService::class)->forIncident($incident, $agent);
        $this->assertSame('ready', $ledger['state'] ?? null);
        $this->assertSame('1.00', $ledger['wallet']['available'] ?? null);
        $this->assertNotSame('No wallet transactions yet.', $ledger['empty_message'] ?? null);
        $this->assertContains(
            $request->public_ref,
            array_column($ledger['transactions'] ?? [], 'business_reference'),
        );
    }

    public function test_verification_accepts_plus_ninety_one_phone_when_order_uses_ten_digits(): void
    {
        $customerId = (string) Str::uuid();
        $walletId = (string) Str::uuid();

        CentralWallet::query()->create(['id' => $walletId, 'status' => 'active']);
        CentralCustomer::query()->create([
            'id' => $customerId,
            'central_wallet_id' => $walletId,
            'status' => 'active',
        ]);
        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => $customerId,
            'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
            'provider' => CashfreeCentralCustomerBinder::PROVIDER_DESK_EMAIL,
            'subject_hash' => app(CustomerIdentitySubjectHasher::class)->hashVerifiedEmail('plus91@example.com'),
            'verified_at' => now(),
        ]);

        Order::query()->create([
            'order_id' => 'RA9000001',
            'customer_id' => $customerId,
            'customer_email' => 'plus91@example.com',
            'customer_name' => 'Plus Customer',
            'customer_phone' => '9266166524',
            'status' => 'active',
            'created_by' => $this->staff->id,
        ]);

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Plus Customer',
            '+919266166524',
            2,
            $this->account->id,
        );

        app(UpiPaymentRequestService::class)->verifyPayment(
            $request,
            $this->verifier,
            'UTRPLUS91',
            '2.00',
            true,
            true,
        );

        $this->assertDatabaseHas('central_wallet_ledger_entries', [
            'central_wallet_id' => $walletId,
            'source_reference' => 'upi_payment_request:'.$request->id,
            'amount' => '2.00',
        ]);
    }

    public function test_verification_without_wallet_credit_skips_ledger_entry(): void
    {
        $this->seedWalletForPhone('9222333444');

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'No Wallet Credit',
            '9222333444',
            75,
            $this->account->id,
        );

        app(UpiPaymentRequestService::class)->verifyPayment(
            $request,
            $this->verifier,
            'UTRNOWALLET',
            '75.00',
            true,
            false,
        );

        $this->assertDatabaseMissing('central_wallet_ledger_entries', [
            'source_reference' => 'upi_payment_request:'.$request->id,
        ]);
    }

    public function test_agent_ping_notifies_verifier_with_cooldown(): void
    {
        config(['todos.telegram_enabled' => false]);
        Notification::fake();
        Cache::flush();

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Ping Customer',
            '9333444555',
            50,
            $this->account->id,
        );

        $this->actingAs($this->staff)
            ->postJson(route('upi.payment-requests.ping-verifier', $request), [
                'utr_hint' => 'UPI123456',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Shipra pinged.');

        Notification::assertSentTo($this->verifier, UpiPaymentVerifierPingNotification::class);

        $this->actingAs($this->staff)
            ->postJson(route('upi.payment-requests.ping-verifier', $request))
            ->assertUnprocessable();
    }

    public function test_customer_upi_request_defaults_to_twenty_four_hour_expiry(): void
    {
        config(['pos.customer_upi_request_expires_minutes' => 1440]);

        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Expiry Customer',
            '9777666555',
            10,
            $this->account->id,
        );

        $this->assertNotNull($request->expires_at);
        $this->assertTrue($request->expires_at->greaterThan(now()->addMinutes(1430)));
        $this->assertTrue($request->expires_at->lessThanOrEqualTo(now()->addMinutes(1440)->addMinute()));
    }

    public function test_expired_customer_upi_request_can_be_verified(): void
    {
        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Expired Customer',
            '9666555444',
            25,
            $this->account->id,
        );

        $request->update([
            'status' => UpiPaymentRequestStatus::Expired,
            'expires_at' => now()->subHour(),
        ]);

        $verified = app(UpiPaymentRequestService::class)->verifyPayment(
            $request->fresh(),
            $this->verifier,
            'UTREXPIRED1',
            '25.00',
            true,
            false,
        );

        $this->assertSame(UpiPaymentRequestStatus::Verified, $verified->status);
        $this->assertSame('UTREXPIRED1', $verified->utr);
    }

    public function test_cancelled_customer_upi_request_cannot_be_verified(): void
    {
        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Cancelled Customer',
            '9555444333',
            15,
            $this->account->id,
        );

        app(UpiPaymentRequestService::class)->cancel($request, $this->staff, 'Test cancel');

        $this->expectException(ValidationException::class);
        app(UpiPaymentRequestService::class)->verifyPayment(
            $request->fresh(),
            $this->verifier,
            'UTRCANCEL1',
            '15.00',
            true,
            false,
        );
    }

    public function test_finance_workspace_shows_upi_verification_link_for_verifier(): void
    {
        app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Pending',
            '9444555666',
            10,
            $this->account->id,
        );

        $this->actingAs($this->verifier)
            ->get(route('finance.payments.index'))
            ->assertOk()
            ->assertSee('UPI Verification')
            ->assertSee(route('pos.upi.customer-requests.index'), false);
    }

    private function fakeOutboundMessage(string $type = 'image'): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.'.uniqid('', true),
            'phone_number_id' => '1',
            'wa_id' => '919999999999',
            'customer_phone' => '9999999999',
            'direction' => 'outbound',
            'message_type' => $type,
            'media_status' => 'none',
            'delivery_status' => 'sent',
        ]);
    }

    private function seedWalletForPhone(string $phone): void
    {
        $wallet = CentralWallet::query()->create([
            'id' => (string) Str::uuid(),
            'status' => 'active',
        ]);
        $customer = CentralCustomer::query()->create([
            'id' => (string) Str::uuid(),
            'central_wallet_id' => $wallet->id,
            'status' => 'active',
        ]);

        $hasher = app(CustomerIdentitySubjectHasher::class);
        $hash = $hasher->hashVerifiedMobileE164('+91'.substr($phone, -10));

        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => $customer->id,
            'credential_type' => CustomerIdentityCredentialType::VerifiedMobile,
            'provider' => 'desk_mobile',
            'subject_hash' => $hash,
            'verified_at' => now(),
        ]);
    }
}
