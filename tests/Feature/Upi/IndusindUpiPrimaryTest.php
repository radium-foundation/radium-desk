<?php

namespace Tests\Feature\Upi;

use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Services\Pos\PosUpiIntentService;
use App\Services\Upi\UpiPaymentRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndusindUpiPrimaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_setup_command_creates_indusind_primary_and_keeps_hdfc_secondary(): void
    {
        $hdfc = FinanceBankAccount::query()->create([
            'bank_name' => 'HDFC Bank',
            'account_name' => 'Phil Technologies',
            'last_four' => '4343',
            'is_active' => true,
        ]);
        FinanceBankAccountUpiProfile::query()->create([
            'finance_bank_account_id' => $hdfc->id,
            'vpa' => '8434384343@upi',
            'payee_name' => 'Phil Technologies',
            'is_enabled' => true,
        ]);

        $this->artisan('desk:setup-indusind-upi-primary')->assertSuccessful();
        $this->artisan('desk:setup-indusind-upi-primary')->assertSuccessful();

        $this->assertSame(1, FinanceBankAccount::query()->where('bank_name', 'IndusInd Bank')->count());
        $this->assertSame(1, FinanceBankAccountUpiProfile::query()->where('vpa', 'radium@upi')->count());

        $pos = app(PosUpiIntentService::class)->enabledReceivingAccounts();
        $this->assertSame('radium@upi', $pos->first()?->upiProfile?->vpa);
        $this->assertSame('IndusInd Bank', $pos->first()?->bank_name);
        $this->assertSame('HDFC Bank', $pos->get(1)?->bank_name);
        $this->assertSame('8434384343@upi', $pos->get(1)?->upiProfile?->vpa);

        $qr = app(UpiPaymentRequestService::class)->enabledReceivingAccounts();
        $this->assertSame('radium@upi', $qr->first()?->upiProfile?->vpa);
        $this->assertSame($pos->first()?->id, app(UpiPaymentRequestService::class)->defaultReceivingAccount()?->id);
    }
}
