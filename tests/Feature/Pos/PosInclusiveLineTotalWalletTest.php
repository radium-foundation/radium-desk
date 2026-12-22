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
use App\Http\Controllers\Pos\CounterController;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySaleLine;
use App\Models\InventoryUserBranch;
use App\Models\User;
use App\Services\Inventory\InventoryStockService;
use App\Services\Inventory\PosSaleService;
use App\Support\Inventory\PosRetailInclusiveLineGst;
use Database\Seeders\FinanceMasterDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosInclusiveLineTotalWalletTest extends TestCase
{
    use RefreshDatabase;

    private PosSaleService $sales;

    private User $seller;

    private InventoryBranch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FinanceMasterDataSeeder::class);
        $this->configureLocationSellerIdentity();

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

    public function test_inclusive_599_line_wallet_settlement_has_no_paisa_drift(): void
    {
        $phone = '9898989898';
        $this->seedWallet($phone, 'inclusive599@example.test', '700.00');

        $product = InventoryProduct::query()->create([
            'sku' => 'INCL-599',
            'name' => 'GST inclusive test SKU',
            'hsn_code' => '84716050',
            'gst_percentage' => 18,
            'unit_price' => 100,
            'is_serialized' => true,
            'is_active' => true,
        ]);
        app(InventoryStockService::class)->stockInSerialized($product, $this->branch, ['SN-INCL-599'], $this->seller);

        $back = PosRetailInclusiveLineGst::unitPriceFromInclusiveLine(599.0, 1, 0.0, 18.0);

        $sale = $this->sales->completeSale(
            branch: $this->branch,
            customer: [
                'name' => 'Inclusive Buyer',
                'phone' => $phone,
                'email' => 'inclusive599@example.test',
                'billing_city' => 'Delhi',
                'billing_state' => 'Delhi',
                'billing_pincode' => '110019',
                'billing_address' => 'Test address',
            ],
            lines: [[
                'product_id' => $product->id,
                'qty' => 1,
                'serials' => ['SN-INCL-599'],
                'unit_price' => $back['unit_price'],
            ]],
            paymentMethod: CounterController::POS_PAYMENT_METHOD_RADIUM_MONEY,
            actor: $this->seller,
            statutory: ['place_of_supply_state' => 'Delhi'],
            walletAmount: 599.0,
        );

        $line = InventorySaleLine::query()->where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame(507.63, (float) $line->unit_price);
        $this->assertSame(91.37, (float) $line->tax);
        $this->assertSame(599.0, (float) $line->line_total);
        $this->assertSame(599.0, (float) $sale->total);
        $this->assertSame('599.00', number_format((float) $sale->wallet_amount, 2, '.', ''));
    }

  /** @return array{wallet_id: string} */
    private function seedWallet(string $phone, string $email, string $amount): array
    {
        $walletId = Cwid::generate()->value;
        $customerId = (string) Str::uuid();

        CentralWallet::query()->create(['id' => $walletId, 'status' => 'active']);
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

        return ['wallet_id' => $walletId];
    }
}