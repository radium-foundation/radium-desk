<?php

namespace Tests\Feature\Pos;

use App\CentralWallet\Application\CustomerIdentitySubjectHasher;
use App\CentralWallet\Application\LedgerService;
use App\CentralWallet\Domain\Cwid;
use App\CentralWallet\Domain\Enums\CustomerIdentityCredentialType;
use App\CentralWallet\Domain\Enums\LedgerEntryType;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomer;
use App\CentralWallet\Infrastructure\Persistence\CentralCustomerIdentityCredential;
use App\CentralWallet\Infrastructure\Persistence\CentralWallet;
use App\CentralWallet\Infrastructure\Persistence\CentralWalletLedgerEntry;
use App\Enums\CommerceOrderStatus;
use App\Enums\InventorySaleStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Http\Controllers\Pos\CounterController;
use App\Models\CommerceOrder;
use App\Models\InventoryBranch;
use App\Models\InventoryCustomer;
use App\Models\InventoryProduct;
use App\Models\InventorySale;
use App\Models\InventoryUserBranch;
use App\Models\Order;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Support\Inventory\PosSalePaymentState;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\DisablesRequestForgeryProtection;
use Tests\TestCase;

class PosOrderLookupAndRadiumMoneyWalletTest extends TestCase
{
    use DisablesRequestForgeryProtection;
    use RefreshDatabase;

    private User $seller;

    private InventoryBranch $branch;

    private PosSaleService $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();
        $this->disableRequestForgeryProtection();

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
        $this->sales = app(PosSaleService::class);
    }

    public function test_lookup_by_previous_order_ids_returns_customer_and_live_wallet_balance(): void
    {
        $phone = '9811122233';
        $email = 'wallet.buyer@example.test';
        $this->seedWallet($phone, $email, '250.00');

        InventoryCustomer::query()->create([
            'name' => 'Wallet Buyer',
            'phone' => $phone,
            'email' => $email,
            'gstin' => '07AAAAA0000A1Z5',
        ]);

        Order::factory()->create([
            'order_id' => 'RBP3525',
            'customer_name' => 'Wallet Buyer',
            'customer_phone' => $phone,
            'customer_email' => $email,
            'gst_number' => '07AAAAA0000A1Z5',
        ]);
        CommerceOrder::query()->create([
            'order_no' => 'CO-RBP3525',
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => 'RBP3525',
            'source_order_id' => 'RBP3525',
            'idempotency_key' => 'commerce:RBP3525',
            'payload_hash' => hash('sha256', 'RBP3525'),
            'status' => CommerceOrderStatus::Invoiced,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'customer_name' => 'Wallet Buyer',
            'customer_phone' => $phone,
            'customer_email' => $email,
            'buyer_gstin' => '07AAAAA0000A1Z5',
            'billing_address' => '12 Connaught Place',
            'billing_state' => 'Delhi',
            'billing_address_structured' => [
                'line1' => '12 Connaught Place',
                'city' => 'New Delhi',
                'state' => 'Delhi',
                'pincode' => '110001',
            ],
            'place_of_supply_state' => 'Delhi',
            'taxable_value' => 100,
            'tax_total' => 18,
            'order_value' => 118,
            'ordered_at' => now(),
            'received_at' => now(),
        ]);

        Order::factory()->create([
            'order_id' => 'RD88991',
            'customer_name' => 'Wallet Buyer',
            'customer_phone' => $phone,
            'customer_email' => $email,
        ]);

        $customer = InventoryCustomer::query()->where('phone', $phone)->firstOrFail();
        InventorySale::query()->create([
            'sale_no' => 'POS-6720',
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'buyer_name' => 'Wallet Buyer',
            'buyer_gstin' => '07AAAAA0000A1Z5',
            'billing_address' => '12 Connaught Place',
            'billing_address_structured' => [
                'line1' => '12 Connaught Place',
                'city' => 'New Delhi',
                'state' => 'Delhi',
                'pincode' => '110001',
            ],
            'place_of_supply_state' => 'Delhi',
            'status' => InventorySaleStatus::Completed,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 18,
            'total' => 118,
            'payment_method' => 'CASH',
            'completed_at' => now(),
        ]);

        foreach (['RBP3525', 'RD88991', 'POS-6720'] as $orderId) {
            $this->actingAs($this->seller)
                ->getJson(route('pos.customers.lookup', ['order_id' => $orderId]))
                ->assertOk()
                ->assertJsonPath('found', true)
                ->assertJsonPath('phone', $phone)
                ->assertJsonPath('name', 'Wallet Buyer')
                ->assertJsonPath('email', $email)
                ->assertJsonPath('radium_money_balance', '250.00');
        }

        $this->actingAs($this->seller)
            ->getJson(route('pos.customers.lookup', ['order_id' => 'RBP3525']))
            ->assertJsonPath('gstin', '07AAAAA0000A1Z5')
            ->assertJsonPath('billing_address', '12 Connaught Place')
            ->assertJsonPath('billing_city', 'New Delhi')
            ->assertJsonPath('billing_state', 'Delhi')
            ->assertJsonPath('billing_pincode', '110001')
            ->assertJsonPath('place_of_supply_state', 'Delhi');

        $this->actingAs($this->seller)
            ->getJson(route('pos.customers.lookup', ['phone' => $phone]))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('radium_money_balance', '250.00');

        $this->actingAs($this->seller)
            ->get(route('pos.counter.create', ['branch_id' => $this->branch->id]))
            ->assertOk()
            ->assertSee('Fetch by Order ID')
            ->assertSee('Apply Radium Money Wallet');
    }

    public function test_full_wallet_sale_debits_cart_total_and_leaves_remainder(): void
    {
        $phone = '9822233344';
        $wallet = $this->seedWallet($phone, 'full.wallet@example.test', '200.00');
        $product = $this->stockProduct('WALLET-FULL');

        $sale = $this->sales->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Full Wallet', 'phone' => $phone, 'email' => 'full.wallet@example.test'],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-WALLET-FULL'],
            ]],
            paymentMethod: CounterController::POS_PAYMENT_METHOD_RADIUM_MONEY,
            actor: $this->seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
            walletAmount: 118,
        );

        $this->assertFalse(PosSalePaymentState::isPaymentPending($sale));
        $this->assertSame(CounterController::POS_PAYMENT_METHOD_RADIUM_MONEY, $sale->payment_method);
        $this->assertSame('118.00', number_format((float) $sale->wallet_amount, 2, '.', ''));
        $this->assertSame('82.00', app(LedgerService::class)->availableBalance($wallet['wallet_id']));
        $this->assertSame(1, CentralWalletLedgerEntry::query()
            ->where('business_reference', $sale->sale_no)
            ->where('entry_type', LedgerEntryType::Debit)
            ->count());

        $this->actingAs($this->seller)
            ->get(route('pos.sales.show', $sale))
            ->assertOk()
            ->assertSee('Radium Money')
            ->assertSee('118.00');
    }

    public function test_split_wallet_sale_debits_wallet_amount_and_records_remainder(): void
    {
        $phone = '9833344455';
        $wallet = $this->seedWallet($phone, 'split.wallet@example.test', '50.00');
        $product = $this->stockProduct('WALLET-SPLIT');

        $sale = $this->sales->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Split Wallet', 'phone' => $phone, 'email' => 'split.wallet@example.test'],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-WALLET-SPLIT'],
            ]],
            paymentMethod: 'CASH',
            actor: $this->seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
            walletAmount: 40,
        );

        $this->assertSame('CASH', $sale->payment_method);
        $this->assertSame('40.00', number_format((float) $sale->wallet_amount, 2, '.', ''));
        $this->assertSame('10.00', app(LedgerService::class)->availableBalance($wallet['wallet_id']));
        $this->assertEqualsWithDelta(118.0, (float) $sale->total, 0.001);

        $unpaidProduct = $this->stockProduct('WALLET-UNPAID');
        $unpaid = $this->sales->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Split Wallet', 'phone' => $phone, 'email' => 'split.wallet@example.test'],
            lines: [[
                'product_id' => $unpaidProduct->id,
                'qty' => 1,
                'serials' => ['SN-WALLET-UNPAID'],
            ]],
            paymentMethod: '',
            actor: $this->seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
            paymentReceived: false,
            walletAmount: 10,
        );

        $this->assertTrue(PosSalePaymentState::isPaymentPending($unpaid));
        $this->assertSame('10.00', number_format((float) $unpaid->wallet_amount, 2, '.', ''));
        $this->assertSame('0.00', app(LedgerService::class)->availableBalance($wallet['wallet_id']));
    }

    public function test_wallet_amount_cannot_exceed_live_balance_or_cart_and_retry_is_idempotent(): void
    {
        $phone = '9844455566';
        $wallet = $this->seedWallet($phone, 'retry.wallet@example.test', '30.00');
        $product = $this->stockProduct('WALLET-RETRY');

        try {
            $this->sales->completeSale(
                branch: $this->branch,
                customer: ['name' => 'Retry Wallet', 'phone' => $phone, 'email' => 'retry.wallet@example.test'],
                lines: [[
                    'product_id' => $product->id,
                    'qty' => 1,
                    'serials' => ['SN-WALLET-RETRY'],
                ]],
                paymentMethod: 'CASH',
                actor: $this->seller,
                statutory: ['place_of_supply_state' => 'Delhi'],
                walletAmount: 40,
            );
            $this->fail('Expected wallet amount above live balance to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('wallet_amount', $exception->errors());
        }

        $this->assertSame('30.00', app(LedgerService::class)->availableBalance($wallet['wallet_id']));
        $this->assertSame(0, InventorySale::query()->count());

        try {
            $this->sales->completeSale(
                branch: $this->branch,
                customer: ['name' => 'Retry Wallet', 'phone' => $phone, 'email' => 'retry.wallet@example.test'],
                lines: [[
                    'product_id' => $product->id,
                    'qty' => 1,
                    'serials' => ['SN-WALLET-RETRY'],
                ]],
                paymentMethod: CounterController::POS_PAYMENT_METHOD_RADIUM_MONEY,
                actor: $this->seller,
                statutory: ['place_of_supply_state' => 'Delhi'],
                walletAmount: 200,
            );
            $this->fail('Expected wallet amount above cart total to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('wallet_amount', $exception->errors());
        }

        $payload = [
            'branch' => $this->branch,
            'customer' => ['name' => 'Retry Wallet', 'phone' => $phone, 'email' => 'retry.wallet@example.test'],
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-WALLET-RETRY'],
            ]],
            'paymentMethod' => 'HDFC D',
            'actor' => $this->seller,
            'statutory' => ['place_of_supply_state' => 'Delhi'],
            'idempotencyKey' => 'wallet-retry-1',
            'walletAmount' => 20,
        ];

        $first = $this->sales->completeSale(...$payload);
        $second = $this->sales->completeSale(...$payload);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, InventorySale::query()->count());
        $this->assertSame('10.00', app(LedgerService::class)->availableBalance($wallet['wallet_id']));
        $this->assertSame(1, CentralWalletLedgerEntry::query()
            ->where('business_reference', $first->sale_no)
            ->where('entry_type', LedgerEntryType::Debit)
            ->count());
    }

    public function test_zero_wallet_sale_does_not_debit_radium_money(): void
    {
        $phone = '9855566677';
        $wallet = $this->seedWallet($phone, 'zero.wallet@example.test', '75.00');
        $product = $this->stockProduct('WALLET-ZERO');

        $sale = $this->sales->completeSale(
            branch: $this->branch,
            customer: ['name' => 'Zero Wallet', 'phone' => $phone, 'email' => 'zero.wallet@example.test'],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-WALLET-ZERO'],
            ]],
            paymentMethod: 'CASH',
            actor: $this->seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
        );

        $this->assertTrue($sale->wallet_amount === null || (float) $sale->wallet_amount === 0.0);
        $this->assertSame('75.00', app(LedgerService::class)->availableBalance($wallet['wallet_id']));
        $this->assertSame(0, CentralWalletLedgerEntry::query()
            ->where('entry_type', LedgerEntryType::Debit)
            ->count());
    }

    /**
     * @return array{wallet_id: string, customer_id: string}
     */
    private function seedWallet(string $phone, string $email, string $amount): array
    {
        $walletId = Cwid::generate()->value;
        $customerId = (string) Str::uuid();

        CentralWallet::query()->create([
            'id' => $walletId,
            'status' => 'active',
        ]);
        CentralCustomer::query()->create([
            'id' => $customerId,
            'central_wallet_id' => $walletId,
            'status' => 'active',
        ]);

        $hasher = app(CustomerIdentitySubjectHasher::class);
        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => $customerId,
            'credential_type' => CustomerIdentityCredentialType::VerifiedMobile,
            'provider' => 'desk_mobile',
            'subject_hash' => $hasher->hashVerifiedMobileE164('+91'.$phone),
            'verified_at' => now(),
        ]);
        CentralCustomerIdentityCredential::query()->create([
            'desk_customer_id' => $customerId,
            'credential_type' => CustomerIdentityCredentialType::VerifiedEmail,
            'provider' => 'desk_email',
            'subject_hash' => $hasher->hashVerifiedEmail($email),
            'verified_at' => now(),
        ]);

        app(LedgerService::class)->appendEntry(
            centralWalletId: $walletId,
            entryType: LedgerEntryType::Credit,
            amount: $amount,
            sourceSystem: 'radiumbox.com',
            correlationId: (string) Str::uuid(),
            businessReference: 'PRIOR-'.strtoupper(Str::random(8)),
        );

        return [
            'wallet_id' => $walletId,
            'customer_id' => $customerId,
        ];
    }

    private function stockProduct(string $marker): InventoryProduct
    {
        $product = InventoryProduct::query()->create([
            'sku' => 'MFS110-'.$marker,
            'name' => 'Mantra MFS110 '.$marker,
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInSerialized($product, $this->branch, ['SN-'.$marker], $this->seller);

        return $product;
    }
}
