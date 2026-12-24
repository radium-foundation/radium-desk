<?php

namespace App\Console\Commands;

use App\Models\FinanceBankAccount;
use App\Models\FinanceBankAccountUpiProfile;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;

class SetupHdfcUpiCommand extends Command
{
    protected $signature = 'desk:setup-hdfc-upi {--dry-run : Print actions without writing}';

    protected $description = 'Ensure HDFC Phil Technologies UPI profile exists and assign pos.payments.verify to Shipra';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $account = FinanceBankAccount::query()
            ->where('bank_name', 'HDFC Bank')
            ->where('account_name', 'Phil Technologies')
            ->where('last_four', '4343')
            ->first();

        if ($account === null) {
            $this->line('Finance bank account: will create HDFC Bank / Phil Technologies / 4343');
            if (! $dryRun) {
                $account = FinanceBankAccount::query()->create([
                    'bank_name' => 'HDFC Bank',
                    'account_name' => 'Phil Technologies',
                    'last_four' => '4343',
                    'is_active' => true,
                ]);
            }
        } else {
            $this->line('Finance bank account: reusing #'.$account->id);
            if (! $dryRun && ! $account->is_active) {
                $account->update(['is_active' => true]);
            }
        }

        if ($account !== null || $dryRun) {
            $profile = $account !== null
                ? FinanceBankAccountUpiProfile::query()->where('finance_bank_account_id', $account->id)->first()
                : null;

            if ($profile === null) {
                $this->line('UPI profile: will create 8434384343@upi (Phil Technologies)');
                if (! $dryRun && $account !== null) {
                    FinanceBankAccountUpiProfile::query()->create([
                        'finance_bank_account_id' => $account->id,
                        'vpa' => '8434384343@upi',
                        'payee_name' => 'Phil Technologies',
                        'is_enabled' => true,
                    ]);
                }
            } else {
                $this->line('UPI profile: reusing #'.$profile->id);
                if (! $dryRun) {
                    $profile->update([
                        'vpa' => '8434384343@upi',
                        'payee_name' => 'Phil Technologies',
                        'is_enabled' => true,
                    ]);
                }
            }
        }

        $shipra = User::query()
            ->where(function ($query) {
                $query->where('email', 'shipra@radiumbox.com')
                    ->orWhere('name', 'Shipra');
            })
            ->orderBy('id')
            ->first();

        if ($shipra === null) {
            $this->warn('Shipra user not found; skipping pos.payments.verify assignment.');

            return self::FAILURE;
        }

        $permission = Permission::findByName(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY, 'web');
        $this->line('Shipra: #'.$shipra->id.' '.$shipra->email);

        if (! $dryRun) {
            $shipra->givePermissionTo($permission);
        } else {
            $this->line('Would assign '.RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY.' to Shipra');
        }

        $holders = User::query()
            ->permission(RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY)
            ->orderBy('id')
            ->get(['id', 'name', 'email']);

        $this->newLine();
        $this->info('Users with pos.payments.verify:');
        foreach ($holders as $user) {
            $this->line(sprintf('- #%d %s <%s>', $user->id, $user->name, $user->email));
        }

        if ($dryRun) {
            $this->warn('Dry run only; no database changes were made.');
        }

        return self::SUCCESS;
    }
}
