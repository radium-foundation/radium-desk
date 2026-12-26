@extends('layouts.app')

@section('title', 'Purchase Orders')

@section('content')
    <div class="mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <p class="text-muted small text-uppercase fw-semibold mb-1">Purchasing</p>
            <h1 class="h3 mb-1">Purchase Orders</h1>
        </div>
        @can(\Database\Seeders\RolePermissionSeeder::PERMISSION_PURCHASE_CREATE)
            <a href="{{ route('purchasing.purchase-orders.create') }}" class="btn btn-primary">New PO</a>
        @endcan
    </div>

    @include('purchasing.partials.workspace-nav', ['active' => 'purchase_orders'])

    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-3"><input type="text" name="q" class="form-control" value="{{ $filters['q'] ?? '' }}" placeholder="PO number"></div>
        <div class="col-md-3">
            <select name="vendor_id" class="form-select">
                <option value="">All vendors</option>
                @foreach($vendors as $vendor)
                    <option value="{{ $vendor->id }}" @selected((string)($filters['vendor_id'] ?? '') === (string)$vendor->id)>{{ $vendor->business_name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <select name="status" class="form-select">
                <option value="">All statuses</option>
                @foreach(\App\Enums\PurchaseOrderStatus::cases() as $status)
                    <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-auto"><button class="btn btn-outline-secondary">Filter</button></div>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>PO</th>
                        <th>Vendor</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Invoice</th>
                        <th class="text-end">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($orders as $order)
                        @php
                            $poStatusBadge = match ($order->status) {
                                \App\Enums\PurchaseOrderStatus::Received, \App\Enums\PurchaseOrderStatus::Closed => 'bg-success-subtle text-success-emphasis border',
                                \App\Enums\PurchaseOrderStatus::Sent, \App\Enums\PurchaseOrderStatus::PartiallyReceived => 'bg-info-subtle text-info-emphasis border',
                                \App\Enums\PurchaseOrderStatus::Draft => 'bg-secondary-subtle text-secondary-emphasis border',
                                \App\Enums\PurchaseOrderStatus::Cancelled => 'bg-danger-subtle text-danger-emphasis border',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('purchasing.purchase-orders.show', $order) }}" class="fw-semibold text-decoration-none">
                                    {{ $order->po_number }}
                                </a>
                            </td>
                            <td>{{ $order->vendor->business_name }}</td>
                            <td>{{ $order->po_date->format('Y-m-d') }}</td>
                            <td>
                                <span class="badge {{ $poStatusBadge }}">{{ $order->status->label() }}</span>
                            </td>
                            <td>
                                @if($order->supplier_invoices_count > 0)
                                    <a href="{{ route('purchasing.purchase-orders.show', [$order, 'tab' => 'payments']) }}" class="badge bg-success-subtle text-success-emphasis border text-decoration-none">
                                        @if($order->supplier_invoices_count > 1)
                                            Recorded ({{ $order->supplier_invoices_count }})
                                        @else
                                            Recorded
                                        @endif
                                    </a>
                                @elseif(! in_array($order->status->value, ['draft', 'cancelled'], true))
                                    <span class="badge text-bg-warning text-dark">Pending</span>
                                    @can(\Database\Seeders\RolePermissionSeeder::PERMISSION_PURCHASE_INVOICE)
                                        <a href="{{ route('purchasing.supplier-invoices.create', $order) }}" class="btn btn-sm btn-outline-warning ms-1">Upload</a>
                                    @endcan
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-end">₹{{ number_format((float) $order->grand_total, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-muted p-4">No purchase orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $orders->links() }}</div>
@endsection