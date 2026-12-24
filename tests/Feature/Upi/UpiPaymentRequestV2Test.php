<?php

namespace Tests\Feature\Upi;

use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Enums\UpiPaymentRequestStatus;
use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Notifications\UpiPaymentVerifierPingNotification;
use App\Services\Upi\UpiPaymentRequestService;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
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
