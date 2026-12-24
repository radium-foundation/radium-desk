@extends('layouts.app')

@section('title', 'Customer / WhatsApp UPI requests')

@section('content')
    <div class="mb-4">
        <p class="text-muted small text-uppercase fw-semibold mb-1">POS</p>
        <h1 class="h3 mb-1">Customer / WhatsApp UPI requests</h1>
        <p class="text-muted mb-0">Verify UPI credits from Customer 360 and WhatsApp Inbox QR sends. QR delivery is not payment proof.</p>
    </div>
    @include('pos.partials.workspace-nav', ['active' => 'upi-customer-requests'])

    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-6">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control" placeholder="Reference, TR, UTR, customer">
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select">
                <option value="pending" @selected(($filters['status'] ?? 'pending') === 'pending')>Pending</option>
                <option value="verified" @selected(($filters['status'] ?? '') === 'verified')>Verified</option>
                <option value="expired" @selected(($filters['status'] ?? '') === 'expired')>Expired</option>
                <option value="cancelled" @selected(($filters['status'] ?? '') === 'cancelled')>Cancelled</option>
            </select>
        </div>
        <div class="col-md-2">
            <button class="btn btn-outline-secondary w-100">Search</button>
        </div>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead>
                <tr>
                    <th>Reference</th>
                    <th>Customer</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @forelse($paymentRequests as $paymentRequest)
                    <tr>
                        <td class="font-monospace">{{ $paymentRequest->public_ref }}</td>
                        <td>
                            <div>{{ $paymentRequest->customer_name }}</div>
                            <div class="small text-muted">{{ $paymentRequest->customer_phone }}</div>
                        </td>
                        <td>{{ number_format((float) $paymentRequest->amount, 2) }} {{ $paymentRequest->currency }}</td>
                        <td><span class="badge {{ $paymentRequest->status->badgeClass() }}">{{ $paymentRequest->status->label() }}</span></td>
                        <td class="small text-muted">{{ $paymentRequest->created_at?->timezone(config('app.timezone'))->format('d M Y H:i') }}</td>
                        <td class="text-end">
                            <a href="{{ route('pos.upi.customer-requests.show', $paymentRequest) }}" class="btn btn-sm btn-outline-primary">Open</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-muted text-center py-4">No UPI payment requests match these filters.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $paymentRequests->links() }}</div>
@endsection