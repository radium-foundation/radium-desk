<?php

namespace App\Services\Finance;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\PaymentAllocation;
use App\Models\StatutoryInvoice;
use App\Services\StatutoryInvoice\BuyerGstin;
use App\Support\Finance\OwnSellerPans;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CompanyReceivablesService
{
    public const STATUS_OPEN = 'open';

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_ALL = 'all';

    public const CHANNEL_ALL = 'all';

    public const PER_PAGE = 25;

    /**
     * @return array{
     *     filters: array{q: string, status: string, channel: string, include_internal: bool},
     *     summary: array{companies: int, open_invoices: int, billed: float, allocated: float, outstanding: float},
     *     companies: LengthAwarePaginator
     * }
     */
    public function page(Request $request): array
    {
        $filters = $this->filters($request);
        $invoices = $this->invoices($filters);
        $companies = $this->companies($invoices);
        $summary = $this->summary($companies, $invoices);

        $page = max(1, $request->integer('page', 1));
        $slice = $companies->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();

        return [
            'filters' => $filters,
            'summary' => $summary,
            'companies' => new Paginator(
                $slice,
                $companies->count(),
                self::PER_PAGE,
                $page,
                [
                    'path' => route('finance.receivables.index'),
                    'query' => $request->query(),
                ],
            ),
        ];
    }

    /**
     * @return array{q: string, status: string, channel: string, include_internal: bool}
     */
    public function filters(Request $request): array
    {
        $status = $request->string('status')->toString();
        $channel = $request->string('channel')->toString();

        return [
            'q' => $request->string('q')->trim()->toString(),
            'status' => in_array($status, [self::STATUS_OPEN, self::STATUS_UNPAID, self::STATUS_PARTIAL, self::STATUS_ALL], true)
                ? $status
                : self::STATUS_OPEN,
            'channel' => in_array($channel, [self::CHANNEL_ALL, StatutoryInvoiceChannel::DeskPos->value, StatutoryInvoiceChannel::DeskService->value], true)
                ? $channel
                : self::CHANNEL_ALL,
            'include_internal' => $request->boolean('include_internal'),
        ];
    }

    /**
     * @param  array{q: string, status: string, channel: string, include_internal: bool}  $filters
     * @return Collection<int, StatutoryInvoice>
     */
    private function invoices(array $filters): Collection
    {
        $allocated = PaymentAllocation::query()
            ->select('statutory_invoice_id')
            ->selectRaw('SUM(amount) as allocated_sum')
            ->groupBy('statutory_invoice_id');

        $allocatedSql = 'ROUND(COALESCE(alloc.allocated_sum, 0), 2)';
        $valueSql = 'ROUND(statutory_invoices.invoice_value, 2)';
        $outstandingSql = "CASE WHEN ({$valueSql} - {$allocatedSql}) < 0 THEN 0 ELSE ROUND({$valueSql} - {$allocatedSql}, 2) END";

        $channels = $filters['channel'] === self::CHANNEL_ALL
            ? [StatutoryInvoiceChannel::DeskPos->value, StatutoryInvoiceChannel::DeskService->value]
            : [$filters['channel']];

        $query = StatutoryInvoice::query()
            ->leftJoinSub($allocated, 'alloc', function ($join): void {
                $join->on('alloc.statutory_invoice_id', '=', 'statutory_invoices.id');
            })
            ->where('statutory_invoices.status', StatutoryInvoiceStatus::Issued->value)
            ->whereIn('statutory_invoices.channel', $channels)
            ->whereIn('statutory_invoices.document_type', [
                StatutoryInvoiceDocumentType::TaxInvoice->value,
                StatutoryInvoiceDocumentType::DebitNote->value,
            ])
            ->select('statutory_invoices.*')
            ->selectRaw($allocatedSql.' as allocated_amount')
            ->selectRaw($outstandingSql.' as outstanding_amount');

        if ($filters['status'] === self::STATUS_OPEN) {
            $query->whereRaw($outstandingSql.' > 0');
        } elseif ($filters['status'] === self::STATUS_UNPAID) {
            $query->whereRaw($outstandingSql.' > 0')->whereRaw($allocatedSql.' <= 0');
        } elseif ($filters['status'] === self::STATUS_PARTIAL) {
            $query->whereRaw($outstandingSql.' > 0')->whereRaw($allocatedSql.' > 0');
        }

        $this->applySearch($query, $filters['q']);

        $ownPans = OwnSellerPans::all();
        $invoices = $query->get();
        $invoices->each(function (StatutoryInvoice $invoice) use ($ownPans): void {
            $invoice->setAttribute('internal_transfer', $this->isInternalBranchTransfer($invoice, $ownPans));
        });

        if (! $filters['include_internal']) {
            $invoices = $invoices
                ->reject(fn (StatutoryInvoice $invoice): bool => (bool) $invoice->getAttribute('internal_transfer'))
                ->values();
        }

        return $invoices;
    }

    /**
     * @param  list<string>  $ownPans
     */
    private function isInternalBranchTransfer(StatutoryInvoice $invoice, array $ownPans): bool
    {
        if ($ownPans === []) {
            return false;
        }

        $pan = OwnSellerPans::panFromGstin($invoice->buyer_gstin);

        return $pan !== null && in_array($pan, $ownPans, true);
    }

    private function applySearch($query, string $term): void
    {
        if ($term === '') {
            return;
        }

        $like = '%'.mb_strtolower($term, 'UTF-8').'%';
        $query->where(function ($inner) use ($like): void {
            $inner->whereRaw("LOWER(COALESCE(statutory_invoices.buyer_name, '')) LIKE ?", [$like])
                ->orWhereRaw("LOWER(COALESCE(statutory_invoices.buyer_phone, '')) LIKE ?", [$like])
                ->orWhereRaw("LOWER(COALESCE(statutory_invoices.buyer_gstin, '')) LIKE ?", [$like])
                ->orWhereRaw("LOWER(COALESCE(statutory_invoices.invoice_number, '')) LIKE ?", [$like])
                ->orWhereExists(function ($sale) use ($like): void {
                    $sale->selectRaw('1')
                        ->from('inventory_sales')
                        ->join('inventory_customers', 'inventory_customers.id', '=', 'inventory_sales.customer_id')
                        ->whereColumn('inventory_sales.id', 'statutory_invoices.inventory_sale_id')
                        ->where(function ($customer) use ($like): void {
                            $customer->whereRaw("LOWER(COALESCE(inventory_customers.name, '')) LIKE ?", [$like])
                                ->orWhereRaw("LOWER(COALESCE(inventory_customers.phone, '')) LIKE ?", [$like])
                                ->orWhereRaw("LOWER(COALESCE(inventory_customers.gstin, '')) LIKE ?", [$like]);
                        });
                })
                ->orWhereExists(function ($order) use ($like): void {
                    $order->selectRaw('1')
                        ->from('service_orders')
                        ->join('inventory_customers', 'inventory_customers.id', '=', 'service_orders.customer_id')
                        ->whereColumn('service_orders.statutory_invoice_id', 'statutory_invoices.id')
                        ->where(function ($customer) use ($like): void {
                            $customer->whereRaw("LOWER(COALESCE(inventory_customers.name, '')) LIKE ?", [$like])
                                ->orWhereRaw("LOWER(COALESCE(inventory_customers.phone, '')) LIKE ?", [$like])
                                ->orWhereRaw("LOWER(COALESCE(inventory_customers.gstin, '')) LIKE ?", [$like]);
                        });
                });
        });
    }

    /**
     * @param  Collection<int, StatutoryInvoice>  $invoices
     * @return Collection<int, array<string, mixed>>
     */
    private function companies(Collection $invoices): Collection
    {
        $links = $this->customerLinks($invoices);

        $groups = [];
        foreach ($invoices as $invoice) {
            $link = $links[$invoice->id] ?? null;
            $key = $this->groupKey($invoice, $link);
            $allocated = round((float) $invoice->getAttribute('allocated_amount'), 2);
            $outstanding = round((float) $invoice->getAttribute('outstanding_amount'), 2);
            $value = round((float) $invoice->invoice_value, 2);
            $gstin = $this->groupingGstin($invoice, $link);

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'name' => '',
                    'phone' => '',
                    'gstins' => [],
                    'customer_id' => null,
                    'customer_scores' => [],
                    'invoice_count' => 0,
                    'pos_count' => 0,
                    'service_count' => 0,
                    'oldest_unpaid' => null,
                    'billed' => 0.0,
                    'allocated' => 0.0,
                    'outstanding' => 0.0,
                    'invoices' => [],
                    'record_invoice_id' => null,
                    'name_score' => -1.0,
                    'internal' => false,
                ];
            }

            $groups[$key]['internal'] = $groups[$key]['internal'] || (bool) $invoice->getAttribute('internal_transfer');

            $groups[$key]['invoice_count']++;
            if ($invoice->channel === StatutoryInvoiceChannel::DeskPos) {
                $groups[$key]['pos_count']++;
            }
            if ($invoice->channel === StatutoryInvoiceChannel::DeskService) {
                $groups[$key]['service_count']++;
            }
            $groups[$key]['billed'] = round($groups[$key]['billed'] + $value, 2);
            $groups[$key]['allocated'] = round($groups[$key]['allocated'] + $allocated, 2);
            $groups[$key]['outstanding'] = round($groups[$key]['outstanding'] + $outstanding, 2);

            if ($gstin !== null && ! in_array($gstin, $groups[$key]['gstins'], true)) {
                $groups[$key]['gstins'][] = $gstin;
            }

            $customerId = $link['id'] ?? null;
            if ($customerId !== null) {
                $groups[$key]['customer_scores'][$customerId] = round(
                    ($groups[$key]['customer_scores'][$customerId] ?? 0) + $outstanding,
                    2,
                );
            }

            $issuedAt = $invoice->issued_at instanceof Carbon ? $invoice->issued_at : null;
            if ($outstanding > 0 && ($groups[$key]['oldest_unpaid'] === null || ($issuedAt !== null && $issuedAt->lt($groups[$key]['oldest_unpaid'])))) {
                $groups[$key]['oldest_unpaid'] = $issuedAt;
                $groups[$key]['record_invoice_id'] = $invoice->id;
            }

            $candidateName = trim((string) (($link['name'] ?? '') !== '' ? $link['name'] : $invoice->buyer_name));
            if ($outstanding >= $groups[$key]['name_score'] && $candidateName !== '') {
                $groups[$key]['name'] = $candidateName;
                $groups[$key]['phone'] = trim((string) (($link['phone'] ?? '') !== '' ? $link['phone'] : $invoice->buyer_phone));
                $groups[$key]['name_score'] = $outstanding;
            }

            $groups[$key]['invoices'][] = [
                'id' => $invoice->id,
                'number' => $invoice->invoice_number,
                'date' => $issuedAt?->timezone('Asia/Kolkata')->format('d M Y') ?? '—',
                'issued_at' => $issuedAt?->getTimestamp() ?? 0,
                'channel' => $invoice->channel === StatutoryInvoiceChannel::DeskPos ? 'POS Product' : 'POS Service',
                'gstin' => $gstin ?? '—',
                'value' => $value,
                'allocated' => $allocated,
                'outstanding' => $outstanding,
                'status' => $this->status($value, $allocated, $outstanding),
                'customer_id' => $link['id'] ?? null,
            ];
        }

        $rows = collect($groups)->map(function (array $group): array {
            $customerId = $this->primaryCustomerId($group['customer_scores']);
            usort($group['invoices'], fn (array $left, array $right): int => $left['issued_at'] <=> $right['issued_at']);
            sort($group['gstins']);

            return [
                'key' => $group['key'],
                'name' => $group['name'] !== '' ? $group['name'] : 'Unknown customer',
                'phone' => $group['phone'],
                'gstins' => $group['gstins'],
                'customer_id' => $customerId,
                'invoice_count' => $group['invoice_count'],
                'pos_count' => $group['pos_count'],
                'service_count' => $group['service_count'],
                'oldest_unpaid' => $group['oldest_unpaid'] instanceof Carbon
                    ? $group['oldest_unpaid']->timezone('Asia/Kolkata')->format('d M Y')
                    : null,
                'billed' => $group['billed'],
                'allocated' => $group['allocated'],
                'outstanding' => $group['outstanding'],
                'status' => $this->status($group['billed'], $group['allocated'], $group['outstanding']),
                'invoices' => $group['invoices'],
                'record_invoice_id' => $group['record_invoice_id'],
                'internal' => (bool) $group['internal'],
            ];
        })->sortBy([
            ['outstanding', 'desc'],
            ['name', 'asc'],
        ])->values();

        return $rows;
    }

    /**
     * @param  array<int, float>  $scores
     */
    private function primaryCustomerId(array $scores): ?int
    {
        if ($scores === []) {
            return null;
        }

        uksort($scores, function (int $left, int $right) use ($scores): int {
            $byAmount = $scores[$right] <=> $scores[$left];

            return $byAmount !== 0 ? $byAmount : $left <=> $right;
        });

        return (int) array_key_first($scores);
    }

    /**
     * @param  Collection<int, StatutoryInvoice>  $invoices
     * @return array<int, array{id: int, name: string, phone: string, gstin: ?string}>
     */
    private function customerLinks(Collection $invoices): array
    {
        $links = [];
        $saleIds = $invoices->pluck('inventory_sale_id')->filter()->unique()->values();
        if ($saleIds->isNotEmpty()) {
            $sales = DB::table('inventory_sales')
                ->join('inventory_customers', 'inventory_customers.id', '=', 'inventory_sales.customer_id')
                ->whereIn('inventory_sales.id', $saleIds)
                ->get([
                    'inventory_sales.id as sale_id',
                    'inventory_customers.id',
                    'inventory_customers.name',
                    'inventory_customers.phone',
                    'inventory_customers.gstin',
                ]);
            $bySale = $sales->keyBy('sale_id');
            foreach ($invoices as $invoice) {
                $row = $invoice->inventory_sale_id !== null ? ($bySale[$invoice->inventory_sale_id] ?? null) : null;
                if ($row !== null) {
                    $links[$invoice->id] = [
                        'id' => (int) $row->id,
                        'name' => (string) $row->name,
                        'phone' => (string) $row->phone,
                        'gstin' => $row->gstin !== null ? (string) $row->gstin : null,
                    ];
                }
            }
        }

        $missing = $invoices->filter(fn (StatutoryInvoice $invoice): bool => ! isset($links[$invoice->id]))->pluck('id');
        if ($missing->isNotEmpty()) {
            $orders = DB::table('service_orders')
                ->join('inventory_customers', 'inventory_customers.id', '=', 'service_orders.customer_id')
                ->whereIn('service_orders.statutory_invoice_id', $missing)
                ->get([
                    'service_orders.statutory_invoice_id',
                    'inventory_customers.id',
                    'inventory_customers.name',
                    'inventory_customers.phone',
                    'inventory_customers.gstin',
                ]);
            foreach ($orders as $row) {
                $links[(int) $row->statutory_invoice_id] = [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'phone' => (string) $row->phone,
                    'gstin' => $row->gstin !== null ? (string) $row->gstin : null,
                ];
            }
        }

        return $links;
    }

    /**
     * @param  array{id: int, name: string, phone: string, gstin: ?string}|null  $link
     */
    private function groupKey(StatutoryInvoice $invoice, ?array $link): string
    {
        $gstin = $this->groupingGstin($invoice, $link);
        if ($gstin !== null) {
            return 'pan:'.substr($gstin, 2, 10);
        }

        if ($link !== null) {
            return 'customer:'.$link['id'];
        }

        $phone = preg_replace('/\D+/', '', (string) $invoice->buyer_phone) ?? '';
        if ($phone !== '') {
            return 'phone:'.$phone;
        }

        $name = mb_strtolower(trim((string) $invoice->buyer_name), 'UTF-8');

        return 'name:'.($name !== '' ? $name : 'unknown');
    }

    /**
     * @param  array{id: int, name: string, phone: string, gstin: ?string}|null  $link
     */
    private function groupingGstin(StatutoryInvoice $invoice, ?array $link): ?string
    {
        if (BuyerGstin::isValid($invoice->buyer_gstin)) {
            return BuyerGstin::normalize($invoice->buyer_gstin);
        }

        if ($link !== null && BuyerGstin::isValid($link['gstin'])) {
            return BuyerGstin::normalize($link['gstin']);
        }

        return null;
    }

    private function status(float $value, float $allocated, float $outstanding): string
    {
        if ($outstanding <= 0 && $value > 0) {
            return 'paid';
        }

        if ($allocated > 0 && $outstanding > 0) {
            return 'partial';
        }

        return 'unpaid';
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $companies
     * @param  Collection<int, StatutoryInvoice>  $invoices
     * @return array{companies: int, open_invoices: int, billed: float, allocated: float, outstanding: float}
     */
    private function summary(Collection $companies, Collection $invoices): array
    {
        $open = $invoices->filter(fn (StatutoryInvoice $invoice): bool => round((float) $invoice->getAttribute('outstanding_amount'), 2) > 0);

        return [
            'companies' => $companies->filter(fn (array $company): bool => $company['outstanding'] > 0)->count(),
            'open_invoices' => $open->count(),
            'billed' => round((float) $invoices->sum(fn (StatutoryInvoice $invoice): float => round((float) $invoice->invoice_value, 2)), 2),
            'allocated' => round((float) $invoices->sum(fn (StatutoryInvoice $invoice): float => round((float) $invoice->getAttribute('allocated_amount'), 2)), 2),
            'outstanding' => round((float) $invoices->sum(fn (StatutoryInvoice $invoice): float => round((float) $invoice->getAttribute('outstanding_amount'), 2)), 2),
        ];
    }
}
