<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\AmazonSettlementReport;
use App\Services\AuditLogService;
use App\Services\Finance\Amazon\AmazonReconciliationQueryService;
use App\Services\Finance\Amazon\AmazonSettlementSyncService;
use App\Services\Finance\Amazon\AmazonSpApiClient;
use App\Services\Finance\Amazon\AmazonSpApiException;
use App\Support\Finance\CsvDownload;
use App\Support\Finance\FinanceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AmazonReconciliationController extends Controller
{
    public function __construct(
        private readonly AmazonReconciliationQueryService $query,
        private readonly AmazonSettlementSyncService $syncService,
        private readonly AmazonSpApiClient $client,
        private readonly AuditLogService $auditLog,
    ) {}

    public function index(Request $request): View
    {
        abort_unless(FinanceAccess::allows($request->user()), 403);

        $filters = $this->query->filtersFromRequest($request);

        return view('finance.amazon-reconciliation.index', [
            'filters' => $filters,
            'kpis' => $this->query->kpis($filters),
            'reports' => $this->query->paginateReports($filters),
            'leaks' => $this->query->leakFinder(),
            'enabled' => (bool) config('amazon_sp_api.enabled'),
            'configured' => $this->client->isConfigured(),
            'canAct' => $this->canAct($request),
            'leakThresholdDays' => (int) config('amazon_sp_api.leak_threshold_days', 45),
        ]);
    }

    public function show(Request $request, AmazonSettlementReport $report): View
    {
        abort_unless(FinanceAccess::allows($request->user()), 403);

        $category = (string) $request->query('category', 'all');

        return view('finance.amazon-reconciliation.show', [
            'report' => $report,
            'breakdown' => $this->query->categoryBreakdown($report),
            'topSkus' => $this->query->topSkus($report),
            'lines' => $this->query->paginateLines($report, $category),
            'category' => $category,
            'canAct' => $this->canAct($request),
        ]);
    }

    public function sync(Request $request): RedirectResponse
    {
        abort_unless($this->canAct($request), 403);

        if (! $this->client->isConfigured()) {
            return back()->with('error', (bool) config('amazon_sp_api.enabled')
                ? 'Amazon SP-API credentials are not configured.'
                : 'Amazon SP-API integration is disabled until KVM8 .env credentials are configured.');
        }

        try {
            $counts = $this->syncService->sync(
                (int) config('amazon_sp_api.default_sync_days', 90),
                $request->boolean('force'),
                $request->user()?->id,
            );
        } catch (AmazonSpApiException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (Throwable) {
            return back()->with('error', 'Amazon settlement sync failed.');
        }

        return back()->with('status', sprintf(
            'Amazon sync finished: fetched %d, synced %d, skipped %d, failed %d.',
            $counts['fetched'],
            $counts['synced'],
            $counts['skipped'],
            $counts['failed'],
        ));
    }

    public function markBankMatched(Request $request, AmazonSettlementReport $report): RedirectResponse
    {
        abort_unless($this->canAct($request), 403);

        $validated = $request->validate([
            'bank_reference' => ['required', 'string', 'max:128'],
        ]);

        $report->forceFill([
            'bank_reference' => $validated['bank_reference'],
            'bank_reconciled_at' => now(),
            'bank_reconciled_by' => $request->user()?->id,
        ])->save();

        $this->auditLog->log(
            $request->user()?->id,
            'finance.amazon_recon.bank_matched',
            $report,
            null,
            [
                'settlement_id' => $report->settlement_id,
                'bank_reference' => $report->bank_reference,
            ],
        );

        return back()->with('status', 'Settlement marked as bank matched.');
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        abort_unless($this->canAct($request), 403);

        $filters = $this->query->filtersFromRequest($request);
        $reports = $this->query->reportsForExport($filters);

        $rows = $reports->map(fn (AmazonSettlementReport $report): array => [
            (string) $report->settlement_id,
            (string) $report->report_id,
            optional($report->settlement_start_at)?->toDateString() ?? '',
            optional($report->settlement_end_at)?->toDateString() ?? '',
            optional($report->deposit_at)?->toDateString() ?? '',
            number_format((float) $report->gross_sales, 2, '.', ''),
            number_format((float) $report->amazon_fees, 2, '.', ''),
            number_format((float) $report->refunds_amount, 2, '.', ''),
            number_format((float) $report->ads_amount, 2, '.', ''),
            number_format((float) $report->tcs_tds_amount, 2, '.', ''),
            number_format((float) $report->reimbursements_amount, 2, '.', ''),
            number_format((float) $report->total_amount, 2, '.', ''),
            $report->isBankMatched() ? 'matched' : 'unmatched',
            (string) ($report->bank_reference ?? ''),
        ]);

        return CsvDownload::stream(
            'amazon-reconciliation.csv',
            [
                'settlement_id',
                'report_id',
                'period_start',
                'period_end',
                'deposit_date',
                'gross_sales',
                'amazon_fees',
                'refunds',
                'ads',
                'tcs_tds',
                'reimbursements',
                'net_payout',
                'bank_match',
                'bank_reference',
            ],
            $rows,
        );
    }

    private function canAct(Request $request): bool
    {
        $user = $request->user();

        return FinanceAccess::allowsReportExport($user) || FinanceAccess::allowsDownloadHistory($user);
    }
}
