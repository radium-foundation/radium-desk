@extends('layouts.app')

@section('title', 'Amazon Settlement '.$report->settlement_id)

@section('content')
    <div class="mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h1 class="h3 mb-1">Settlement {{ $report->settlement_id ?: $report->report_id }}</h1>
            <p class="text-muted mb-0">
                {{ display_app_date($report->settlement_start_at) }}
                –
                {{ display_app_date($report->settlement_end_at) }}
                · Deposit {{ display_app_date($report->deposit_at) }}
            </p>
        </div>
        <a href="{{ route('finance.amazon-reconciliation.index') }}" class="btn btn-outline-secondary">Back to settlements</a>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'amazon_reconciliation'])

    <div class="row g-3 mb-4">
        @foreach($breakdown as $category => $amount)
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small mb-1">{{ str_replace('_', ' ', $category) }}</div>
                        <div class="fs-5 fw-semibold">{{ number_format((float) $amount, 2) }}</div>
                    </div>
                </div>
            </div>
        @endforeach
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small mb-1">Net payout</div>
                    <div class="fs-5 fw-semibold">{{ number_format((float) $report->total_amount, 2) }} {{ $report->currency }}</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white">
            <h2 class="h6 mb-0">Top SKUs</h2>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>SKU</th>
                        <th class="text-end">Sales</th>
                        <th class="text-end">Net</th>
                        <th class="text-end">Lines</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($topSkus as $sku)
                        <tr>
                            <td>{{ $sku->sku }}</td>
                            <td class="text-end">{{ number_format((float) $sku->sales, 2) }}</td>
                            <td class="text-end">{{ number_format((float) $sku->net, 2) }}</td>
                            <td class="text-end">{{ $sku->line_count }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="text-muted text-center py-4">No SKU lines on this settlement.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <form method="GET" action="{{ route('finance.amazon-reconciliation.show', $report) }}" class="row g-2 mb-3">
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1" for="category">Category</label>
            <select id="category" name="category" class="form-select" onchange="this.form.submit()">
                <option value="all" @selected($category === 'all')>All</option>
                @foreach(['sale', 'fee', 'refund', 'ad', 'tax_tcs_tds', 'reimbursement', 'other'] as $option)
                    <option value="{{ $option }}" @selected($category === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Posted</th>
                        <th>Type</th>
                        <th>Order</th>
                        <th>SKU</th>
                        <th>Category</th>
                        <th>Description</th>
                        <th class="text-end">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($lines as $line)
                        <tr>
                            <td>{{ display_app_datetime($line->posted_at) }}</td>
                            <td>{{ $line->transaction_type ?: '—' }}</td>
                            <td>{{ $line->order_id ?: '—' }}</td>
                            <td>{{ $line->sku ?: '—' }}</td>
                            <td>{{ $line->category }}</td>
                            <td>{{ $line->amount_description ?: $line->amount_type }}</td>
                            <td class="text-end">{{ number_format((float) $line->amount, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-muted text-center py-4">No transaction lines for this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($lines->hasPages())
            <div class="card-footer bg-white">{{ $lines->links() }}</div>
        @endif
    </div>
@endsection
