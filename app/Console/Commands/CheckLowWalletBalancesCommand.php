<?php

namespace App\Console\Commands;

use App\Services\Operations\WalletLowBalanceAlertService;
use Illuminate\Console\Command;

class CheckLowWalletBalancesCommand extends Command
{
    protected $signature = 'operations:check-low-wallet-balances';

    protected $description = 'Alert Shipra when the Startek ACPL or Shiprocket wallet is below its replenishment threshold.';

    public function handle(WalletLowBalanceAlertService $alerts): int
    {
        $result = $alerts->run();

        if (! $result['enabled']) {
            $this->info('Wallet low-balance alerts are disabled.');

            return self::SUCCESS;
        }

        foreach (['startek' => 'Startek ACPL', 'shiprocket' => 'Shiprocket'] as $key => $label) {
            $row = $result[$key];
            $line = $label.': '.$row['status'];
            if (is_string($row['detail']) && $row['detail'] !== '') {
                $line .= ' — '.$row['detail'];
            }
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
