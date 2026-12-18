<?php

namespace App\Services\Finance\Amazon;

use App\Models\AmazonSettlementLine;
use App\Models\AmazonSettlementReport;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AmazonSettlementSyncService
{
    public function __construct(
        private readonly AmazonSpApiClient $client,
        private readonly AmazonSettlementFlatFileParser $parser,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * @return array{fetched: int, synced: int, skipped: int, failed: int}
     */
    public function sync(int $days = 90, bool $force = false, ?int $actorId = null): array
    {
        $counts = [
            'fetched' => 0,
            'synced' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        if (! $this->client->isConfigured()) {
            throw new AmazonSpApiException(
                (bool) config('amazon_sp_api.enabled')
                    ? 'Amazon SP-API credentials are not configured.'
                    : 'Amazon SP-API integration is disabled.',
            );
        }

        $createdSince = now()->subDays(max(1, $days))->startOfDay();
        $reports = $this->client->listSettlementReports($createdSince);
        $counts['fetched'] = count($reports);

        foreach ($reports as $reportMeta) {
            $reportId = (string) ($reportMeta['reportId'] ?? '');
            if ($reportId === '') {
                $counts['failed']++;

                continue;
            }

            $existing = AmazonSettlementReport::query()->where('report_id', $reportId)->first();
            if ($existing !== null && $existing->sync_status === 'synced' && ! $force) {
                $counts['skipped']++;

                continue;
            }

            try {
                $this->syncReport($reportMeta, $existing, $actorId);
                $counts['synced']++;
            } catch (Throwable $exception) {
                $counts['failed']++;
                $this->markFailed($reportId, $reportMeta, $exception->getMessage());
                Log::warning('Amazon settlement report sync failed.', [
                    'report_id' => $reportId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $counts;
    }

    /**
     * Persist a parsed Flat File V2 payload. Used by live sync and tests.
     *
     * @param  array<string, mixed>  $reportMeta
     * @param  array{header: array<string, mixed>, lines: list<array<string, mixed>>, totals: array<string, float|int>}  $parsed
     */
    public function persistParsedReport(array $reportMeta, array $parsed, ?int $actorId = null): AmazonSettlementReport
    {
        $reportId = (string) ($reportMeta['reportId'] ?? '');
        if ($reportId === '') {
            throw new AmazonSpApiException('Amazon settlement report is missing a report id.');
        }

        return DB::transaction(function () use ($reportMeta, $parsed, $reportId, $actorId): AmazonSettlementReport {
            $header = $parsed['header'];
            $totals = $parsed['totals'];
            $marketplaceId = (string) (($reportMeta['marketplaceIds'][0] ?? null) ?: config('amazon_sp_api.marketplace_id'));

            $report = AmazonSettlementReport::query()->updateOrCreate(
                ['report_id' => $reportId],
                [
                    'settlement_id' => $header['settlement_id'] ?? null,
                    'marketplace_id' => $marketplaceId,
                    'currency' => $header['currency'] ?? 'INR',
                    'settlement_start_at' => $header['settlement_start_at'] ?? null,
                    'settlement_end_at' => $header['settlement_end_at'] ?? null,
                    'deposit_at' => $header['deposit_at'] ?? null,
                    'total_amount' => $totals['total_amount'] ?? ($header['total_amount'] ?? 0),
                    'gross_sales' => $totals['gross_sales'] ?? 0,
                    'amazon_fees' => $totals['amazon_fees'] ?? 0,
                    'refunds_amount' => $totals['refunds_amount'] ?? 0,
                    'ads_amount' => $totals['ads_amount'] ?? 0,
                    'tcs_tds_amount' => $totals['tcs_tds_amount'] ?? 0,
                    'reimbursements_amount' => $totals['reimbursements_amount'] ?? 0,
                    'other_adjustments' => $totals['other_adjustments'] ?? 0,
                    'line_count' => $totals['line_count'] ?? count($parsed['lines']),
                    'raw_report_document_id' => $reportMeta['reportDocumentId'] ?? null,
                    'sync_status' => 'synced',
                    'sync_error' => null,
                    'synced_at' => now(),
                ],
            );

            $hashes = [];
            foreach ($parsed['lines'] as $line) {
                $hash = (string) $line['line_hash'];
                $hashes[] = $hash;
                AmazonSettlementLine::query()->updateOrCreate(
                    ['line_hash' => $hash],
                    [
                        'amazon_settlement_report_id' => $report->id,
                        'settlement_id' => (string) ($line['settlement_id'] ?? $report->settlement_id ?? ''),
                        'transaction_type' => $line['transaction_type'] ?? null,
                        'order_id' => $line['order_id'] ?? null,
                        'merchant_order_id' => $line['merchant_order_id'] ?? null,
                        'adjustment_id' => $line['adjustment_id'] ?? null,
                        'shipment_id' => $line['shipment_id'] ?? null,
                        'marketplace_name' => $line['marketplace_name'] ?? null,
                        'amount_type' => $line['amount_type'] ?? null,
                        'amount_description' => $line['amount_description'] ?? null,
                        'amount' => $line['amount'] ?? 0,
                        'category' => $line['category'] ?? 'other',
                        'posted_at' => $line['posted_at'] ?? null,
                        'sku' => $line['sku'] ?? null,
                        'quantity_purchased' => $line['quantity_purchased'] ?? null,
                        'fulfillment_id' => $line['fulfillment_id'] ?? null,
                    ],
                );
            }

            AmazonSettlementLine::query()
                ->where('amazon_settlement_report_id', $report->id)
                ->when($hashes !== [], fn ($query) => $query->whereNotIn('line_hash', $hashes))
                ->when($hashes === [], fn ($query) => $query)
                ->delete();

            $this->auditLog->log(
                $actorId,
                'finance.amazon_recon.synced',
                $report,
                null,
                [
                    'report_id' => $report->report_id,
                    'settlement_id' => $report->settlement_id,
                    'line_count' => $report->line_count,
                ],
            );

            return $report->fresh() ?? $report;
        });
    }

    /**
     * @param  array<string, mixed>  $reportMeta
     */
    private function syncReport(array $reportMeta, ?AmazonSettlementReport $existing, ?int $actorId): void
    {
        $documentId = (string) ($reportMeta['reportDocumentId'] ?? '');
        if ($documentId === '') {
            throw new AmazonSpApiException('Amazon settlement report is missing a document id.');
        }

        $document = $this->client->getReportDocument($documentId);
        $contents = $this->client->downloadReportDocumentContent($document);
        $parsed = $this->parser->parse($contents);

        $this->persistParsedReport($reportMeta, $parsed, $actorId);
    }

    /**
     * @param  array<string, mixed>  $reportMeta
     */
    private function markFailed(string $reportId, array $reportMeta, string $error): void
    {
        AmazonSettlementReport::query()->updateOrCreate(
            ['report_id' => $reportId],
            [
                'marketplace_id' => (string) (($reportMeta['marketplaceIds'][0] ?? null) ?: config('amazon_sp_api.marketplace_id')),
                'raw_report_document_id' => $reportMeta['reportDocumentId'] ?? null,
                'sync_status' => 'failed',
                'sync_error' => mb_substr($error, 0, 2000),
            ],
        );
    }
}
