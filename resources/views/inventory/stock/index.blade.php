@extends('layouts.app')

@section('title', 'Stock')

@section('content')
    <div class="mb-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h1 class="h3 mb-1">Stock by branch</h1>
            <p class="text-muted mb-0">Available and reserved quantities. Serialised products also appear in Serials.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if($canStockIn)
                <a href="{{ route('inventory.stock.create') }}" class="btn btn-primary">Stock in</a>
            @endif
            @if($canReserve)
                <a href="{{ route('inventory.reservations.create') }}" class="btn btn-outline-secondary">Reserve</a>
            @endif
            @if($canAdjust)
                <a href="{{ route('inventory.adjustments.create') }}" class="btn btn-outline-secondary">Adjust</a>
            @endif
        </div>
    </div>

    @include('inventory.partials.workspace-nav', ['active' => 'stock'])

    @include('inventory.partials.branch-scope-empty')

    <div class="row g-3 mb-3" aria-label="Stock summary">
        @foreach([
            ['key' => 'sku_count', 'label' => 'Total SKUs'],
            ['key' => 'available_total', 'label' => 'Total Available'],
            ['key' => 'reserved_total', 'label' => 'Reserved'],
            ['key' => 'low_stock_count', 'label' => 'Low Stock'],
        ] as $card)
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100" data-stock-summary="{{ $card['key'] }}">
                    <div class="card-body py-3">
                        <div class="text-muted small mb-1">{{ $card['label'] }}</div>
                        <div class="fs-4 fw-semibold" style="font-variant-numeric: tabular-nums;">{{ number_format($summary[$card['key']]) }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <form method="GET" class="row g-2 align-items-center mb-3">
        <div class="col-md-4">
            <label class="visually-hidden" for="stock-branch">Branch</label>
            <select id="stock-branch" name="branch_id" class="form-select" onchange="this.form.requestSubmit()">
                <option value="">All branches</option>
                @foreach($branches as $branch)
                    <option value="{{ $branch->id }}" @selected((string) ($filters['branch_id'] ?? '') === (string) $branch->id)>{{ $branch->displayName() }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-5">
            <label class="visually-hidden" for="stock-search">SKU or product name</label>
            <input
                type="search"
                id="stock-search"
                name="q"
                value="{{ $filters['q'] ?? '' }}"
                class="form-control"
                placeholder="Search SKU or product name"
                autocomplete="off"
                oninput="window.clearTimeout(this._stockSearch); this._stockSearch = window.setTimeout(() => this.form.requestSubmit(), 250)"
            >
        </div>
        <div class="col-md-3">
            <button class="btn btn-outline-secondary">Filter</button>
        </div>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Product ID</th>
                        <th>SKU</th>
                        <th>Product</th>
                        <th>Variant</th>
                        <th>Branch</th>
                        <th class="text-end">Available</th>
                        <th class="text-end">Reserved</th>
                        <th>Pack</th>
                        @if($canVerifyPackaging)
                            <th></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($balances as $balance)
                        @php($pack = $balance->product?->packaging)
                        <tr>
                            <td>{{ $balance->product?->id ?? '—' }}</td>
                            <td>{{ $balance->product?->sku ?? '—' }}</td>
                            <td>{{ $balance->product?->name ?? '—' }}</td>
                            <td>{{ $balance->variant?->name ?? '—' }}</td>
                            <td>{{ $balance->branch?->displayName() }}</td>
                            @php($available = (int) $balance->available_qty)
                            <td @class([
                                'text-end',
                                'text-danger fw-semibold' => $available === 0,
                                'text-warning-emphasis fw-semibold' => $available > 0 && $available <= $lowStockMax,
                            ]) style="font-variant-numeric: tabular-nums;">{{ $available }}</td>
                            <td class="text-end" style="font-variant-numeric: tabular-nums;">{{ (int) $balance->reserved_qty }}</td>
                            <td>
                                @if($pack)
                                    <span class="badge rounded-pill bg-success-subtle text-success-emphasis fw-semibold">Verified</span>
                                    <div class="small text-body-secondary mt-1">{{ $pack->compactPackLabel() }}</div>
                                @else
                                    <span class="text-muted">Not verified</span>
                                @endif
                            </td>
                            @if($canVerifyPackaging)
                                <td class="text-end">
                                    @if($balance->product)
                                        <a href="{{ route('inventory.stock.packaging.edit', array_filter(['product' => $balance->product] + $filters)) }}" class="btn btn-sm btn-outline-secondary">
                                            {{ $pack ? 'Edit pack' : 'Record pack' }}
                                        </a>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canVerifyPackaging ? 9 : 8 }}" class="text-muted p-4">{{ !empty($needsBranchAssignment) ? 'No branch assignment — stock for other locations is hidden.' : 'No stock recorded yet. Receive stock in to start.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $balances->links() }}</div>
@endsection
