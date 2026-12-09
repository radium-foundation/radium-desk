@extends('layouts.app')

@section('title', 'POS sales')

@section('content')
    <div class="mb-4 d-flex justify-content-between flex-wrap gap-2">
        <div>
            <p class="text-muted small text-uppercase fw-semibold mb-1">POS</p>
            <h1 class="h3 mb-1">Sale history</h1>
            <p class="text-muted small mb-0">Green = Paid · Orange = Partial · Red = Unpaid</p>
        </div>
        @if($canSell)
            <a href="{{ route('pos.counter.create') }}" class="btn btn-primary">New sale</a>
        @endif
    </div>
    @include('pos.partials.workspace-nav', ['active' => 'sales'])
    @include('inventory.partials.branch-scope-empty')

    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-4">
            <input type="text" name="q" class="form-control" placeholder="Sale, invoice, phone, name" value="{{ $filters['q'] ?? '' }}">
        </div>
        <div class="col-md-3">
            <select name="branch_id" class="form-select">
                <option value="">All branches</option>
                @foreach($branches as $branch)
                    <option value="{{ $branch->id }}" @selected((string) ($filters['branch_id'] ?? '') === (string) $branch->id)>{{ $branch->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select">
                <option value="">All statuses</option>
                @foreach(\App\Enums\InventorySaleStatus::cases() as $status)
                    <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <button class="btn btn-outline-secondary">Filter</button>
        </div>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 pos-sales-history">
                <thead>
                    <tr>
                        <th class="fw-normal text-muted small border-0" colspan="7">Green = Paid · Orange = Partial · Red = Unpaid</th>
                    </tr>
                    <tr>
                        <th>Sale</th>
                        <th class="text-nowrap">Invoice Date</th>
                        <th>Invoice</th>
                        <th>Customer</th>
                        <th>Branch</th>
                        <th class="text-nowrap">Total</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sales as $sale)
                        @php($badge = $paymentBadges[$sale->id])
                        <tr>
                            <td class="text-nowrap">
                                @if($badge['state'] === \App\Support\Inventory\PosSaleFinancePaymentBadge::STATE_NONE)
                                    <span class="pos-sale-pay-dot pos-sale-pay-dot--none" aria-hidden="true"></span>
                                @else
                                    <span class="pos-sale-pay-dot pos-sale-pay-dot--{{ $badge['tone'] }}" title="{{ $badge['tooltip'] }}" aria-label="{{ $badge['tooltip'] }}"></span>
                                @endif
                                <a href="{{ route('pos.sales.show', $sale) }}" class="text-primary">{{ $sale->sale_no }}</a>
                            </td>
                            <td class="text-nowrap">{{ $badge['invoice_date'] }}</td>
                            <td class="text-nowrap">{{ $sale->statutoryInvoice?->invoice_number ?: '—' }}</td>
                            <td>
                                @if($canViewCustomerLedger && $sale->customer_id)
                                    <a href="{{ route('finance.customer-ledger.index', ['customer_id' => $sale->customer_id]) }}">{{ $sale->displayBuyerName() }}</a>
                                    <span class="text-muted">· {{ $sale->customer?->phone }}</span>
                                    <a href="{{ route('finance.customer-ledger.index', ['customer_id' => $sale->customer_id]) }}" class="text-muted small ms-1">Ledger</a>
                                @else
                                    {{ $sale->displayBuyerName() }} · {{ $sale->customer?->phone }}
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $sale->branch?->code }}</td>
                            <td class="text-nowrap">{{ number_format((float) $sale->total, 2) }}</td>
                            <td class="text-nowrap">{{ $sale->status->label() }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted p-4">No POS sales yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $sales->links() }}</div>

    <style>
        .pos-sales-history { font-size: 0.875rem; }
        .pos-sale-pay-dot {
            display: inline-block;
            width: 9px;
            height: 9px;
            margin-right: 0.4rem;
            border-radius: 50%;
            vertical-align: middle;
        }
        .pos-sale-pay-dot--paid { background: #16a34a; }
        .pos-sale-pay-dot--partial { background: #d97706; }
        .pos-sale-pay-dot--unpaid { background: #dc2626; }
        .pos-sale-pay-dot--none { background: transparent; }
    </style>
@endsection
