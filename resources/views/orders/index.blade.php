@extends('layouts.app')

@section('title', 'Orders')

@section('content')
    @include('commerce.partials.list-polish-styles')

    <div class="commerce-list-page">
    @include('commerce.partials.workspace-nav', ['active' => 'orders'])

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="d-flex flex-wrap align-items-baseline gap-2">
            <h1 class="commerce-list-title mb-0">Orders</h1>
            <span class="text-muted small">Order records and device details</span>
        </div>
        @can('create', App\Models\Order::class)
            <a href="{{ route('orders.create') }}" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-lg me-1"></i> Create Order
            </a>
        @endcan
    </div>

    <form method="GET" action="{{ route('orders.index') }}" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
        <input type="text" name="order_id" id="filter_order_id" class="form-control form-control-sm"
               value="{{ $filters['order_id'] ?? '' }}" placeholder="Order ID" aria-label="Order ID">
        <input type="text" name="serial_number" id="filter_serial_number" class="form-control form-control-sm"
               value="{{ $filters['serial_number'] ?? '' }}" placeholder="Serial Number" aria-label="Serial Number">
        <input type="text" name="customer_name" id="filter_customer_name" class="form-control form-control-sm"
               value="{{ $filters['customer_name'] ?? '' }}" placeholder="Customer Name" aria-label="Customer Name">
        <input type="text" name="transaction_id" id="filter_transaction_id" class="form-control form-control-sm"
               value="{{ $filters['transaction_id'] ?? '' }}" placeholder="Service Reference" aria-label="Service Reference">
        <button type="submit" class="btn btn-primary btn-sm">
            <i class="bi bi-search me-1"></i> Search
        </button>
        <a href="{{ route('orders.index') }}" class="btn btn-outline-secondary btn-sm">Clear</a>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            @if($orders->isEmpty())
                <div class="p-4 text-center text-muted">
                    No orders found.
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Order ID</th>
                                <th>Serial Number</th>
                                <th>Product</th>
                                <th>Customer</th>
                                <th>Status</th>
                                <th class="text-center">Incidents</th>
                                <th class="text-center">Refunds</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($orders as $order)
                                <tr>
                                    <td class="font-monospace fw-semibold">
                                        <a href="{{ route('orders.show', $order) }}" class="text-decoration-none">
                                            {{ $order->order_id }}
                                        </a>
                                    </td>
                                    <td class="font-monospace">{{ $order->serial_number }}</td>
                                    <td>
                                        <div>{{ $order->product_name }}</div>
                                        <small class="text-muted">{{ $order->device_model }}</small>
                                    </td>
                                    <td>{{ $order->customer_name ?: '—' }}</td>
                                    <td>
                                        <span @class([
                                            'badge rounded-pill',
                                            'bg-success-subtle text-success-emphasis' => $order->status === \App\Enums\OrderStatus::Active,
                                            'bg-secondary-subtle text-secondary-emphasis' => $order->status === \App\Enums\OrderStatus::Closed,
                                        ])>
                                            {{ $order->status->label() }}
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <span @class([
                                            'badge rounded-pill commerce-count-badge',
                                            'bg-warning-subtle text-warning-emphasis' => $order->incidents_count > 0,
                                            'bg-light text-muted' => $order->incidents_count < 1,
                                        ])>{{ $order->incidents_count }}</span>
                                    </td>
                                    <td class="text-center">
                                        <span @class([
                                            'badge rounded-pill commerce-count-badge',
                                            'bg-danger-subtle text-danger-emphasis' => $order->refund_requests_count > 0,
                                            'bg-light text-muted' => $order->refund_requests_count < 1,
                                        ])>{{ $order->refund_requests_count }}</span>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1">
                                            <a href="{{ route('orders.show', $order) }}" class="btn btn-outline-primary btn-sm commerce-icon-btn" title="View" aria-label="View order {{ $order->order_id }}">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                            @can('update', $order)
                                                <a href="{{ route('orders.edit', $order) }}" class="btn btn-outline-secondary btn-sm commerce-icon-btn" title="Edit" aria-label="Edit order {{ $order->order_id }}">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
        @if($orders->hasPages())
            <div class="card-footer bg-white py-2">
                {{ $orders->links() }}
            </div>
        @endif
    </div>
    </div>
@endsection

@push('vite')
    @vite('resources/js/pages/orders.js')
@endpush
