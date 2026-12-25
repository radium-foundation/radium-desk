<?php

namespace App\Console\Commands;

use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use Illuminate\Console\Command;

class SetupIndusindUpiPrimaryCommand extends Command
{
    protected $signature = 'desk:setup-indusind-upi-primary {--dry-run : Print actions without writing}';

    protected $description = 'Ensure IndusInd radium@upi is the primary POS receiving account and HDFC remains secondary';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $indus = FinanceBankAccount::query()
            ->where('bank_name', 'like', '%IndusInd%')
            ->orderBy('id')
            ->first();

        if ($indus === null) {
            $this->line('Finance bank account: will create IndusInd Bank / Phil Technologies (P) Limited');
            if (! $dryRun) {
                $indus = FinanceBankAccount::query()->create([
                    'bank_name' => 'IndusInd Bank',
                    'account_name' => 'Phil Technologies (P) Limited',
                    'last_four' => '0000',
                    'is_active' => true,
                ]);
            }
        } else {
            $this->line('Finance bank account: reusing IndusInd #'.$indus->id);
            if (! $dryRun && ! $indus->is_active) {
                $indus->update(['is_active' => true]);
            }
        }

        if ($indus !== null || $dryRun) {
            $profile = $indus !== null
                ? FinanceBankAccountUpiProfile::query()->where('finance_bank_account_id', $indus->id)->first()
                : null;

            $payee = 'Phil Technologies (P) Limited';
            if ($profile === null) {
                $this->line('UPI profile: will create radium@upi ('.$payee.')');
                if (! $dryRun && $indus !== null) {
                    FinanceBankAccountUpiProfile::query()->create([
                        'finance_bank_account_id' => $indus->id,
                        'vpa' => 'radium@upi',
                        'payee_name' => $payee,
                        'is_enabled' => true,
                    ]);
                }
            } else {
                $this->line('UPI profile: reusing #'.$profile->id);
                if (! $dryRun) {
                    $existingPayee = trim((string) $profile->payee_name);
                    $profile->update([
                        'vpa' => 'radium@upi',
                        'payee_name' => $existingPayee !== '' ? $existingPayee : $payee,
                        'is_enabled' => true,
                    ]);
                }
            }
        }

        $hdfc = FinanceBankAccount::query()
            ->where('bank_name', 'like', '%HDFC%')
            ->orderBy('id')
            ->first();

        if ($hdfc === null) {
            $this->warn('HDFC receiving account was not found; secondary UPI was not changed.');
        } else {
            $this->line('HDFC bank account: reusing #'.$hdfc->id);
            if (! $dryRun && ! $hdfc->is_active) {
                $hdfc->update(['is_active' => true]);
            }

            $hdfcProfile = FinanceBankAccountUpiProfile::query()
                ->where('finance_bank_account_id', $hdfc->id)
                ->first();
            if ($hdfcProfile !== null && ! $dryRun && ! $hdfcProfile->is_enabled) {
                $hdfcProfile->update(['is_enabled' => true]);
            }
        }

        if ($dryRun) {
            $this->warn('Dry run only; no database changes were made.');
        }

        return self::SUCCESS;
    }
}
