@extends('layouts.app')

@section('title', 'Amazon Reconciliation')

@section('content')
    <div class="mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h1 class="h3 mb-1">Amazon Reconciliation</h1>
            <p class="text-muted mb-0">India SP-API Flat File V2 settlements, bank match, and refund leak finder.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if($canAct)
                <form method="POST" action="{{ route('finance.amazon-reconciliation.sync') }}">
                    @csrf
                    <button type="submit" class="btn btn-primary" @disabled(! $configured)>Sync Now</button>
                </form>
                <a href="{{ route('finance.amazon-reconciliation.export.csv', request()->query()) }}" class="btn btn-outline-secondary">Export CSV</a>
            @endif
        </div>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'amazon_reconciliation'])

    @if(! $enabled)
        <div class="alert alert-warning">
            Amazon SP-API integration is disabled until KVM8 <code>.env</code> credentials are configured
            (<code>AMAZON_SP_API_ENABLED=true</code> plus client ID, client secret, and refresh token).
        </div>
    @elseif(! $configured)
        <div class="alert alert-warning">
            Amazon SP-API is enabled, but client credentials are incomplete. Add the missing KVM8 <code>.env</code> values before syncing.
        </div>
    @endif

    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <form method="GET" action="{{ route('finance.amazon-reconciliation.index') }}" class="row g-2 mb-3">
        <input type="hidden" name="tab" value="{{ $filters['tab'] }}">
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1" for="date_from">From</label>
            <input type="date" id="date_from" name="date_from" value="{{ $filters['date_from'] }}" class="form-control">
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1" for="date_to">To</label>
            <input type="date" id="date_to" name="date_to" value="{{ $filters['date_to'] }}" class="form-control">
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1" for="status">Status</label>
            <select id="status" name="status" class="form-select">
                <option value="all" @selected($filters['status'] === 'all')>All</option>
                <option value="unmatched" @selected($filters['status'] === 'unmatched')>Unmatched</option>
                <option value="matched" @selected($filters['status'] === 'matched')>Bank Matched</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1" for="q">Order / SKU</label>
            <input type="search" id="q" name="q" value="{{ $filters['q'] }}" class="form-control" placeholder="Order ID, SKU, settlement">
        </div>
        <div class="col-md-2 d-flex align-items-end">
            <button type="submit" class="btn btn-outline-secondary w-100">Filter</button>
        </div>
    </form>

    <div class="row g-3 mb-4">
        @foreach([
            ['Gross Sales', $kpis['gross_sales']],
            ['Amazon Fees', $kpis['amazon_fees']],
            ['Refunds', $kpis['refunds_amount']],
            ['Ads', $kpis['ads_amount']],
            ['TCS/TDS', $kpis['tcs_tds_amount']],
            ['Reimbursements', $kpis['reimbursements_amount']],
            ['Net Bank Payout', $kpis['net_payout']],
            ['Unmatched Settlements', $kpis['unmatched_settlements'], true],
        ] as $kpi)
            <div class="col-6 col-md-3 col-xl">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small mb-1">{{ $kpi[0] }}</div>
                        <div class="fs-5 fw-semibold" style="font-variant-numeric: tabular-nums;">
                            @if(! empty($kpi[2]))
                                {{ (int) $kpi[1] }}
                            @else
                                {{ number_format((float) $kpi[1], 2) }}
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link {{ $filters['tab'] === 'settlements' ? 'active' : '' }}"
               href="{{ route('finance.amazon-reconciliation.index', array_merge(request()->query(), ['tab' => 'settlements'])) }}">Settlements</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $filters['tab'] === 'leaks' ? 'active' : '' }}"
               href="{{ route('finance.amazon-reconciliation.index', array_merge(request()->query(), ['tab' => 'leaks'])) }}">Refund &amp; Reimbursement Leak Finder</a>
        </li>
    </ul>

    @if($filters['tab'] === 'leaks')
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white">
                <h2 class="h6 mb-0">Refunds older than {{ $leakThresholdDays }} days with no reimbursement</h2>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Order ID</th>
                            <th>SKU</th>
                            <th>Refund Date</th>
                            <th class="text-end">Age (days)</th>
                            <th class="text-end">Refund Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($leaks as $leak)
                            <tr>
                                <td>{{ $leak->order_id }}</td>
                                <td>{{ $leak->sku ?: '—' }}</td>
                                <td>{{ display_app_date($leak->refund_at) }}</td>
                                <td class="text-end">{{ $leak->age_days }}</td>
                                <td class="text-end">{{ number_format((float) $leak->refund_amount, 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-muted text-center py-4">No leak candidates in the current window.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @else
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Settlement ID</th>
                            <th>Period</th>
                            <th>Deposit Date</th>
                            <th class="text-end">Gross</th>
                            <th class="text-end">Fees</th>
                            <th class="text-end">Refunds</th>
                            <th class="text-end">Ads</th>
                            <th class="text-end">TCS/TDS</th>
                            <th class="text-end">Net Payout</th>
                            <th>Bank Match</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($reports as $report)
                            <tr>
                                <td>{{ $report->settlement_id ?: $report->report_id }}</td>
                                <td>
                                    {{ display_app_date($report->settlement_start_at) }}
                                    –
                                    {{ display_app_date($report->settlement_end_at) }}
                                </td>
                                <td>{{ display_app_date($report->deposit_at) }}</td>
                                <td class="text-end">{{ number_format((float) $report->gross_sales, 2) }}</td>
                                <td class="text-end">{{ number_format((float) $report->amazon_fees, 2) }}</td>
                                <td class="text-end">{{ number_format((float) $report->refunds_amount, 2) }}</td>
                                <td class="text-end">{{ number_format((float) $report->ads_amount, 2) }}</td>
                                <td class="text-end">{{ number_format((float) $report->tcs_tds_amount, 2) }}</td>
                                <td class="text-end">{{ number_format((float) $report->total_amount, 2) }}</td>
                                <td>
                                    @if($report->isBankMatched())
                                        <span class="badge text-bg-success">Matched</span>
                                        <div class="small text-muted">{{ $report->bank_reference }}</div>
                                    @else
                                        <span class="badge text-bg-warning">Unmatched</span>
                                        @if($canAct)
                                            <form method="POST" action="{{ route('finance.amazon-reconciliation.bank-match', $report) }}" class="d-flex gap-1 mt-1">
                                                @csrf
                                                <input type="text" name="bank_reference" class="form-control form-control-sm" placeholder="UTR / Bank Reference" maxlength="128" required>
                                                <button type="submit" class="btn btn-sm btn-outline-primary">Match</button>
                                            </form>
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    <a href="{{ route('finance.amazon-reconciliation.show', $report) }}">Detail</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="text-muted text-center py-4">No settlements in this date range.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($reports->hasPages())
                <div class="card-footer bg-white">{{ $reports->links() }}</div>
            @endif
        </div>
    @endif
@endsection
