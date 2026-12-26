<?php

namespace Tests\Feature\Upi;

use App\Enums\UpiPaymentRequestStatus;
use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Upi\UpiPaymentRequestService;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class DynamicUpiQrSenderTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $verifier;

    private FinanceBankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_navbar_renders_send_upi_qr_button_when_receiving_accounts_exist(): void
    {
        $this->withoutVite();

        $this->actingAs($this->staff)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-upi-qr-open', false)
            ->assertSee('aria-label="Send UPI QR"', false);
    }

    public function test_staff_can_create_and_download_dynamic_upi_qr_with_mocked_whatsapp(): void
    {
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.test',
            'phone_number_id' => '1',
            'wa_id' => '919999999999',
            'customer_phone' => '9999999999',
            'direction' => 'outbound',
            'message_type' => 'image',
            'media_status' => 'none',
            'delivery_status' => 'sent',
        ]);
        $inbox = Mockery::mock(WhatsAppCloudInboxService::class);
        $inbox->shouldReceive('customerPhoneWithin24HourServiceWindow')->once()->andReturnTrue();
        $this->app->instance(WhatsAppCloudInboxService::class, $inbox);

        $client = Mockery::mock(WhatsAppCloudClient::class);
        $client->shouldReceive('sendMedia')->once()->andReturn($message);
        $this->app->instance(WhatsAppCloudClient::class, $client);

        $service = app(UpiPaymentRequestService::class);
        $request = $service->createRequest(
            $this->staff,
            'Test Customer',
            '9999999999',
            499.50,
            $this->account->id,
        );

        $this->assertSame(UpiPaymentRequestStatus::Pending, $request->status);
        $this->assertStringStartsWith('upi://pay?', $request->upi_uri);

        $sent = $service->sendViaWhatsApp($request, $this->staff);
        $this->assertSame('whatsapp_direct_media', $sent->sent_via);
        $this->assertSame('wamid.test', $sent->whatsapp_message_id);

        $pngResponse = $this->actingAs($this->staff)
            ->get(route('upi.payment-requests.qr', $request));
        $pngResponse->assertOk();
        $this->assertStringStartsWith("\x89PNG", $pngResponse->getContent());
    }

    public function test_regular_staff_cannot_verify_customer_upi_request(): void
    {
        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Test Customer',
            '9999999999',
            100,
            $this->account->id,
        );

        $this->actingAs($this->staff)
            ->post(route('pos.upi.customer-requests.verify', $request), [
                'utr' => 'UTR123',
                'confirmed_amount' => '100.00',
                'bank_checked' => '1',
            ])
            ->assertForbidden();
    }

    public function test_verifier_can_verify_with_matching_amount_and_rejects_duplicate_utr(): void
    {
        $service = app(UpiPaymentRequestService::class);
        $first = $service->createRequest($this->staff, 'A', '9111111111', 200, $this->account->id);
        $second = $service->createRequest($this->staff, 'B', '9222222222', 200, $this->account->id);

        $verified = $service->verifyPayment($first, $this->verifier, 'SHAREDUTR1', '200.00', true);
        $this->assertSame(UpiPaymentRequestStatus::Verified, $verified->status);

        $this->expectException(ValidationException::class);
        $service->verifyPayment($second, $this->verifier, 'SHAREDUTR1', '200.00', true);
    }

    public function test_verifier_rejects_mismatched_amount(): void
    {
        $request = app(UpiPaymentRequestService::class)->createRequest(
            $this->staff,
            'Test',
            '9333333333',
            300,
            $this->account->id,
        );

        $this->expectException(ValidationException::class);
        app(UpiPaymentRequestService::class)->verifyPayment($request, $this->verifier, 'UTR300', '299.99', true);
    }

    public function test_setup_hdfc_upi_command_is_idempotent(): void
    {
        $this->verifier->update(['email' => 'shipra@radiumbox.com']);

        $this->artisan('desk:setup-hdfc-upi')->assertSuccessful();

        $this->assertSame(1, FinanceBankAccount::query()
            ->where('bank_name', 'HDFC Bank')
            ->where('account_name', 'Phil Technologies')
            ->where('last_four', '4343')
            ->count());
        $this->assertSame(1, FinanceBankAccountUpiProfile::query()->where('vpa', '8434384343@upi')->count());
        $this->assertTrue($this->verifier->fresh()->can(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY));

        $this->artisan('desk:setup-hdfc-upi')->assertSuccessful();
        $this->assertSame(1, FinanceBankAccount::query()->where('last_four', '4343')->count());
    }

    public function test_regular_staff_cannot_open_pos_upi_verify_queue(): void
    {
        $this->staff->givePermissionTo(RolePermissionSeeder::PERMISSION_POS_SELL);

        $this->actingAs($this->staff)
            ->get(route('pos.upi.payments.index'))
            ->assertForbidden();
    }

    public function test_recent_and_store_accept_alphanumeric_business_order_id(): void
    {
        $order = Order::factory()->create(['order_id' => 'RA3506774', 'customer_phone' => '9999999999']);

        $recent = $this->actingAs($this->staff)
            ->getJson(route('upi.payment-requests.recent', [
                'phone' => '9999999999',
                'order_id' => 'RA3506774',
            ]));

        $recent->assertOk();
        $recent->assertJsonStructure(['requests', 'accounts', 'default_account_id']);
        $this->assertNotEmpty($recent->json('accounts'));

        $created = $this->actingAs($this->staff)
            ->postJson(route('upi.payment-requests.store'), [
                'customer_name' => 'Alphanumeric Order',
                'customer_phone' => '9999999999',
                'amount' => '150.00',
                'finance_bank_account_id' => $this->account->id,
                'order_id' => 'RA3506774',
            ]);

        $created->assertOk();
        $created->assertJsonPath('request.payee_name', 'Phil Technologies');
        $this->assertDatabaseHas('upi_payment_requests', [
            'order_id' => $order->id,
            'customer_phone' => '9999999999',
        ]);
    }

    public function test_recent_endpoint_returns_vpa_labels_without_masked_digits(): void
    {
        $indusInd = FinanceBankAccount::query()->create([
            'bank_name' => 'IndusInd Bank',
            'account_name' => 'Phil Technologies',
            'last_four' => '0000',
            'is_active' => true,
        ]);
        FinanceBankAccountUpiProfile::query()->create([
            'finance_bank_account_id' => $indusInd->id,
            'vpa' => 'radium@upi',
            'payee_name' => 'Phil Technologies',
            'is_enabled' => true,
        ]);

        $recent = $this->actingAs($this->staff)
            ->getJson(route('upi.payment-requests.recent', ['phone' => '9999999999']));

        $recent->assertOk();
        $labels = collect($recent->json('accounts'))->pluck('label')->all();
        $this->assertContains('IndusInd Bank · radium@upi (Primary)', $labels);
        $this->assertContains('HDFC Bank · 8434384343@upi', $labels);
        $this->assertStringNotContainsString('••••', implode("\n", $labels));
    }

    public function test_store_returns_json_validation_error_when_amount_missing(): void
    {
        $this->actingAs($this->staff)
            ->postJson(route('upi.payment-requests.store'), [
                'customer_name' => 'Test',
                'customer_phone' => '9999999999',
                'finance_bank_account_id' => $this->account->id,
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors']);
    }
}
