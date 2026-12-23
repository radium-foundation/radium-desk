<?php

namespace App\Support\Customer360;

use App\Support\AppDateFormatter;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final class Customer360OtherOrdersRowPresenter
{
    /**
     * @param  array<string, mixed>  $row
     * @return array{
     *     badge: string,
     *     badge_title: string,
     *     badge_tone: string,
     *     product: string,
     *     serial: ?string,
     *     amount: ?string,
     *     order_date_display: ?string,
     *     order_date_iso: ?string,
     * }
     */
    public function present(array $row): array
    {
        $isPos = ($row['kind'] ?? null) === 'pos';
        $badge = (string) ($row['type_badge'] ?? ($isPos ? 'P' : 'S'));
        $statusLabel = $isPos
            ? (string) ($row['shipping_status'] ?? 'Retail')
            : (string) ($row['service_status_badge'] ?? 'Pending');
        $typeLabel = $badge === 'P' ? 'Product' : 'RD Service';

        $parsedDate = $this->parseOrderDate($row['order_date'] ?? null);

        return [
            'badge' => $badge,
            'badge_title' => $typeLabel.' · '.$statusLabel,
            'badge_tone' => $this->statusTone($statusLabel),
            'product' => (string) ($row['product_service'] ?? '—'),
            'serial' => filled($row['serial_number'] ?? null) ? (string) $row['serial_number'] : null,
            'amount' => $this->formatAmount($row, $isPos),
            'order_date_display' => $parsedDate !== null ? $this->formatOrderDateLabel($parsedDate) : null,
            'order_date_iso' => $parsedDate?->toIso8601String(),
        ];
    }

    private function parseOrderDate(mixed $raw): ?CarbonInterface
    {
        if ($raw instanceof CarbonInterface) {
            return $raw;
        }

        if (! filled($raw)) {
            return null;
        }

        try {
            return Carbon::parse($raw, AppDateFormatter::timezone());
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatOrderDateLabel(CarbonInterface $date): ?string
    {
        $now = now(AppDateFormatter::timezone());

        if ((int) $date->year === (int) $now->year) {
            return AppDateFormatter::format($date, 'j M');
        }

        return AppDateFormatter::format($date, "j M 'y");
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function formatAmount(array $row, bool $isPos): ?string
    {
        if ($isPos && isset($row['total_amount']) && (float) $row['total_amount'] > 0) {
            return $this->formatRupee((float) $row['total_amount']);
        }

        $summary = $row['payment_summary'] ?? null;
        if (is_string($summary) && preg_match('/₹\s*([\d,]+(?:\.\d+)?)/u', $summary, $matches) === 1) {
            return $this->formatRupee((float) str_replace(',', '', $matches[1]));
        }

        return null;
    }

    private function formatRupee(float $amount): string
    {
        if (fmod($amount, 1.0) === 0.0) {
            return '₹'.number_format($amount, 0, '.', ',');
        }

        $formatted = number_format($amount, 2, '.', ',');
        $formatted = rtrim(rtrim($formatted, '0'), '.');

        return '₹'.$formatted;
    }

    private function statusTone(string $statusLabel): string
    {
        $normalized = strtolower(trim($statusLabel));

        if ($normalized === '') {
            return 'yellow';
        }

        if ($this->containsAny($normalized, [
            'cancel', 'refund', 'rto', 'failed', 'returned', 'expired',
        ])) {
            return 'red';
        }

        if ($this->containsAny($normalized, [
            'ship', 'transit', 'pickup', 'out for delivery', 'awb', 'dispatched',
        ])) {
            return 'orange';
        }

        if ($this->containsAny($normalized, [
            'complete', 'delivered', 'closed',
        ])) {
            return 'green';
        }

        return 'yellow';
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}