<?php

namespace Tests\Unit\Finance;

use App\Models\AmazonSettlementLine;
use App\Models\AmazonSettlementReport;
use App\Services\Finance\Amazon\AmazonSettlementFlatFileParser;
use App\Services\Finance\Amazon\AmazonSettlementSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AmazonSettlementParserAndSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_india_flat_file_v2_parser_extracts_header_categories_and_totals(): void
    {
        $parsed = app(AmazonSettlementFlatFileParser::class)->parse($this->fixture());

        $this->assertSame('11223344556', $parsed['header']['settlement_id']);
        $this->assertSame('INR', $parsed['header']['currency']);
        $this->assertSame(812.40, $parsed['header']['total_amount']);
        $this->assertCount(8, $parsed['lines']);
        $this->assertSame(8, $parsed['totals']['line_count']);

        $categories = array_count_values(array_column($parsed['lines'], 'category'));
        $this->assertSame(1, $categories['sale'] ?? 0);
        $this->assertSame(2, $categories['fee'] ?? 0);
        $this->assertSame(1, $categories['refund'] ?? 0);
        $this->assertSame(1, $categories['ad'] ?? 0);
        $this->assertSame(2, $categories['tax_tcs_tds'] ?? 0);
        $this->assertSame(1, $categories['reimbursement'] ?? 0);

        $this->assertSame(1000.00, $parsed['totals']['gross_sales']);
        $this->assertSame(-160.00, $parsed['totals']['amazon_fees']);
        $this->assertSame(-250.00, $parsed['totals']['refunds_amount']);
        $this->assertSame(-50.00, $parsed['totals']['ads_amount']);
        $this->assertSame(-7.60, $parsed['totals']['tcs_tds_amount']);
        $this->assertSame(80.00, $parsed['totals']['reimbursements_amount']);
        $this->assertSame(0.00, $parsed['totals']['other_adjustments']);

        $hashes = array_column($parsed['lines'], 'line_hash');
        $this->assertCount(8, array_unique($hashes));
        $this->assertSame(64, strlen($hashes[0]));
    }

    public function test_resync_is_idempotent_and_does_not_duplicate_lines(): void
    {
        $parser = app(AmazonSettlementFlatFileParser::class);
        $sync = app(AmazonSettlementSyncService::class);
        $parsed = $parser->parse($this->fixture());
        $meta = [
            'reportId' => 'REP-INDIA-1',
            'reportDocumentId' => 'DOC-INDIA-1',
            'marketplaceIds' => ['A21TJRUUN4KGV'],
        ];

        $sync->persistParsedReport($meta, $parsed);
        $sync->persistParsedReport($meta, $parsed);

        $this->assertSame(1, AmazonSettlementReport::query()->count());
        $this->assertSame(8, AmazonSettlementLine::query()->count());
        $this->assertSame(8, AmazonSettlementReport::query()->first()?->line_count);
        $this->assertSame('1000.00', AmazonSettlementReport::query()->first()?->gross_sales);
    }

    private function fixture(): string
    {
        $path = base_path('tests/fixtures/Finance/amazon-india-settlement-v2.tsv');
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);

        return $contents;
    }
}
