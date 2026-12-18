<?php

namespace Tests\Feature\Finance;

use App\Models\AmazonSettlementLine;
use App\Models\AmazonSettlementReport;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AmazonReconciliationControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $this->agent = User::factory()->create(['is_active' => true]);
        $this->agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_non_finance_users_cannot_view_amazon_reconciliation(): void
    {
        $this->actingAs($this->agent)
            ->get(route('finance.amazon-reconciliation.index'))
            ->assertForbidden();
    }

    public function test_finance_users_can_view_kpis_leak_finder_and_settlement_detail(): void
    {
        $report = $this->seedSettlement();
        $this->seedLeakRefund();

        $this->actingAs($this->admin)
            ->get(route('finance.amazon-reconciliation.index'))
            ->assertOk()
            ->assertSee('Amazon Reconciliation')
            ->assertSee('Gross Sales')
            ->assertSee('1,000.00')
            ->assertSee('Unmatched Settlements')
            ->assertSee('11223344556')
            ->assertSee('AMAZON_SP_API_ENABLED=true');

        $this->actingAs($this->admin)
            ->get(route('finance.amazon-reconciliation.index', ['tab' => 'leaks']))
            ->assertOk()
            ->assertSee('Refund & Reimbursement Leak Finder')
            ->assertSee('403-9999999-9999999')
            ->assertSee('RD-SKU-LEAK');

        $this->actingAs($this->admin)
            ->get(route('finance.amazon-reconciliation.show', $report))
            ->assertOk()
            ->assertSee('Settlement 11223344556')
            ->assertSee('RD-SKU-1')
            ->assertSee('sale');
    }

    public function test_bank_match_persists_utr_and_writes_short_audit_event(): void
    {
        $report = $this->seedSettlement();

        $this->actingAs($this->admin)
            ->post(route('finance.amazon-reconciliation.bank-match', $report), [
                'bank_reference' => 'UTR99887766',
            ])
            ->assertRedirect();

        $report->refresh();
        $this->assertSame('UTR99887766', $report->bank_reference);
        $this->assertNotNull($report->bank_reconciled_at);
        $this->assertSame($this->admin->id, $report->bank_reconciled_by);

        $event = AuditLog::query()->where('event', 'finance.amazon_recon.bank_matched')->first();
        $this->assertNotNull($event);
        $this->assertLessThanOrEqual(50, strlen($event->event));
        $this->assertSame('UTR99887766', $event->new_values['bank_reference'] ?? null);
    }

    public function test_csv_export_downloads_settlement_rows(): void
    {
        $this->seedSettlement();

        $response = $this->actingAs($this->admin)
            ->get(route('finance.amazon-reconciliation.export.csv'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('11223344556', $response->streamedContent());
        $this->assertStringContainsString('1000.00', $response->streamedContent());
    }

    public function test_manual_sync_action_persists_flat_file_settlement(): void
    {
        config([
            'amazon_sp_api.enabled' => true,
            'amazon_sp_api.client_id' => 'desk-amazon-client',
            'amazon_sp_api.client_secret' => 'desk-amazon-secret',
            'amazon_sp_api.refresh_token' => 'desk-amazon-refresh',
            'amazon_sp_api.endpoint' => 'https://sellingpartnerapi-eu.amazon.com',
            'amazon_sp_api.lwa_token_url' => 'https://api.amazon.com/auth/o2/token',
        ]);

        $tsv = (string) file_get_contents(base_path('tests/fixtures/Finance/amazon-india-settlement-v2.tsv'));

        Http::fake([
            'https://api.amazon.com/auth/o2/token' => Http::response([
                'access_token' => 'sync-access-token',
                'expires_in' => 3600,
            ]),
            'https://sellingpartnerapi-eu.amazon.com/reports/2021-06-30/reports*' => Http::response([
                'reports' => [
                    [
                        'reportId' => 'REP-SYNC-1',
                        'processingStatus' => 'DONE',
                        'marketplaceIds' => ['A21TJRUUN4KGV'],
                        'reportDocumentId' => 'DOC-SYNC-1',
                    ],
                ],
            ]),
            'https://sellingpartnerapi-eu.amazon.com/reports/2021-06-30/documents/DOC-SYNC-1' => Http::response([
                'reportDocumentId' => 'DOC-SYNC-1',
                'url' => 'https://example-amazon-docs.test/sync.tsv',
            ]),
            'https://example-amazon-docs.test/sync.tsv' => Http::response($tsv, 200),
        ]);

        $this->actingAs($this->admin)
            ->post(route('finance.amazon-reconciliation.sync'))
            ->assertRedirect();

        $this->assertSame(1, AmazonSettlementReport::query()->count());
        $this->assertSame(8, AmazonSettlementLine::query()->count());
        $this->assertSame('REP-SYNC-1', AmazonSettlementReport::query()->value('report_id'));

        $event = AuditLog::query()->where('event', 'finance.amazon_recon.synced')->first();
        $this->assertNotNull($event);
        $this->assertLessThanOrEqual(50, strlen($event->event));
        $encoded = json_encode($event->new_values);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('desk-amazon-secret', $encoded);
        $this->assertStringNotContainsString('sync-access-token', $encoded);
    }

    public function test_agent_cannot_export_sync_or_bank_match(): void
    {
        $report = $this->seedSettlement();

        $this->actingAs($this->agent)
            ->get(route('finance.amazon-reconciliation.export.csv'))
            ->assertForbidden();

        $this->actingAs($this->agent)
            ->post(route('finance.amazon-reconciliation.sync'))
            ->assertForbidden();

        $this->actingAs($this->agent)
            ->post(route('finance.amazon-reconciliation.bank-match', $report), [
                'bank_reference' => 'UTR-NOPE',
            ])
            ->assertForbidden();
    }

    private function seedSettlement(): AmazonSettlementReport
    {
        $report = AmazonSettlementReport::query()->create([
            'report_id' => 'REP-UI-1',
            'settlement_id' => '11223344556',
            'marketplace_id' => 'A21TJRUUN4KGV',
            'currency' => 'INR',
            'settlement_start_at' => '2026-11-01 00:00:00',
            'settlement_end_at' => '2026-11-15 00:00:00',
            'deposit_at' => '2026-11-17 00:00:00',
            'total_amount' => 812.40,
            'gross_sales' => 1000.00,
            'amazon_fees' => -160.00,
            'refunds_amount' => -250.00,
            'ads_amount' => -50.00,
            'tcs_tds_amount' => -7.60,
            'reimbursements_amount' => 80.00,
            'other_adjustments' => 0,
            'line_count' => 1,
            'sync_status' => 'synced',
            'synced_at' => now(),
        ]);

        AmazonSettlementLine::query()->create([
            'amazon_settlement_report_id' => $report->id,
            'settlement_id' => '11223344556',
            'line_hash' => hash('sha256', 'ui-sale-line'),
            'transaction_type' => 'Order',
            'order_id' => '403-1111111-1111111',
            'amount_type' => 'ItemPrice',
            'amount_description' => 'Principal',
            'amount' => 1000.00,
            'category' => 'sale',
            'posted_at' => '2026-11-02 10:15:00',
            'sku' => 'RD-SKU-1',
            'quantity_purchased' => 1,
        ]);

        return $report;
    }

    private function seedLeakRefund(): void
    {
        $report = AmazonSettlementReport::query()->create([
            'report_id' => 'REP-LEAK-1',
            'settlement_id' => '99887766554',
            'marketplace_id' => 'A21TJRUUN4KGV',
            'currency' => 'INR',
            'deposit_at' => '2026-10-01 00:00:00',
            'total_amount' => -199.00,
            'refunds_amount' => -199.00,
            'line_count' => 1,
            'sync_status' => 'synced',
            'synced_at' => now(),
        ]);

        AmazonSettlementLine::query()->create([
            'amazon_settlement_report_id' => $report->id,
            'settlement_id' => '99887766554',
            'line_hash' => hash('sha256', 'ui-leak-refund'),
            'transaction_type' => 'Refund',
            'order_id' => '403-9999999-9999999',
            'amount_type' => 'ItemPrice',
            'amount_description' => 'Principal',
            'amount' => -199.00,
            'category' => 'refund',
            'posted_at' => '2026-10-01 09:00:00',
            'sku' => 'RD-SKU-LEAK',
            'quantity_purchased' => 1,
        ]);
    }
}
