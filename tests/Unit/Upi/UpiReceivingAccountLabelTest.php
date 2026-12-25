<?php

namespace Tests\Unit\Upi;

use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Services\Upi\UpiPaymentRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpiReceivingAccountLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_receiving_account_labels_use_vpa_and_primary_badge_without_masked_digits(): void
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

        $labels = collect(app(UpiPaymentRequestService::class)->receivingAccountsPayload())->pluck('label')->all();

        $this->assertSame([
            'IndusInd Bank · radium@upi (Primary)',
            'HDFC Bank · 8434384343@upi',
        ], $labels);

        $this->assertStringNotContainsString('0000', $labels[0]);
        $this->assertStringNotContainsString('••••', implode("\n", $labels));
    }

    public function test_receiving_account_label_falls_back_to_payee_name_when_vpa_blank(): void
    {
        $account = FinanceBankAccount::query()->create([
            'bank_name' => 'Test Bank',
            'account_name' => 'Fallback Payee',
            'last_four' => '9999',
            'is_active' => true,
        ]);
        FinanceBankAccountUpiProfile::query()->create([
            'finance_bank_account_id' => $account->id,
            'vpa' => '',
            'payee_name' => 'Profile Payee',
            'is_enabled' => true,
        ]);

        $label = app(UpiPaymentRequestService::class)->receivingAccountsPayload()[0]['label'];

        $this->assertSame('Test Bank · Profile Payee (Primary)', $label);
    }
}