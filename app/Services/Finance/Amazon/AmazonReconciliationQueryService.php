<?php

namespace App\Services\Finance\Amazon;

use App\Models\AmazonSettlementLine;
use App\Models\AmazonSettlementReport;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class AmazonReconciliationQueryService
{
    /**
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     status: string,
     *     q: string,
     *     tab: string
     * }
     */
    public function filtersFromRequest(Request $request): array
    {
        $days = max(1, (int) config('amazon_sp_api.default_sync_days', 90));
        $dateFrom = (string) $request->query('date_from', now()->subDays($days)->toDateString());
        $dateTo = (string) $request->query('date_to', now()->toDateString());
        $status = (string) $request->query('status', 'all');
        if (! in_array($status, ['all', 'unmatched', 'matched'], true)) {
            $status = 'all';
        }
        $tab = (string) $request->query('tab', 'settlements');
        if (! in_array($tab, ['settlements', 'leaks'], true)) {
            $tab = 'settlements';
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'status' => $status,
            'q' => trim((string) $request->query('q', '')),
            'tab' => $tab,
        ];
    }

    /**
     * @param  array{date_from: string, date_to: string, status: string, q: string, tab: string}  $filters
     * @return array<string, float|int>
     */
    public function kpis(array $filters): array
    {
        $query = $this->reportQuery($filters);
        $aggregates = $query
            ->selectRaw('COALESCE(SUM(gross_sales), 0) as gross_sales')
            ->selectRaw('COALESCE(SUM(amazon_fees), 0) as amazon_fees')
            ->selectRaw('COALESCE(SUM(refunds_amount), 0) as refunds_amount')
            ->selectRaw('COALESCE(SUM(ads_amount), 0) as ads_amount')
            ->selectRaw('COALESCE(SUM(tcs_tds_amount), 0) as tcs_tds_amount')
            ->selectRaw('COALESCE(SUM(reimbursements_amount), 0) as reimbursements_amount')
            ->selectRaw('COALESCE(SUM(total_amount), 0) as net_payout')
            ->selectRaw('SUM(CASE WHEN bank_reconciled_at IS NULL THEN 1 ELSE 0 END) as unmatched_settlements')
            ->first();

        return [
            'gross_sales' => (float) ($aggregates->gross_sales ?? 0),
            'amazon_fees' => (float) ($aggregates->amazon_fees ?? 0),
            'refunds_amount' => (float) ($aggregates->refunds_amount ?? 0),
            'ads_amount' => (float) ($aggregates->ads_amount ?? 0),
            'tcs_tds_amount' => (float) ($aggregates->tcs_tds_amount ?? 0),
            'reimbursements_amount' => (float) ($aggregates->reimbursements_amount ?? 0),
            'net_payout' => (float) ($aggregates->net_payout ?? 0),
            'unmatched_settlements' => (int) ($aggregates->unmatched_settlements ?? 0),
        ];
    }

    /**
     * @param  array{date_from: string, date_to: string, status: string, q: string, tab: string}  $filters
     */
    public function paginateReports(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->reportQuery($filters)
            ->orderByDesc('deposit_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{date_from: string, date_to: string, status: string, q: string, tab: string}  $filters
     * @return Collection<int, AmazonSettlementReport>
     */
    public function reportsForExport(array $filters): Collection
    {
        return $this->reportQuery($filters)
            ->orderByDesc('deposit_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return Collection<int, object>
     */
    public function leakFinder(?int $thresholdDays = null): Collection
    {
        $days = max(1, $thresholdDays ?? (int) config('amazon_sp_api.leak_threshold_days', 45));
        $cutoff = now()->subDays($days);

        $refunds = AmazonSettlementLine::query()
            ->selectRaw('order_id')
            ->selectRaw('MAX(sku) as sku')
            ->selectRaw('MIN(posted_at) as refund_at')
            ->selectRaw('SUM(amount) as refund_amount')
            ->where('category', 'refund')
            ->where('amount', '<', 0)
            ->whereNotNull('order_id')
            ->where('order_id', '!=', '')
            ->whereNotNull('posted_at')
            ->where('posted_at', '<=', $cutoff)
            ->groupBy('order_id')
            ->get();

        if ($refunds->isEmpty()) {
            return collect();
        }

        $reimbursed = AmazonSettlementLine::query()
            ->where('category', 'reimbursement')
            ->whereIn('order_id', $refunds->pluck('order_id')->all())
            ->whereNotNull('order_id')
            ->distinct()
            ->pluck('order_id')
            ->all();

        $reimbursedLookup = array_fill_keys($reimbursed, true);

        return $refunds
            ->reject(fn ($row) => isset($reimbursedLookup[$row->order_id]))
            ->map(function ($row) {
                $refundAt = $row->refund_at ? Carbon::parse($row->refund_at) : null;

                return (object) [
                    'order_id' => $row->order_id,
                    'sku' => $row->sku,
                    'refund_at' => $refundAt,
                    'age_days' => $refundAt instanceof CarbonInterface ? $refundAt->diffInDays(now()) : null,
                    'refund_amount' => (float) $row->refund_amount,
                ];
            })
            ->sortByDesc('age_days')
            ->values();
    }

    /**
     * @return array<string, float>
     */
    public function categoryBreakdown(AmazonSettlementReport $report): array
    {
        $rows = AmazonSettlementLine::query()
            ->where('amazon_settlement_report_id', $report->id)
            ->selectRaw('category, COALESCE(SUM(amount), 0) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $categories = ['sale', 'fee', 'refund', 'ad', 'tax_tcs_tds', 'reimbursement', 'other'];
        $breakdown = [];
        foreach ($categories as $category) {
            $breakdown[$category] = (float) ($rows[$category] ?? 0);
        }

        return $breakdown;
    }

    /**
     * @return Collection<int, object>
     */
    public function topSkus(AmazonSettlementReport $report, int $limit = 10): Collection
    {
        return AmazonSettlementLine::query()
            ->where('amazon_settlement_report_id', $report->id)
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->selectRaw('sku')
            ->selectRaw('COALESCE(SUM(CASE WHEN category = \'sale\' THEN amount ELSE 0 END), 0) as sales')
            ->selectRaw('COALESCE(SUM(amount), 0) as net')
            ->selectRaw('COUNT(*) as line_count')
            ->groupBy('sku')
            ->orderByDesc('sales')
            ->limit($limit)
            ->get();
    }

    public function paginateLines(AmazonSettlementReport $report, ?string $category, int $perPage = 50): LengthAwarePaginator
    {
        return AmazonSettlementLine::query()
            ->where('amazon_settlement_report_id', $report->id)
            ->when(
                is_string($category) && $category !== '' && $category !== 'all',
                fn (Builder $query) => $query->where('category', $category),
            )
            ->orderBy('posted_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{date_from: string, date_to: string, status: string, q: string, tab: string}  $filters
     */
    private function reportQuery(array $filters): Builder
    {
        $from = $filters['date_from'].' 00:00:00';
        $to = $filters['date_to'].' 23:59:59';

        return AmazonSettlementReport::query()
            ->where(function (Builder $query) use ($from, $to): void {
                $query->whereBetween('deposit_at', [$from, $to])
                    ->orWhere(function (Builder $inner) use ($from, $to): void {
                        $inner->whereNull('deposit_at')
                            ->whereBetween('settlement_end_at', [$from, $to]);
                    })
                    ->orWhere(function (Builder $inner) use ($from, $to): void {
                        $inner->whereNull('deposit_at')
                            ->whereNull('settlement_end_at')
                            ->whereBetween('created_at', [$from, $to]);
                    });
            })
            ->when($filters['status'] === 'unmatched', fn (Builder $query) => $query->whereNull('bank_reconciled_at'))
            ->when($filters['status'] === 'matched', fn (Builder $query) => $query->whereNotNull('bank_reconciled_at'))
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.$filters['q'].'%';
                $query->where(function (Builder $inner) use ($term): void {
                    $inner->where('settlement_id', 'like', $term)
                        ->orWhere('report_id', 'like', $term)
                        ->orWhere('bank_reference', 'like', $term)
                        ->orWhereHas('lines', function (Builder $lines) use ($term): void {
                            $lines->where('order_id', 'like', $term)
                                ->orWhere('sku', 'like', $term);
                        });
                });
            });
    }
}
