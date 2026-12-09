@extends('layouts.app')

@section('title', 'Receivables')

@section('content')
    @php
        $money = fn (float $amount): string => '₹'.number_format($amount, 2, '.', ',');
    @endphp

    <div class="mb-4">
        <h1 class="h3 mb-1">Receivables</h1>
        <p class="text-muted mb-0">Outstanding balances across Desk POS Product and Desk Service statutory invoices.</p>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'receivables'])

    <form method="GET" action="{{ route('finance.receivables.index') }}" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <div style="flex: 1 1 16rem; min-width: 12rem;">
            <label class="form-label small text-muted mb-1" for="receivables-q">Search</label>
            <input id="receivables-q" type="search" name="q" class="form-control" placeholder="Company, phone, GSTIN, or invoice" value="{{ $filters['q'] }}">
        </div>
        <div style="flex: 0 1 12rem; min-width: 10rem;">
            <label class="form-label small text-muted mb-1" for="receivables-status">Status</label>
            <select id="receivables-status" name="status" class="form-select" onchange="this.form.submit()">
                <option value="open" @selected($filters['status'] === 'open')>Unpaid &amp; Partial</option>
                <option value="unpaid" @selected($filters['status'] === 'unpaid')>Unpaid</option>
                <option value="partial" @selected($filters['status'] === 'partial')>Partial</option>
                <option value="all" @selected($filters['status'] === 'all')>All</option>
            </select>
        </div>
        <div style="flex: 0 1 12rem; min-width: 10rem;">
            <label class="form-label small text-muted mb-1" for="receivables-channel">Channel</label>
            <select id="receivables-channel" name="channel" class="form-select" onchange="this.form.submit()">
                <option value="all" @selected($filters['channel'] === 'all')>All</option>
                <option value="desk_pos" @selected($filters['channel'] === 'desk_pos')>POS Products</option>
                <option value="desk_service" @selected($filters['channel'] === 'desk_service')>POS Services</option>
            </select>
        </div>
        <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="include_internal" value="1" id="receivables-include-internal" @checked($filters['include_internal']) onchange="this.form.submit()">
            <label class="form-check-label small" for="receivables-include-internal">Include internal transfers</label>
        </div>
        <div class="px-3">
            <button class="btn btn-outline-secondary px-3">Filter</button>
        </div>
    </form>

    <div class="row g-3 mb-3">
        <div class="col-md">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Companies with Dues</div>
                    <div class="fw-semibold" data-receivables-companies>{{ $summary['companies'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-md">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Open Invoices</div>
                    <div class="fw-semibold" data-receivables-open-invoices>{{ $summary['open_invoices'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-md">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Billed</div>
                    <div class="fw-semibold" data-receivables-billed>{{ $money($summary['billed']) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Allocated</div>
                    <div class="fw-semibold" data-receivables-allocated>{{ $money($summary['allocated']) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Outstanding (₹)</div>
                    <div class="fw-semibold" data-receivables-outstanding>{{ $money($summary['outstanding']) }}</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Company / Customer</th>
                        <th>Open Invoices</th>
                        <th class="text-end">Total Billed (₹)</th>
                        <th class="text-end">Allocated (₹)</th>
                        <th class="text-end">Total Outstanding (₹)</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($companies as $company)
                        <tr data-company-key="{{ $company['key'] }}" data-company-outstanding="{{ number_format($company['outstanding'], 2, '.', '') }}">
                            <td>
                                <div class="fw-semibold">
                                    {{ $company['name'] }}
                                    @if($company['internal'])
                                        <span class="badge text-bg-light border fw-normal ms-1">Internal transfer</span>
                                    @endif
                                </div>
                                <div class="text-muted small">
                                    @if(count($company['gstins']) === 1)
                                        {{ $company['gstins'][0] }}
                                    @elseif(count($company['gstins']) > 1)
                                        <span title="{{ implode(', ', $company['gstins']) }}">{{ count($company['gstins']) }} GSTINs</span>
                                    @endif
                                    @if($company['phone'])
                                        @if(count($company['gstins']) > 0) · @endif{{ $company['phone'] }}
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div>{{ $company['invoice_count'] }} {{ $company['invoice_count'] === 1 ? 'invoice' : 'invoices' }}</div>
                                @if($company['pos_count'] > 0 && $company['service_count'] > 0)
                                    <div class="text-muted small">{{ $company['pos_count'] }} POS · {{ $company['service_count'] }} Service</div>
                                @endif
                                @if($company['oldest_unpaid'])
                                    <div class="text-muted small">Oldest {{ $company['oldest_unpaid'] }}</div>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">{{ $money($company['billed']) }}</td>
                            <td class="text-end text-nowrap">{{ $money($company['allocated']) }}</td>
                            <td class="text-end text-nowrap">{{ $money($company['outstanding']) }}</td>
                            <td>
                                @include('finance.partials.payment-status-dot', [
                                    'status' => $company['status'],
                                    'paid' => $company['allocated'],
                                    'total' => $company['billed'],
                                ])
                            </td>
                            <td class="text-nowrap">
                                @if($company['customer_id'])
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('finance.customer-ledger.index', ['customer_id' => $company['customer_id']]) }}">Ledger</a>
                                @else
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('finance.customer-ledger.index', ['q' => $company['name']]) }}">Ledger</a>
                                @endif
                                @if($canRecordPayment && $company['record_invoice_id'])
                                    @php
                                        $openInvoices = collect($company['invoices'])
                                            ->filter(fn (array $invoice): bool => $invoice['outstanding'] > 0)
                                            ->map(fn (array $invoice): array => [
                                                'id' => $invoice['id'],
                                                'number' => $invoice['number'],
                                                'outstanding' => number_format($invoice['outstanding'], 2, '.', ''),
                                                'customer_id' => $invoice['customer_id'],
                                            ])
                                            ->values();
                                        $openInvoicesId = 'record-payment-open-'.$loop->index;
                                    @endphp
                                    @include('finance.partials.record-payment-button', [
                                        'scope' => 'company',
                                        'companyName' => $company['name'],
                                        'openInvoicesId' => $openInvoicesId,
                                        'customerId' => $company['customer_id'],
                                    ])
                                    <script type="application/json" id="{{ $openInvoicesId }}">@json($openInvoices)</script>
                                @endif
                            </td>
                        </tr>
                        <tr data-company-invoices="{{ $company['key'] }}">
                            <td colspan="7" class="p-0 border-0">
                                <details class="px-3 py-2">
                                    <summary class="small">Expand / Invoices</summary>
                                    <table class="table table-sm mb-0 mt-2">
                                        <thead>
                                            <tr>
                                                <th>Invoice #</th>
                                                <th>Date</th>
                                                <th>Channel</th>
                                                <th>GSTIN</th>
                                                <th class="text-end">Value</th>
                                                <th class="text-end">Allocated</th>
                                                <th class="text-end">Outstanding</th>
                                                <th>Status</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($company['invoices'] as $invoice)
                                                <tr>
                                                    <td><a href="{{ route('finance.invoices.show', $invoice['id']) }}">{{ $invoice['number'] }}</a></td>
                                                    <td class="text-nowrap">{{ $invoice['date'] }}</td>
                                                    <td>{{ $invoice['channel'] }}</td>
                                                    <td>{{ $invoice['gstin'] }}</td>
                                                    <td class="text-end text-nowrap">{{ $money($invoice['value']) }}</td>
                                                    <td class="text-end text-nowrap">{{ $money($invoice['allocated']) }}</td>
                                                    <td class="text-end text-nowrap">{{ $money($invoice['outstanding']) }}</td>
                                                    <td>
                                                        @include('finance.partials.payment-status-dot', [
                                                            'status' => $invoice['status'],
                                                            'paid' => $invoice['allocated'],
                                                            'total' => $invoice['value'],
                                                        ])
                                                    </td>
                                                    <td class="text-end">
                                                        @if($canRecordPayment && $invoice['outstanding'] > 0)
                                                            @include('finance.partials.record-payment-button', [
                                                                'scope' => 'invoice',
                                                                'companyName' => $company['name'],
                                                                'invoiceId' => $invoice['id'],
                                                                'customerId' => $invoice['customer_id'],
                                                                'invoiceNumber' => $invoice['number'],
                                                                'outstanding' => number_format($invoice['outstanding'], 2, '.', ''),
                                                            ])
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted p-4">No receivables match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($companies->hasPages())
            <div class="card-body border-top">{{ $companies->links() }}</div>
        @endif
    </div>

    @if($canRecordPayment)
        @include('finance.partials.record-payment-modal')
    @endif

    <style>
        .finance-pay-dot {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            vertical-align: middle;
        }
        .finance-pay-dot--paid { background: #16a34a; }
        .finance-pay-dot--partial { background: #d97706; }
        .finance-pay-dot--unpaid { background: #dc2626; }
        .finance-record-payment-btn {
            width: 28px;
            height: 28px;
            padding: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            vertical-align: middle;
        }
    </style>
@endsection
