<?php

namespace App\Support\Inventory;

use App\Enums\InventorySaleStatus;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\InventorySale;
use App\Models\PaymentAllocation;
use App\Models\StatutoryInvoice;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Finance payment state for one POS sale-history page.
 *
 * The sale list renders a single dot beside POS-XXXX. Paid amounts are the
 * sum of payment_allocations for the page's statutory invoices, in one grouped
 * query. That is the same figure ServicePaymentService::outstandingForInvoice()
 * uses (invoice value and the allocation sum each rounded to 2 decimals,
 * outstanding never below zero). POS checkout tender on the sale or the
 * invoice is not payment evidence.
 */
final class PosSaleFinancePaymentBadge
{
    public const STATE_PAID = 'paid';

    public const STATE_PARTIAL = 'partial';

    public const STATE_UNPAID = 'unpaid';

    public const STATE_NONE = 'none';

    /**
     * @param  iterable<int, InventorySale>  $sales
     * @return array<int, array{state: string, code: string, tone: string, tooltip: ?string, invoice_date: string}>
     */
    public static function forSales(iterable $sales): array
    {
        $saleList = [];
        foreach ($sales as $sale) {
            $saleList[] = $sale;
        }

        $invoiceIds = [];
        foreach ($saleList as $sale) {
            $invoiceId = $sale->statutoryInvoice?->id;
            if ($invoiceId !== null) {
                $invoiceIds[(int) $invoiceId] = (int) $invoiceId;
            }
        }

        $allocatedByInvoice = self::allocatedAmounts(array_values($invoiceIds));

        $badges = [];
        foreach ($saleList as $sale) {
            $badges[(int) $sale->id] = self::badgeFor($sale, $allocatedByInvoice);
        }

        return $badges;
    }

    /**
     * @param  list<int>  $invoiceIds
     * @return array<int, float>
     */
    private static function allocatedAmounts(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $rows = PaymentAllocation::query()
            ->whereIn('statutory_invoice_id', $invoiceIds)
            ->selectRaw('statutory_invoice_id, SUM(amount) as allocated_amount')
            ->groupBy('statutory_invoice_id')
            ->pluck('allocated_amount', 'statutory_invoice_id');

        $allocated = [];
        foreach ($rows as $invoiceId => $amount) {
            $allocated[(int) $invoiceId] = round((float) $amount, 2);
        }

        return $allocated;
    }

    /**
     * @param  array<int, float>  $allocatedByInvoice
     * @return array{state: string, code: string, tone: string, tooltip: ?string, invoice_date: string}
     */
    private static function badgeFor(InventorySale $sale, array $allocatedByInvoice): array
    {
        $invoice = $sale->statutoryInvoice;
        $invoiceDate = self::invoiceDateLabel($invoice);

        if (! self::showsFinanceStatus($sale, $invoice)) {
            return [
                'state' => self::STATE_NONE,
                'code' => '—',
                'tone' => 'none',
                'tooltip' => null,
                'invoice_date' => $invoiceDate,
            ];
        }

        $total = round((float) $invoice->invoice_value, 2);
        $allocated = $allocatedByInvoice[(int) $invoice->id] ?? 0.0;
        $outstanding = max(0, round($total - $allocated, 2));
        $paid = round($total - $outstanding, 2);

        if ($outstanding <= 0 && $total > 0) {
            return self::statusBadge(
                self::STATE_PAID,
                'P',
                'paid',
                'Paid ('.self::inr($paid).' / '.self::inr($total).')',
                $invoiceDate,
            );
        }

        if ($paid > 0 && $outstanding > 0) {
            return self::statusBadge(
                self::STATE_PARTIAL,
                'PP',
                'partial',
                'Partial Paid ('.self::inr($paid).' / '.self::inr($total).')',
                $invoiceDate,
            );
        }

        return self::statusBadge(
            self::STATE_UNPAID,
            'U',
            'unpaid',
            'Unpaid ('.self::inr(0).' / '.self::inr($total).')',
            $invoiceDate,
        );
    }

    private static function showsFinanceStatus(InventorySale $sale, ?StatutoryInvoice $invoice): bool
    {
        return $sale->status === InventorySaleStatus::Completed
            && $invoice !== null
            && $invoice->status === StatutoryInvoiceStatus::Issued;
    }

    public static function invoiceDateLabel(?StatutoryInvoice $invoice): string
    {
        if ($invoice === null) {
            return '—';
        }

        $raw = $invoice->issued_at ?? $invoice->getAttribute('invoice_date');
        if ($raw === null || $raw === '') {
            return '—';
        }

        $date = $raw instanceof CarbonInterface
            ? $raw->copy()
            : Carbon::parse((string) $raw);

        return $date->timezone('Asia/Kolkata')->format('d M Y');
    }

    /**
     * @return array{state: string, code: string, tone: string, tooltip: string, invoice_date: string}
     */
    private static function statusBadge(string $state, string $code, string $tone, string $tooltip, string $invoiceDate): array
    {
        return [
            'state' => $state,
            'code' => $code,
            'tone' => $tone,
            'tooltip' => $tooltip,
            'invoice_date' => $invoiceDate,
        ];
    }

    private static function inr(float $amount): string
    {
        return '₹'.number_format($amount, 2, '.', ',');
    }
}
