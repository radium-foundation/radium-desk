@extends('layouts.app')

@section('title', 'Customer Ledger')

@section('content')
    @php
        $money = fn (float $amount): string => '₹'.number_format($amount, 2, '.', ',');
    @endphp

    <div class="mb-4">
        <h1 class="h3 mb-1">Customer Ledger</h1>
        <p class="text-muted mb-0">
            Indian financial year, April–March IST.
            Issued Desk POS product and Desk Service invoices are debits.
            Finance customer payments are credits (full receipt, including advance).
            @if($customer)
                {{ $customer->name }}
                @if($customer->phone) · {{ $customer->phone }} @endif
                @if($customer->gstin) · {{ $customer->gstin }} @endif
            @endif
        </p>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'customer_ledger'])

    <form method="GET" action="{{ route('finance.customer-ledger.index') }}" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <div style="flex: 1 1 14rem; min-width: 12rem;">
            <label class="form-label small text-muted mb-1" for="ledger-q">Search customer</label>
            <input id="ledger-q" type="text" name="q" class="form-control" placeholder="Name, phone, or GSTIN" value="{{ $filters['q'] }}">
        </div>
        <div style="flex: 2 1 18rem; min-width: 14rem;">
            <label class="form-label small text-muted mb-1" for="ledger-customer">Company / Customer</label>
            <select id="ledger-customer" name="customer_id" class="form-select" onchange="this.form.submit()">
                <option value="">Select a customer</option>
                @foreach($customers as $option)
                    <option value="{{ $option->id }}" @selected((int) ($filters['customer_id'] ?? 0) === (int) $option->id)>
                        {{ $option->name }} · {{ $option->phone }}@if($option->gstin) · {{ $option->gstin }}@endif
                    </option>
                @endforeach
            </select>
        </div>
        <div style="flex: 0 1 10rem; min-width: 8rem;">
            <label class="form-label small text-muted mb-1" for="ledger-fy">Financial year</label>
            <select id="ledger-fy" name="fy" class="form-select" onchange="this.form.submit()">
                @foreach($financialYears as $year)
                    <option value="{{ $year }}" @selected($filters['fy'] === $year)>{{ $year === 'all' ? 'All years' : $year }}</option>
                @endforeach
            </select>
        </div>
        <div style="flex: 0 1 11rem; min-width: 9rem;">
            <label class="form-label small text-muted mb-1" for="ledger-channel">Channel</label>
            <select id="ledger-channel" name="channel" class="form-select" onchange="this.form.submit()">
                <option value="all" @selected($filters['channel'] === 'all')>All</option>
                <option value="desk_pos" @selected($filters['channel'] === 'desk_pos')>POS Products</option>
                <option value="desk_service" @selected($filters['channel'] === 'desk_service')>POS Services</option>
            </select>
        </div>
        <div class="px-3">
            <button class="btn btn-outline-secondary px-3">Filter</button>
        </div>
    </form>

    @if($customer === null)
        <div class="card border-0 shadow-sm">
            <div class="card-body text-muted">Search by name, phone, or GSTIN, then choose a company or customer.</div>
        </div>
    @else
        @php
            $ledgerReturnTo = request()->getRequestUri();
            if (! \App\Support\Finance\FinanceReturnTo::isSafe($ledgerReturnTo)) {
                $ledgerReturnTo = route('finance.customer-ledger.index', ['customer_id' => $customer->id]);
            }
            $ledgerOpenInvoicesId = 'ledger-open-invoices-'.$customer->id;
            $ledgerOpenInvoicesJson = collect($statement['open_invoices'] ?? [])
                ->map(fn (array $invoice): array => [
                    'id' => $invoice['id'],
                    'number' => $invoice['number'],
                    'outstanding' => number_format((float) $invoice['outstanding'], 2, '.', ''),
                    'customer_id' => $invoice['customer_id'],
                ])
                ->values();
        @endphp
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            @if($canRecordPayment && ($statement['open_invoices'] ?? []) !== [])
                @include('finance.partials.record-payment-button', [
                    'scope' => 'company',
                    'companyName' => $customer->name,
                    'openInvoicesId' => $ledgerOpenInvoicesId,
                    'customerId' => $customer->id,
                    'compactLabel' => 'Record lump-sum / advance',
                ])
            @endif
            @if($canRecordPayment && ($statement['open_invoices'] ?? []) !== [])
                @push('scripts')
                    <script type="application/json" id="{{ $ledgerOpenInvoicesId }}">@json($ledgerOpenInvoicesJson)</script>
                @endpush
            @endif
            @if(($statement['available_advance'] ?? 0) > 0)
                <span class="badge rounded-pill text-bg-success-subtle border border-success-subtle text-success-emphasis">
                    Available advance credit: {{ $money((float) $statement['available_advance']) }}
                </span>
            @endif
            <a class="btn btn-sm btn-outline-secondary ms-auto" href="{{ route('finance.customer-ledger.export', $filters) }}">Export CSV</a>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Opening Balance</div>
                        <div class="fw-semibold" data-ledger-opening>{{ $money($statement['opening']) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Total Billed (Dr)</div>
                        <div class="fw-semibold" data-ledger-billed>{{ $money($statement['billed']) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Total Received (Cr)</div>
                        <div class="fw-semibold" data-ledger-received>{{ $money($statement['received']) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Closing Balance (Outstanding)</div>
                        <div class="fw-semibold" data-ledger-closing>{{ $money($statement['closing']) }}</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 customer-ledger">
                    <thead>
                        <tr>
                            <th>Date (IST)</th>
                            <th>Voucher / Invoice #</th>
                            <th>Type</th>
                            <th>Reference / Method</th>
                            <th class="text-end">Debit (₹)</th>
                            <th class="text-end">Credit (₹)</th>
                            <th class="text-end">Running Balance (₹)</th>
                            <th>Payment</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr data-ledger-entry="opening">
                            <td class="text-nowrap">{{ $filters['fy'] === 'all' ? '—' : '01 Apr '.substr($filters['fy'], 0, 4) }}</td>
                            <td>Opening Balance</td>
                            <td>Opening Balance</td>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td class="text-end text-nowrap" data-ledger-running>{{ $money($statement['opening']) }}</td>
                            <td></td>
                            <td></td>
                        </tr>
                        @forelse($statement['entries'] as $entry)
                            <tr data-ledger-entry="{{ $entry['type'] }}" data-ledger-voucher="{{ $entry['voucher'] }}">
                                <td class="text-nowrap">{{ $entry['date_label'] }}</td>
                                <td class="text-nowrap">
                                    @if($entry['url'])
                                        <a href="{{ $entry['url'] }}">{{ $entry['voucher'] }}</a>
                                    @else
                                        {{ $entry['voucher'] }}
                                    @endif
                                </td>
                                <td class="text-nowrap">{{ $entry['type'] }}</td>
                                <td>{{ $entry['reference'] }}</td>
                                <td class="text-end text-nowrap">{{ $entry['debit'] > 0 ? $money($entry['debit']) : '' }}</td>
                                <td class="text-end text-nowrap">{{ $entry['credit'] > 0 ? $money($entry['credit']) : '' }}</td>
                                <td class="text-end text-nowrap" data-ledger-running>{{ $money($entry['running']) }}</td>
                                <td class="text-nowrap">
                                    @if($entry['payment_tone'] === 'none')
                                        <span class="customer-ledger-dot customer-ledger-dot--none" aria-hidden="true"></span>
                                    @else
                                        <span class="customer-ledger-dot customer-ledger-dot--{{ $entry['payment_tone'] }}" title="{{ $entry['payment_label'] }}" aria-label="{{ $entry['payment_label'] }}"></span>
                                    @endif
                                </td>
                                <td class="text-nowrap">
                                    @if($canRecordPayment && $entry['recordable'] && $entry['invoice_id'])
                                        @include('finance.partials.record-payment-button', [
                                            'scope' => 'invoice',
                                            'companyName' => $customer->name,
                                            'invoiceId' => $entry['invoice_id'],
                                            'customerId' => $customer->id,
                                            'invoiceNumber' => $entry['voucher'],
                                            'outstanding' => number_format((float) ($entry['outstanding'] ?? 0), 2, '.', ''),
                                        ])
                                        @if(($statement['available_advance'] ?? 0) > 0)
                                            @include('finance.partials.apply-advance-button', [
                                                'customerId' => $customer->id,
                                                'invoiceId' => $entry['invoice_id'],
                                                'returnTo' => $ledgerReturnTo,
                                            ])
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @empty
                        @endforelse
                        <tr data-ledger-entry="closing">
                            <td></td>
                            <td>Closing Balance</td>
                            <td>Closing Balance</td>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td class="text-end text-nowrap" data-ledger-running>{{ $money($statement['closing']) }}</td>
                            <td></td>
                            <td></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if($canRecordPayment)
        @include('finance.partials.record-payment-modal')
    @endif

    <style>
        .customer-ledger { font-size: 0.875rem; }
        .customer-ledger-dot {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            vertical-align: middle;
        }
        .customer-ledger-dot--paid { background: #16a34a; }
        .customer-ledger-dot--partial { background: #d97706; }
        .customer-ledger-dot--unpaid { background: #dc2626; }
        .customer-ledger-dot--none { background: transparent; }
        .finance-record-payment-btn,
        .finance-apply-advance-btn {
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
