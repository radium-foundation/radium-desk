<?php

namespace App\Services\Finance;

use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\CustomerPayment;
use App\Models\InventoryCustomer;
use App\Models\PaymentAllocation;
use App\Models\ServiceOrder;
use App\Models\StatutoryInvoice;
use App\Services\ServicePos\ServicePaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * FY party ledger for one InventoryCustomer.
 *
 * Debits are issued Desk POS and Desk Service statutory invoices (tax invoices
 * and debit notes). Credit notes reduce the balance. Cancelled invoices are
 * omitted. Credits are full Finance customer_payments (one line per receipt,
 * including unallocated advance), never POS checkout tender stored on the sale
 * or the invoice. Dr − Cr is the
 * receivable outstanding ServicePaymentService::outstandingForInvoice() would
 * report for the same invoice set.
 */
final class CustomerLedgerService
{
    public const FY_ALL = 'all';

    public const CHANNEL_ALL = 'all';

    public const CHANNEL_DESK_POS = 'desk_pos';

    public const CHANNEL_DESK_SERVICE = 'desk_service';

    private const TIMEZONE = 'Asia/Kolkata';

    /**
     * @return list<string>
     */
    public function financialYearOptions(): array
    {
        $currentStart = $this->fyStartYear(Carbon::now(self::TIMEZONE));
        $starts = [
            $currentStart,
            $currentStart - 1,
            $currentStart - 2,
        ];

        $range = StatutoryInvoice::query()
            ->whereIn('channel', $this->channelsFor(self::CHANNEL_ALL))
            ->whereNotNull('issued_at')
            ->selectRaw('MIN(issued_at) as min_issued, MAX(issued_at) as max_issued')
            ->first();

        $min = $range?->getAttribute('min_issued');
        $max = $range?->getAttribute('max_issued');
        if ($min !== null && $max !== null) {
            $from = $this->fyStartYear(Carbon::parse((string) $min)->timezone(self::TIMEZONE));
            $to = $this->fyStartYear(Carbon::parse((string) $max)->timezone(self::TIMEZONE));
            for ($year = $from; $year <= $to; $year++) {
                $starts[] = $year;
            }
        }

        $starts = array_values(array_unique($starts));
        rsort($starts);

        $options = [];
        foreach ($starts as $year) {
            $options[] = $this->fyLabel($year);
        }
        $options[] = self::FY_ALL;

        return $options;
    }

    public function currentFinancialYear(): string
    {
        return $this->fyLabel($this->fyStartYear(Carbon::now(self::TIMEZONE)));
    }

    public function normalizeFinancialYear(?string $fy): string
    {
        $fy = is_string($fy) ? trim($fy) : '';
        if ($fy === self::FY_ALL) {
            return self::FY_ALL;
        }

        if (preg_match('/^(\d{4})-(\d{2})$/', $fy, $matches) === 1) {
            $start = (int) $matches[1];
            $end = (int) $matches[2];
            if ($end === ($start + 1) % 100) {
                return $fy;
            }
        }

        return $this->currentFinancialYear();
    }

    public function normalizeChannel(?string $channel): string
    {
        $channel = is_string($channel) ? trim($channel) : '';

        return in_array($channel, [
            self::CHANNEL_ALL,
            self::CHANNEL_DESK_POS,
            self::CHANNEL_DESK_SERVICE,
        ], true) ? $channel : self::CHANNEL_ALL;
    }

    /**
     * @return Collection<int, InventoryCustomer>
     */
    public function searchCustomers(string $term, ?int $selectedId = null): Collection
    {
        $term = trim($term);
        $customers = new Collection;

        if ($term !== '') {
            $like = '%'.mb_strtolower($term, 'UTF-8').'%';
            $customers = InventoryCustomer::query()
                ->where(function ($query) use ($like): void {
                    $query->whereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$like])
                        ->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ?", [$like])
                        ->orWhereRaw("LOWER(COALESCE(gstin, '')) LIKE ?", [$like]);
                })
                ->orderBy('name')
                ->limit(40)
                ->get();
        }

        if ($selectedId !== null && $customers->doesntContain('id', $selectedId)) {
            $selected = InventoryCustomer::query()->find($selectedId);
            if ($selected !== null) {
                $customers->prepend($selected);
            }
        }

        return $customers->values();
    }

    /**
     * @return array{
     *     fy: string,
     *     channel: string,
     *     opening: float,
     *     billed: float,
     *     received: float,
     *     closing: float,
     *     available_advance: float,
     *     open_invoices: list<array{id: int, number: string, outstanding: float, customer_id: int}>,
     *     entries: list<array<string, mixed>>
     * }
     */
    public function statement(InventoryCustomer $customer, string $fy, string $channel): array
    {
        $fy = $this->normalizeFinancialYear($fy);
        $channel = $this->normalizeChannel($channel);
        $bounds = $this->bounds($fy);
        $invoices = $this->invoicesFor($customer, $this->channelsFor($channel));
        $invoiceIds = $invoices->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $ordersByInvoice = $invoiceIds === []
            ? collect()
            : ServiceOrder::query()
                ->whereIn('statutory_invoice_id', $invoiceIds)
                ->get(['id', 'order_number', 'statutory_invoice_id'])
                ->keyBy(fn (ServiceOrder $order): int => (int) $order->statutory_invoice_id);

        $allocations = $invoiceIds === []
            ? collect()
            : PaymentAllocation::query()
                ->whereIn('statutory_invoice_id', $invoiceIds)
                ->with('payment:id,payment_number,customer_id,amount,method,reference,payment_date')
                ->get();

        $allocatedByInvoice = [];
        foreach ($allocations as $allocation) {
            $invoiceId = (int) $allocation->statutory_invoice_id;
            $allocatedByInvoice[$invoiceId] = round(
                ($allocatedByInvoice[$invoiceId] ?? 0) + (float) $allocation->amount,
                2,
            );
        }

        $movements = [];
        foreach ($invoices as $invoice) {
            $at = $this->invoiceInstant($invoice);
            if ($at === null) {
                continue;
            }

            $amount = round((float) $invoice->invoice_value, 2);
            $isCreditNote = $invoice->document_type === StatutoryInvoiceDocumentType::CreditNote;
            $order = $ordersByInvoice->get((int) $invoice->id);
            $allocated = $allocatedByInvoice[(int) $invoice->id] ?? 0.0;
            $payment = $isCreditNote ? null : $this->paymentMark($amount, $allocated);

            $movements[] = [
                'at' => $at,
                'tie' => (int) $invoice->id,
                'debit_first' => $isCreditNote ? 1 : 0,
                'date_label' => $at->timezone(self::TIMEZONE)->format('d M Y'),
                'voucher' => (string) ($invoice->invoice_number ?: 'Invoice '.$invoice->id),
                'url' => $this->invoiceUrl($invoice, $order),
                'type' => $isCreditNote
                    ? 'Credit Note'
                    : ($invoice->channel === StatutoryInvoiceChannel::DeskService ? 'POS Service' : 'POS Product'),
                'reference' => $this->invoiceReference($invoice, $order),
                'debit' => $isCreditNote ? 0.0 : $amount,
                'credit' => $isCreditNote ? $amount : 0.0,
                'invoice_id' => (int) $invoice->id,
                'payment_tone' => $payment['tone'] ?? 'none',
                'payment_label' => $payment['label'] ?? null,
                'outstanding' => is_array($payment) ? (float) ($payment['outstanding'] ?? 0) : 0.0,
                'recordable' => ! $isCreditNote && ($payment['outstanding'] ?? 0) > 0,
            ];
        }

        $payments = CustomerPayment::query()
            ->where('customer_id', $customer->id)
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();

        foreach ($payments as $payment) {
            $at = $this->paymentInstant($payment->payment_date);
            if ($at === null) {
                continue;
            }

            if ($channel === self::CHANNEL_ALL) {
                $credit = round((float) $payment->amount, 2);
            } else {
                $credit = round((float) $allocations
                    ->where('customer_payment_id', $payment->id)
                    ->whereIn('statutory_invoice_id', $invoiceIds)
                    ->sum('amount'), 2);
                if ($credit <= 0) {
                    continue;
                }
            }

            $reference = trim((string) $payment->method);
            $paymentReference = trim((string) ($payment->reference ?? ''));
            if ($paymentReference !== '') {
                $reference = $reference === '' ? $paymentReference : $reference.' · '.$paymentReference;
            }

            $movements[] = [
                'at' => $at,
                'tie' => (int) $payment->id,
                'debit_first' => 1,
                'date_label' => $at->timezone(self::TIMEZONE)->format('d M Y'),
                'voucher' => (string) ($payment->payment_number ?: 'Payment '.$payment->id),
                'url' => null,
                'type' => 'Payment',
                'reference' => $reference !== '' ? $reference : '—',
                'debit' => 0.0,
                'credit' => $credit,
                'invoice_id' => null,
                'payment_tone' => 'none',
                'payment_label' => null,
                'outstanding' => 0.0,
                'recordable' => false,
            ];
        }

        usort($movements, function (array $left, array $right): int {
            $byTime = $left['at']->getTimestamp() <=> $right['at']->getTimestamp();
            if ($byTime !== 0) {
                return $byTime;
            }

            $byKind = $left['debit_first'] <=> $right['debit_first'];
            if ($byKind !== 0) {
                return $byKind;
            }

            return $left['tie'] <=> $right['tie'];
        });

        $opening = 0.0;
        $period = [];
        foreach ($movements as $movement) {
            if ($bounds !== null && $movement['at']->lt($bounds[0])) {
                $opening = round($opening + $movement['debit'] - $movement['credit'], 2);

                continue;
            }

            if ($bounds !== null && $movement['at']->gte($bounds[1])) {
                continue;
            }

            $period[] = $movement;
        }

        $running = $opening;
        $billed = 0.0;
        $received = 0.0;
        $entries = [];
        foreach ($period as $movement) {
            $running = round($running + $movement['debit'] - $movement['credit'], 2);
            $billed = round($billed + $movement['debit'], 2);
            $received = round($received + $movement['credit'], 2);
            unset($movement['at'], $movement['tie'], $movement['debit_first']);
            $movement['running'] = $running;
            $entries[] = $movement;
        }

        $paymentService = app(ServicePaymentService::class);
        $openInvoices = [];
        foreach ($invoices as $invoice) {
            if ($invoice->document_type === StatutoryInvoiceDocumentType::CreditNote) {
                continue;
            }
            $outstanding = max(0, round((float) $invoice->invoice_value - ($allocatedByInvoice[(int) $invoice->id] ?? 0.0), 2));
            if ($outstanding <= 0) {
                continue;
            }
            $at = $this->invoiceInstant($invoice);
            $openInvoices[] = [
                'id' => (int) $invoice->id,
                'number' => (string) ($invoice->invoice_number ?: 'Invoice '.$invoice->id),
                'outstanding' => $outstanding,
                'customer_id' => $customer->id,
                'issued_at' => $at?->getTimestamp() ?? 0,
            ];
        }
        usort($openInvoices, fn (array $left, array $right): int => $left['issued_at'] <=> $right['issued_at']);
        foreach ($openInvoices as &$row) {
            unset($row['issued_at']);
        }
        unset($row);

        return [
            'fy' => $fy,
            'channel' => $channel,
            'opening' => $opening,
            'billed' => $billed,
            'received' => $received,
            'closing' => $running,
            'available_advance' => $paymentService->availableAdvanceForCustomer((int) $customer->id),
            'open_invoices' => $openInvoices,
            'entries' => $entries,
        ];
    }

    /**
     * @param  array{
     *     opening: float,
     *     billed: float,
     *     received: float,
     *     closing: float,
     *     entries: list<array<string, mixed>>
     * }  $statement
     * @return list<list<string>>
     */
    public function csvRows(array $statement): array
    {
        $rows = [[
            '',
            'Opening Balance',
            'Opening Balance',
            '',
            '',
            '',
            $this->plainAmount($statement['opening']),
        ]];

        foreach ($statement['entries'] as $entry) {
            $rows[] = [
                (string) $entry['date_label'],
                (string) $entry['voucher'],
                (string) $entry['type'],
                (string) $entry['reference'],
                $entry['debit'] > 0 ? $this->plainAmount((float) $entry['debit']) : '',
                $entry['credit'] > 0 ? $this->plainAmount((float) $entry['credit']) : '',
                $this->plainAmount((float) $entry['running']),
            ];
        }

        $rows[] = [
            '',
            'Closing Balance',
            'Closing Balance',
            '',
            '',
            '',
            $this->plainAmount($statement['closing']),
        ];

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function csvHeaders(): array
    {
        return [
            'Date (IST)',
            'Voucher / Invoice #',
            'Type',
            'Reference / Method',
            'Debit',
            'Credit',
            'Running Balance',
        ];
    }

    public function inr(float $amount): string
    {
        return '₹'.number_format($amount, 2, '.', ',');
    }

    /**
     * @return list<string>
     */
    private function channelsFor(string $channel): array
    {
        return match ($channel) {
            self::CHANNEL_DESK_POS => [StatutoryInvoiceChannel::DeskPos->value],
            self::CHANNEL_DESK_SERVICE => [StatutoryInvoiceChannel::DeskService->value],
            default => [
                StatutoryInvoiceChannel::DeskPos->value,
                StatutoryInvoiceChannel::DeskService->value,
            ],
        };
    }

    /**
     * @param  list<string>  $channels
     * @return Collection<int, StatutoryInvoice>
     */
    private function invoicesFor(InventoryCustomer $customer, array $channels): Collection
    {
        $phone = trim((string) $customer->phone);

        $direct = StatutoryInvoice::query()
            ->where('status', StatutoryInvoiceStatus::Issued)
            ->whereIn('channel', $channels)
            ->where(function ($query) use ($customer, $phone): void {
                $query->whereIn('inventory_sale_id', function ($sub) use ($customer): void {
                    $sub->select('id')
                        ->from('inventory_sales')
                        ->where('customer_id', $customer->id);
                })->orWhereIn('id', function ($sub) use ($customer): void {
                    $sub->select('statutory_invoice_id')
                        ->from('service_orders')
                        ->where('customer_id', $customer->id)
                        ->whereNotNull('statutory_invoice_id');
                });

                if ($phone === '') {
                    return;
                }

                $query->orWhere(function ($phoneMatch) use ($customer, $phone): void {
                    $phoneMatch->where('buyer_phone', $phone)
                        ->where(function ($saleSafe) use ($customer): void {
                            $saleSafe->whereNull('inventory_sale_id')
                                ->orWhereIn('inventory_sale_id', function ($sub) use ($customer): void {
                                    $sub->select('id')
                                        ->from('inventory_sales')
                                        ->where(function ($owned) use ($customer): void {
                                            $owned->where('customer_id', $customer->id)
                                                ->orWhereNull('customer_id');
                                        });
                                });
                        })
                        ->whereNotExists(function ($sub) use ($customer): void {
                            $sub->selectRaw('1')
                                ->from('service_orders')
                                ->whereColumn('service_orders.statutory_invoice_id', 'statutory_invoices.id')
                                ->whereNotNull('service_orders.customer_id')
                                ->where('service_orders.customer_id', '!=', $customer->id);
                        });
                });
            })
            ->get();

        $ids = $direct->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return $direct;
        }

        $notes = StatutoryInvoice::query()
            ->where('status', StatutoryInvoiceStatus::Issued)
            ->where('document_type', StatutoryInvoiceDocumentType::CreditNote)
            ->whereIn('channel', $channels)
            ->whereIn('original_statutory_invoice_id', $ids)
            ->whereNotIn('id', $ids)
            ->get();

        return $direct->concat($notes)->unique('id')->values();
    }

    private function invoiceInstant(StatutoryInvoice $invoice): ?Carbon
    {
        $raw = $invoice->issued_at ?? $invoice->getAttribute('invoice_date');
        if ($raw === null || $raw === '') {
            return null;
        }

        $date = $raw instanceof Carbon ? $raw->copy() : Carbon::parse((string) $raw);

        return $date->timezone(self::TIMEZONE);
    }

    private function paymentInstant(mixed $paymentDate): ?Carbon
    {
        if ($paymentDate === null || $paymentDate === '') {
            return null;
        }

        $day = $paymentDate instanceof Carbon
            ? $paymentDate->format('Y-m-d')
            : Carbon::parse((string) $paymentDate)->format('Y-m-d');

        return Carbon::parse($day.' 00:00:00', self::TIMEZONE);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function bounds(string $fy): ?array
    {
        if ($fy === self::FY_ALL || preg_match('/^(\d{4})-\d{2}$/', $fy, $matches) !== 1) {
            return null;
        }

        $start = Carbon::create((int) $matches[1], 4, 1, 0, 0, 0, self::TIMEZONE);
        if ($start === false) {
            return null;
        }

        return [$start, $start->copy()->addYear()];
    }

    /**
     * @return array{tone: string, label: string, outstanding: float}
     */
    private function paymentMark(float $total, float $allocated): array
    {
        $total = round($total, 2);
        $allocated = round($allocated, 2);
        $outstanding = max(0, round($total - $allocated, 2));
        $paid = round($total - $outstanding, 2);

        if ($outstanding <= 0 && $total > 0) {
            return [
                'tone' => 'paid',
                'label' => 'Paid ('.$this->inr($paid).' / '.$this->inr($total).')',
                'outstanding' => 0.0,
            ];
        }

        if ($paid > 0 && $outstanding > 0) {
            return [
                'tone' => 'partial',
                'label' => 'Partial Paid ('.$this->inr($paid).' / '.$this->inr($total).')',
                'outstanding' => $outstanding,
            ];
        }

        return [
            'tone' => 'unpaid',
            'label' => 'Unpaid ('.$this->inr(0).' / '.$this->inr($total).')',
            'outstanding' => $outstanding,
        ];
    }

    private function invoiceUrl(StatutoryInvoice $invoice, ?ServiceOrder $order): ?string
    {
        if ($invoice->inventory_sale_id !== null) {
            return route('pos.sales.show', ['sale' => $invoice->inventory_sale_id]);
        }

        if ($order !== null) {
            return route('service-pos.orders.show', ['serviceOrder' => $order->id]);
        }

        return route('finance.invoices.show', $invoice);
    }

    private function invoiceReference(StatutoryInvoice $invoice, ?ServiceOrder $order): string
    {
        if ($invoice->document_type === StatutoryInvoiceDocumentType::CreditNote) {
            return 'Credit note';
        }

        if ($order !== null && trim((string) $order->order_number) !== '') {
            return (string) $order->order_number;
        }

        return '—';
    }

    private function fyStartYear(Carbon $instant): int
    {
        $local = $instant->copy()->timezone(self::TIMEZONE);

        return $local->month >= 4 ? $local->year : $local->year - 1;
    }

    private function fyLabel(int $startYear): string
    {
        return $startYear.'-'.str_pad((string) (($startYear + 1) % 100), 2, '0', STR_PAD_LEFT);
    }

    private function plainAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
