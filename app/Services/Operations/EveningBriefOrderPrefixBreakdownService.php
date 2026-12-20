<?php

namespace App\Services\Operations;

use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Daily order counts by business order_id prefix for the 8 PM Evening Brief.
 */
final class EveningBriefOrderPrefixBreakdownService
{
    /** @var list<string> */
    public const BUCKETS = ['RBP', 'RB', 'RDP', 'RDS', 'RN', 'RNP'];

    public function __construct(
        private readonly AwOrderDailyCountService $awOrderDailyCountService,
    ) {}

    /**
     * @return array{
     *     to: int,
     *     rbp: int,
     *     rb: int,
     *     rdp: int,
     *     rds: int,
     *     rn: int,
     *     rnp: int,
     *     other: int,
     * }
     */
    public function breakdownForReportDate(Carbon $reportDateIst): array
    {
        [$start, $end] = $this->awOrderDailyCountService->halfOpenBoundsForReportDate($reportDateIst);

        $counts = [
            'to' => 0,
            'rbp' => 0,
            'rb' => 0,
            'rdp' => 0,
            'rds' => 0,
            'rn' => 0,
            'rnp' => 0,
            'other' => 0,
        ];

        Order::query()
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $end->format('Y-m-d H:i:s'))
            ->select(['id', 'order_id'])
            ->orderBy('id')
            ->chunkById(500, function ($orders) use (&$counts): void {
                foreach ($orders as $order) {
                    $counts['to']++;
                    $bucket = self::classifyPrefix((string) $order->order_id);
                    $key = strtolower($bucket);
                    if ($key === 'other') {
                        $counts['other']++;
                    } else {
                        $counts[$key]++;
                    }
                }
            });

        return $counts;
    }

    public static function classifyPrefix(?string $orderId): string
    {
        $normalized = strtoupper(trim((string) $orderId));

        if ($normalized === '') {
            return 'OTHER';
        }

        foreach (['RBP', 'RNP', 'RDP', 'RDS', 'RB', 'RN'] as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                return $prefix;
            }
        }

        return 'OTHER';
    }
}