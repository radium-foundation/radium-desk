<?php

namespace App\Console\Commands;

use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Services\HardwareFulfilment\HardwareSupportOrderIdentitySyncService;
use App\Services\ServiceCaseAutomationMonitorService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

#[Signature('desk:hardware-sync-support-orders
    {--dry-run : Preview repairs without writing}
    {--apply : Persist support-order serial and product backfills}
    {--order= : Repair a single business order id (e.g. RBP3007)}
    {--all-open : Repair all operationally open hardware service cases that need it}')]
#[Description('Backfill support-order serials and product identity from hardware fulfilment (post-RTO replacement + commerce lines)')]
class SyncHardwareSupportOrdersCommand extends Command
{
    public function handle(
        HardwareSupportOrderIdentitySyncService $identitySync,
        ServiceCaseAutomationMonitorService $automationMonitor,
    ): int {
        $orderFilter = trim((string) $this->option('order'));
        $allOpen = (bool) $this->option('all-open');
        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');

        if ($orderFilter === '' && ! $allOpen) {
            $this->error('Specify --order=RBP3007 or --all-open.');

            return self::FAILURE;
        }

        if ($apply) {
            $this->warn('Apply mode — support orders will be updated where repair is needed.');
        } else {
            $this->info('Dry run — no changes will be written. Pass --apply to persist repairs.');
        }

        $orders = $this->resolveOrders($orderFilter, $allOpen);
        if ($orders->isEmpty()) {
            $this->info('No matching hardware orders found.');

            return self::SUCCESS;
        }

        $actor = $automationMonitor->resolveAutomationActor();
        $rows = [];
        $serialUpdates = 0;
        $productUpdates = 0;
        $matched = 0;

        foreach ($orders as $order) {
            if (! $identitySync->needsRepair($order)) {
                continue;
            }

            $matched++;
            $result = $identitySync->repairSupportOrder($order, $actor, persist: $apply);

            if ($result['serial_changed']) {
                $serialUpdates++;
            }
            if ($result['product_changed']) {
                $productUpdates++;
            }

            $rows[] = [
                $result['order_id'],
                $result['fulfilment_id'] ?? '—',
                $result['serial_changed'] ? ($apply ? 'Updated' : 'Would update') : '—',
                $result['product_changed'] ? ($apply ? 'Backfilled' : 'Would backfill') : '—',
                $result['skip_reason'] ?? '—',
            ];
        }

        if ($rows === []) {
            $this->info('No open hardware cases required repair.');
        } else {
            $this->table(
                ['Order', 'HF id', 'Serial', 'Product', 'Note'],
                $rows,
            );
        }

        $this->line('Orders scanned: '.$orders->count());
        $this->line('Needing repair: '.$matched);
        $this->line(($apply ? 'Serial updates: ' : 'Serial updates (would): ').$serialUpdates);
        $this->line(($apply ? 'Product backfills: ' : 'Product backfills (would): ').$productUpdates);

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Order>
     */
    private function resolveOrders(string $orderFilter, bool $allOpen)
    {
        if ($orderFilter !== '') {
            $order = Order::query()->where('order_id', $orderFilter)->first();
            if ($order === null || ! Order::isHardwareOrderId((string) $order->order_id)) {
                return collect();
            }

            return collect([$order]);
        }

        $orderIds = Incident::query()
            ->whereIn('status', array_map(
                static fn (IncidentStatus $status): string => $status->value,
                IncidentStatus::operationallyActive(),
            ))
            ->where(function ($query): void {
                $query->whereNotNull('order_record_id')
                    ->orWhereNotNull('order_id');
            })
            ->get(['order_id', 'order_record_id'])
            ->flatMap(static function (Incident $incident): array {
                $ids = [];
                if ($incident->order_record_id !== null) {
                    $ids[] = (int) $incident->order_record_id;
                }
                if ($incident->order_id !== null) {
                    $ids[] = (int) $incident->order_id;
                }

                return $ids;
            })
            ->unique()
            ->values();

        if ($orderIds->isEmpty()) {
            return collect();
        }

        return Order::query()
            ->whereIn('id', $orderIds->all())
            ->get()
            ->filter(static fn (Order $order): bool => Order::isHardwareOrderId((string) $order->order_id))
            ->values();
    }
}
