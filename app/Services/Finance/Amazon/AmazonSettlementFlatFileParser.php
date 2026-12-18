<?php

namespace App\Services\Finance\Amazon;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Throwable;

class AmazonSettlementFlatFileParser
{
    public function __construct(
        private readonly AmazonSettlementLineCategorizer $categorizer,
    ) {}

    /**
     * @return array{
     *     header: array<string, mixed>,
     *     lines: list<array<string, mixed>>,
     *     totals: array<string, float|int>
     * }
     */
    public function parse(string $contents): array
    {
        $contents = $this->stripBom($contents);
        $rows = $this->readTsv($contents);
        if ($rows === []) {
            return [
                'header' => $this->emptyHeader(),
                'lines' => [],
                'totals' => $this->emptyTotals(),
            ];
        }

        $headerRow = array_shift($rows);
        $columns = $this->normalizeHeaders($headerRow);

        $header = $this->emptyHeader();
        $lines = [];
        $rowIndex = 0;

        foreach ($rows as $raw) {
            $assoc = $this->associate($columns, $raw);
            if ($this->isBlankRow($assoc)) {
                continue;
            }

            if ($this->isSummaryRow($assoc) && $header['settlement_id'] === null) {
                $header = $this->extractHeader($assoc);

                continue;
            }

            $rowIndex++;
            $lines[] = $this->normalizeLine($assoc, $header['settlement_id'], $rowIndex);
        }

        if ($header['settlement_id'] === null && $lines !== []) {
            $header['settlement_id'] = $lines[0]['settlement_id'];
        }

        return [
            'header' => $header,
            'lines' => $lines,
            'totals' => $this->computeTotals($header, $lines),
        ];
    }

    public function lineHash(array $line, int $rowIndex): string
    {
        $canonical = [
            (string) ($line['settlement_id'] ?? ''),
            (string) ($line['transaction_type'] ?? ''),
            (string) ($line['order_id'] ?? ''),
            (string) ($line['merchant_order_id'] ?? ''),
            (string) ($line['adjustment_id'] ?? ''),
            (string) ($line['shipment_id'] ?? ''),
            (string) ($line['marketplace_name'] ?? ''),
            (string) ($line['amount_type'] ?? ''),
            (string) ($line['amount_description'] ?? ''),
            number_format((float) ($line['amount'] ?? 0), 2, '.', ''),
            (string) ($line['posted_at'] ?? ''),
            (string) ($line['sku'] ?? ''),
            (string) ($line['quantity_purchased'] ?? ''),
            (string) ($line['fulfillment_id'] ?? ''),
            (string) $rowIndex,
        ];

        return hash('sha256', implode('|', $canonical));
    }

    /**
     * @return list<list<string>>
     */
    private function readTsv(string $contents): array
    {
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return [];
        }

        fwrite($handle, $contents);
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle, 0, "\t")) !== false) {
            if ($row === [null]) {
                continue;
            }
            $rows[] = array_map(static fn ($value) => is_string($value) ? $value : '', $row);
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param  list<string>  $headerRow
     * @return list<string>
     */
    private function normalizeHeaders(array $headerRow): array
    {
        return array_map(function (string $header): string {
            $header = strtolower(trim($this->stripBom($header)));

            return str_replace('_', '-', $header);
        }, $headerRow);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $raw
     * @return array<string, string>
     */
    private function associate(array $columns, array $raw): array
    {
        $assoc = [];
        foreach ($columns as $index => $column) {
            $assoc[$column] = trim((string) ($raw[$index] ?? ''));
        }

        return $assoc;
    }

    /**
     * @param  array<string, string>  $assoc
     */
    private function isBlankRow(array $assoc): bool
    {
        foreach ($assoc as $value) {
            if ($value !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string>  $assoc
     */
    private function isSummaryRow(array $assoc): bool
    {
        $transactionType = $assoc['transaction-type'] ?? '';
        $orderId = $assoc['order-id'] ?? '';
        $amountType = $assoc['amount-type'] ?? '';
        $settlementId = $assoc['settlement-id'] ?? '';
        $totalAmount = $assoc['total-amount'] ?? '';

        return $settlementId !== ''
            && $transactionType === ''
            && $orderId === ''
            && $amountType === ''
            && $totalAmount !== '';
    }

    /**
     * @param  array<string, string>  $assoc
     * @return array<string, mixed>
     */
    private function extractHeader(array $assoc): array
    {
        return [
            'settlement_id' => $this->nullable($assoc['settlement-id'] ?? ''),
            'settlement_start_at' => $this->parseDate($assoc['settlement-start-date'] ?? ''),
            'settlement_end_at' => $this->parseDate($assoc['settlement-end-date'] ?? ''),
            'deposit_at' => $this->parseDate($assoc['deposit-date'] ?? ''),
            'total_amount' => $this->parseAmount($assoc['total-amount'] ?? '0'),
            'currency' => $this->nullable($assoc['currency'] ?? '') ?? 'INR',
        ];
    }

    /**
     * @param  array<string, string>  $assoc
     * @return array<string, mixed>
     */
    private function normalizeLine(array $assoc, ?string $headerSettlementId, int $rowIndex): array
    {
        $postedAt = $this->parseDate($assoc['posted-date-time'] ?? '')
            ?? $this->parseDate($assoc['posted-date'] ?? '');

        $line = [
            'settlement_id' => $this->nullable($assoc['settlement-id'] ?? '') ?? $headerSettlementId,
            'transaction_type' => $this->nullable($assoc['transaction-type'] ?? ''),
            'order_id' => $this->nullable($assoc['order-id'] ?? ''),
            'merchant_order_id' => $this->nullable($assoc['merchant-order-id'] ?? ''),
            'adjustment_id' => $this->nullable($assoc['adjustment-id'] ?? ''),
            'shipment_id' => $this->nullable($assoc['shipment-id'] ?? ''),
            'marketplace_name' => $this->nullable($assoc['marketplace-name'] ?? ''),
            'amount_type' => $this->nullable($assoc['amount-type'] ?? ''),
            'amount_description' => $this->nullable($assoc['amount-description'] ?? ''),
            'amount' => $this->parseAmount($assoc['amount'] ?? '0'),
            'posted_at' => $postedAt,
            'sku' => $this->nullable($assoc['sku'] ?? ''),
            'quantity_purchased' => $this->parseQuantity($assoc['quantity-purchased'] ?? ''),
            'fulfillment_id' => $this->nullable($assoc['fulfillment-id'] ?? ''),
        ];

        $line['category'] = $this->categorizer->categorize($line);
        $line['line_hash'] = $this->lineHash([
            ...$line,
            'posted_at' => $postedAt instanceof CarbonInterface ? $postedAt->toIso8601String() : '',
        ], $rowIndex);

        return $line;
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, float|int>
     */
    private function computeTotals(array $header, array $lines): array
    {
        $totals = $this->emptyTotals();
        $totals['line_count'] = count($lines);
        $totals['total_amount'] = (float) ($header['total_amount'] ?? 0);

        foreach ($lines as $line) {
            $amount = (float) ($line['amount'] ?? 0);
            match ($line['category'] ?? 'other') {
                'sale' => $totals['gross_sales'] += $amount,
                'fee' => $totals['amazon_fees'] += $amount,
                'refund' => $totals['refunds_amount'] += $amount,
                'ad' => $totals['ads_amount'] += $amount,
                'tax_tcs_tds' => $totals['tcs_tds_amount'] += $amount,
                'reimbursement' => $totals['reimbursements_amount'] += $amount,
                default => $totals['other_adjustments'] += $amount,
            };
        }

        foreach ($totals as $key => $value) {
            if ($key !== 'line_count') {
                $totals[$key] = round((float) $value, 2);
            }
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyHeader(): array
    {
        return [
            'settlement_id' => null,
            'settlement_start_at' => null,
            'settlement_end_at' => null,
            'deposit_at' => null,
            'total_amount' => 0.0,
            'currency' => 'INR',
        ];
    }

    /**
     * @return array<string, float|int>
     */
    private function emptyTotals(): array
    {
        return [
            'total_amount' => 0.0,
            'gross_sales' => 0.0,
            'amazon_fees' => 0.0,
            'refunds_amount' => 0.0,
            'ads_amount' => 0.0,
            'tcs_tds_amount' => 0.0,
            'reimbursements_amount' => 0.0,
            'other_adjustments' => 0.0,
            'line_count' => 0,
        ];
    }

    private function parseAmount(string $value): float
    {
        $normalized = str_replace([',', ' '], '', trim($value));
        if ($normalized === '' || ! is_numeric($normalized)) {
            return 0.0;
        }

        return round((float) $normalized, 2);
    }

    private function parseQuantity(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    private function parseDate(string $value): ?CarbonInterface
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $formats = [
            'd.m.Y H:i:s T',
            'd.m.Y H:i:s',
            'Y-m-d H:i:s T',
            'Y-m-d H:i:s',
            'Y-m-d\TH:i:sP',
            'Y-m-d',
            'd.m.Y',
        ];

        foreach ($formats as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $value);
                if ($parsed instanceof CarbonInterface) {
                    return $parsed;
                }
            } catch (Throwable) {
                // Try the next known Amazon date format.
            }
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function stripBom(string $value): string
    {
        return preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
    }
}
