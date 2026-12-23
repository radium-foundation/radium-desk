<?php

namespace App\Console\Commands;

use App\Models\CommerceOrder;
use App\Models\Order;
use App\Services\Orders\RdsDeskCommerceSerialSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
#[Signature('desk:backfill-rds-missing-serials
    {--dry-run : Preview updates without writing}
    {--apply : Persist missing serial numbers onto orders}')]
#[Description('Backfill orders.serial_number for RDS* Desk orders when linked commerce metadata carries a serial')]
class BackfillRdsMissingSerialsCommand extends Command
{
    public function __construct(
        private readonly RdsDeskCommerceSerialSyncService $serialSync,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $apply = (bool) $this->option('apply');

        if ($dryRun === $apply) {
            $this->error('Specify exactly one of --dry-run or --apply.');

            return self::FAILURE;
        }

        $matchedCount = 0;
        $updatedCount = 0;
        $samples = [];

        Order::query()
            ->where('order_id', 'like', 'RDS%')
            ->where(function ($query): void {
                $query->whereNull('serial_number')->orWhere('serial_number', '');
            })
            ->orderBy('id')
            ->chunkById(200, function ($orders) use ($dryRun, &$matchedCount, &$updatedCount, &$samples): void {
                foreach ($orders as $order) {
                    $commerce = $this->linkedCommerceWithSerial($order);
                    if ($commerce === null) {
                        continue;
                    }

                    $serial = $this->serialSync->resolveSerialFromCommerce($commerce);
                    if ($serial === null) {
                        continue;
                    }

                    $matchedCount++;

                    if (count($samples) < 5) {
                        $samples[$order->order_id] = $serial;
                    }

                    if ($dryRun) {
                        continue;
                    }

                    if ($this->serialSync->syncForSupportOrder($order, 'desk_backfill_rds_missing_serials')) {
                        $updatedCount++;
                    }
                }
            });

        $summary = [
            'matched_count' => $matchedCount,
            'updated_count' => $dryRun ? 0 : $updatedCount,
            'dry_run' => $dryRun,
            'samples' => $samples,
        ];

        $this->line(json_encode($summary, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function linkedCommerceWithSerial(Order $order): ?CommerceOrder
    {
        return CommerceOrder::query()
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_id', $order->order_id)
                    ->orWhere('source_order_id', $order->order_id);
            })
            ->whereNotNull('metadata')
            ->orderByDesc('id')
            ->get()
            ->first(function (CommerceOrder $commerce): bool {
                return $this->serialSync->resolveSerialFromCommerce($commerce) !== null;
            });
    }
}