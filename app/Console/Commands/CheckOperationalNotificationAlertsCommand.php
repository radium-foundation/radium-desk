<?php

namespace App\Console\Commands;

use App\Notifications\AcplLowBalanceNotification;
use App\Notifications\LowStockAlertNotification;
use App\Notifications\ShiprocketLowBalanceNotification;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAdapterConfiguration;
use App\Services\Shipping\ShiprocketWalletBalanceReadService;
use App\Support\Notifications\InAppOperationalAlertDeduper;
use App\Support\Notifications\OperationalLowStockSnapshot;
use App\Support\Notifications\OperationalNotificationRecipients;
use Illuminate\Console\Command;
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
        InAppOperationalAlertDeduper $deduper,
    ): int {
        $this->checkShiprocketBalance($shiprocketBalances, $recipients, $deduper);
        $this->checkAcplBalance($startekAdapter, $startekConfiguration, $recipients, $deduper);
        $this->checkLowStock($lowStockSnapshot, $recipients, $deduper);

        return self::SUCCESS;
    }

    private function checkShiprocketBalance(
        ShiprocketWalletBalanceReadService $shiprocketBalances,
        OperationalNotificationRecipients $recipients,
        InAppOperationalAlertDeduper $deduper,
    ): void {
        try {
            $balance = $shiprocketBalances->numericBalanceForOperationalAlerts();
            if ($balance === null) {
                return;
            }
            $adminThreshold = (float) config('notifications.shiprocket_admin_threshold', 1000);
            $superThreshold = (float) config('notifications.shiprocket_superadmin_threshold', 500);

            if ($balance < $adminThreshold) {
                $notificationClass = ShiprocketLowBalanceNotification::class;
                $dedupeKey = 'shiprocket:admin:'.(int) $adminThreshold;

                foreach ($recipients->activeAdminsExcludingLeaveApprover() as $admin) {
                    if (! $deduper->shouldSend($admin, $notificationClass, $dedupeKey)) {
                        continue;
                    }

                    $admin->notify(new ShiprocketLowBalanceNotification($balance, $adminThreshold, $dedupeKey));
                }
            }

            if ($balance < $superThreshold) {
                $notificationClass = ShiprocketLowBalanceNotification::class;
                $dedupeKey = 'shiprocket:superadmin:'.(int) $superThreshold;

                foreach ($recipients->activeSuperAdmins() as $superAdmin) {
                    if (! $deduper->shouldSend($superAdmin, $notificationClass, $dedupeKey)) {
                        continue;
                    }

                    $superAdmin->notify(new ShiprocketLowBalanceNotification($balance, $superThreshold, $dedupeKey));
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
        InAppOperationalAlertDeduper $deduper,
    ): void {
        if (! $startekConfiguration->isEnabled() || ! $startekConfiguration->isConfigured()) {
            return;
        }

        try {
            $summary = $startekAdapter->getWalletSummary();
            $balance = $summary->availableCredit;
            $shipraThreshold = (float) config('notifications.acpl_shipra_threshold', 10000);
            $superThreshold = (float) config('notifications.acpl_superadmin_threshold', 5000);

            if ($balance < $shipraThreshold) {
                $notificationClass = AcplLowBalanceNotification::class;
                $dedupeKey = 'acpl:shipra:'.(int) $shipraThreshold;

                foreach ($recipients->leaveApprover() as $shipra) {
                    if (! $deduper->shouldSend($shipra, $notificationClass, $dedupeKey)) {
                        continue;
                    }

                    $shipra->notify(new AcplLowBalanceNotification($balance, $shipraThreshold, $dedupeKey));
                }
            }

            if ($balance < $superThreshold) {
                $notificationClass = AcplLowBalanceNotification::class;
                $dedupeKey = 'acpl:superadmin:'.(int) $superThreshold;

                foreach ($recipients->activeSuperAdmins() as $superAdmin) {
                    if (! $deduper->shouldSend($superAdmin, $notificationClass, $dedupeKey)) {
                        continue;
                    }

                    $superAdmin->notify(new AcplLowBalanceNotification($balance, $superThreshold, $dedupeKey));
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
        InAppOperationalAlertDeduper $deduper,
    ): void {
        try {
            $threshold = (int) config('notifications.low_stock_threshold', 5);
            $items = $lowStockSnapshot->itemsAtOrBelowThreshold($threshold);

            if ($items->isEmpty()) {
                return;
            }

            $notificationClass = LowStockAlertNotification::class;

            foreach ($items as $item) {
                $dedupeKey = 'low-stock:'.(string) $item['sku'];

                foreach ($recipients->activeAdminsExcludingLeaveApprover() as $admin) {
                    if (! $deduper->shouldSend($admin, $notificationClass, $dedupeKey)) {
                        continue;
                    }

                    $admin->notify(new LowStockAlertNotification([$item], $threshold, $dedupeKey));
                }
            }
        } catch (Throwable $exception) {
            Log::warning('operational_alerts.low_stock_failed', [
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
