@extends('layouts.app')

@section('title', 'POS sales')

@section('content')
    <div class="mb-4 d-flex justify-content-between flex-wrap gap-2">
        <div>
            <p class="text-muted small text-uppercase fw-semibold mb-1">POS</p>
            <h1 class="h3 mb-1">Sale history</h1>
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
                        <th>Sale</th>
                        <th class="text-nowrap">Invoice Date</th>
                        <th>Invoice</th>
                        <th>Customer</th>
                        <th>Branch</th>
                        <th class="text-nowrap">Total</th>
                        <th>Status</th>
                        <th class="text-nowrap" title="P = Paid · PP = Partial Paid · U = Unpaid">Payment</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sales as $sale)
                        @php($badge = $paymentBadges[$sale->id])
                        <tr>
                            <td class="text-nowrap"><a href="{{ route('pos.sales.show', $sale) }}">{{ $sale->sale_no }}</a></td>
                            <td class="text-nowrap">{{ $badge['invoice_date'] }}</td>
                            <td class="text-nowrap">{{ $sale->statutoryInvoice?->invoice_number ?: '—' }}</td>
                            <td>{{ $sale->displayBuyerName() }} · {{ $sale->customer?->phone }}</td>
                            <td class="text-nowrap">{{ $sale->branch?->code }}</td>
                            <td class="text-nowrap">{{ number_format((float) $sale->total, 2) }}</td>
                            <td class="text-nowrap">{{ $sale->status->label() }}</td>
                            <td class="text-nowrap">
                                @if($badge['state'] === \App\Support\Inventory\PosSaleFinancePaymentBadge::STATE_NONE)
                                    <span class="text-muted pos-sale-pay pos-sale-pay--none">—</span>
                                @else
                                    <span class="pos-sale-pay pos-sale-pay--{{ $badge['tone'] }}" title="{{ $badge['tooltip'] }}">
                                        <span class="pos-sale-pay__dot" aria-hidden="true"></span>
                                        <span class="pos-sale-pay__code">{{ $badge['code'] }}</span>
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-muted p-4">No POS sales yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $sales->links() }}</div>

    <style>
        .pos-sales-history { font-size: 0.875rem; }
        .pos-sale-pay {
            display: inline-flex;
            align-items: center;
            gap: 0.28rem;
            min-height: 1.25rem;
            padding: 0 0.4rem 0 0.28rem;
            border-radius: 999px;
            border: 1px solid transparent;
            font-size: 0.75rem;
            font-weight: 700;
            line-height: 1;
            letter-spacing: 0.01em;
        }
        .pos-sale-pay__dot {
            width: 0.45rem;
            height: 0.45rem;
            border-radius: 50%;
            flex: 0 0 auto;
        }
        .pos-sale-pay--paid { color: #146c43; background: #e8f6ee; border-color: #b7e4c7; }
        .pos-sale-pay--paid .pos-sale-pay__dot { background: #198754; }
        .pos-sale-pay--partial { color: #9a3412; background: #fff4e8; border-color: #fdba74; }
        .pos-sale-pay--partial .pos-sale-pay__dot { background: #f97316; }
        .pos-sale-pay--unpaid { color: #b02a37; background: #fdecee; border-color: #f5c2c7; }
        .pos-sale-pay--unpaid .pos-sale-pay__dot { background: #dc3545; }
    </style>
@endsection
