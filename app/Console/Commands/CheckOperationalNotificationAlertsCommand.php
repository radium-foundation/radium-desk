<?php

namespace App\Console\Commands;

use App\Notifications\AcplLowBalanceNotification;
use App\Notifications\LowStockAlertNotification;
use App\Notifications\ShiprocketLowBalanceNotification;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAdapterConfiguration;
use App\Services\Shipping\ShiprocketWalletBalanceReadService;
use App\Support\Notifications\OperationalLowStockSnapshot;
use App\Support\Notifications\OperationalNotificationRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckOperationalNotificationAlertsCommand extends Command
{
    protected $signature = 'desk:check-operational-alerts';

    protected $description = 'Evaluate operational wallet/stock thresholds and send deduplicated in-app alerts';

    public function handle(
        ShiprocketWalletBalanceReadService $shiprocketBalances,
        StartekAcplAdapterService $startekAdapter,
        StartekAdapterConfiguration $startekConfiguration,
        OperationalNotificationRecipients $recipients,
        OperationalLowStockSnapshot $lowStockSnapshot,
    ): int {
        $this->checkShiprocketBalance($shiprocketBalances, $recipients);
        $this->checkAcplBalance($startekAdapter, $startekConfiguration, $recipients);
        $this->checkLowStock($lowStockSnapshot, $recipients);

        return self::SUCCESS;
    }

    private function checkShiprocketBalance(
        ShiprocketWalletBalanceReadService $shiprocketBalances,
        OperationalNotificationRecipients $recipients,
    ): void {
        try {
            $balance = $shiprocketBalances->numericBalanceForOperationalAlerts();
            if ($balance === null) {
                return;
            }
            $adminThreshold = (float) config('notifications.shiprocket_admin_threshold', 1000);
            $superThreshold = (float) config('notifications.shiprocket_superadmin_threshold', 500);
            $dateKey = $this->istDateKey();

            if ($balance < $adminThreshold) {
                $cacheKey = 'notif:alert:shiprocket:admin:'.$dateKey;
                if (Cache::add($cacheKey, 1, $this->cacheUntilEndOfIstDay())) {
                    foreach ($recipients->activeAdminsExcludingLeaveApprover() as $admin) {
                        $admin->notify(new ShiprocketLowBalanceNotification($balance, $adminThreshold));
                    }
                }
            }

            if ($balance < $superThreshold) {
                $cacheKey = 'notif:alert:shiprocket:superadmin:'.$dateKey;
                if (Cache::add($cacheKey, 1, $this->cacheUntilEndOfIstDay())) {
                    foreach ($recipients->activeSuperAdmins() as $superAdmin) {
                        $superAdmin->notify(new ShiprocketLowBalanceNotification($balance, $superThreshold));
                    }
                }
            }
        } catch (Throwable $exception) {
            Log::warning('operational_alerts.shiprocket_failed', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function checkAcplBalance(
        StartekAcplAdapterService $startekAdapter,
        StartekAdapterConfiguration $startekConfiguration,
        OperationalNotificationRecipients $recipients,
    ): void {
        if (! $startekConfiguration->isEnabled() || ! $startekConfiguration->isConfigured()) {
            return;
        }

        try {
            $summary = $startekAdapter->getWalletSummary();
            $balance = $summary->availableCredit;
            $shipraThreshold = (float) config('notifications.acpl_shipra_threshold', 10000);
            $superThreshold = (float) config('notifications.acpl_superadmin_threshold', 5000);
            $dateKey = $this->istDateKey();

            if ($balance < $shipraThreshold) {
                $cacheKey = 'notif:alert:acpl:shipra:'.$dateKey;
                if (Cache::add($cacheKey, 1, $this->cacheUntilEndOfIstDay())) {
                    foreach ($recipients->leaveApprover() as $shipra) {
                        $shipra->notify(new AcplLowBalanceNotification($balance, $shipraThreshold));
                    }
                }
            }

            if ($balance < $superThreshold) {
                $cacheKey = 'notif:alert:acpl:superadmin:'.$dateKey;
                if (Cache::add($cacheKey, 1, $this->cacheUntilEndOfIstDay())) {
                    foreach ($recipients->activeSuperAdmins() as $superAdmin) {
                        $superAdmin->notify(new AcplLowBalanceNotification($balance, $superThreshold));
                    }
                }
            }
        } catch (Throwable $exception) {
            Log::warning('operational_alerts.acpl_failed', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function checkLowStock(
        OperationalLowStockSnapshot $lowStockSnapshot,
        OperationalNotificationRecipients $recipients,
    ): void {
        try {
            $threshold = (int) config('notifications.low_stock_threshold', 5);
            $items = $lowStockSnapshot->itemsAtOrBelowThreshold($threshold);

            if ($items->isEmpty()) {
                return;
            }

            $cacheKey = 'notif:alert:low-stock:admin:'.$this->istDateKey();
            if (! Cache::add($cacheKey, 1, $this->cacheUntilEndOfIstDay())) {
                return;
            }

            $payload = $items->all();
            foreach ($recipients->activeAdminsExcludingLeaveApprover() as $admin) {
                $admin->notify(new LowStockAlertNotification($payload, $threshold));
            }
        } catch (Throwable $exception) {
            Log::warning('operational_alerts.low_stock_failed', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function istDateKey(): string
    {
        return now('Asia/Kolkata')->toDateString();
    }

    private function cacheUntilEndOfIstDay(): Carbon
    {
        return now('Asia/Kolkata')->endOfDay();
    }
}