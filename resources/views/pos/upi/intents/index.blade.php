@extends('layouts.app')

@section('title', 'UPI pending payments')

@section('content')
    @include('commerce.partials.list-polish-styles')

    <div class="commerce-list-page">
    @include('pos.partials.workspace-nav', ['active' => 'upi'])
    @include('inventory.partials.branch-scope-empty')

    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
        <h1 class="commerce-list-title mb-0">UPI pending payments</h1>
        <span class="text-muted small">Unpaid UPI intents stay here if the browser closes. A displayed QR is not payment confirmation.</span>
    </div>

    @php
        $intentFiltersActive = filled($filters['q'] ?? null)
            || (($filters['status'] ?? 'pending') !== 'pending');
    @endphp
    <form method="GET" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control form-control-sm" placeholder="Reference, TR, customer" aria-label="Search">
        <select name="status" class="form-select form-select-sm" aria-label="Status">
            <option value="pending" @selected(($filters['status'] ?? 'pending') === 'pending')>Pending</option>
            <option value="completed" @selected(($filters['status'] ?? '') === 'completed')>Completed</option>
            <option value="abandoned" @selected(($filters['status'] ?? '') === 'abandoned')>Abandoned</option>
            <option value="cancelled" @selected(($filters['status'] ?? '') === 'cancelled')>Cancelled</option>
        </select>
        <button class="btn btn-outline-secondary btn-sm">Search</button>
        @if($intentFiltersActive)
            <a href="{{ route('pos.upi.intents.index') }}" class="btn btn-link btn-sm text-decoration-none">Clear</a>
        @endif
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Customer</th>
                        <th>Account</th>
                        <th class="text-end">Amount</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($intents as $intent)
                        <tr>
                            <td>
                                <div class="fw-semibold font-monospace">{{ $intent->public_ref }}</div>
                                <div class="small text-muted font-monospace">{{ $intent->tr }}</div>
                            </td>
                            <td>
                                <div>{{ $intent->customer_name }}</div>
                                <div class="small text-muted">{{ $intent->customer_phone }}</div>
                            </td>
                            <td>{{ $intent->receivingAccountLabel() }}</td>
                            <td class="text-end font-monospace">₹{{ number_format((float) $intent->amount, 2) }}</td>
                            <td>
                                <span @class([
                                    'badge rounded-pill',
                                    'bg-warning-subtle text-warning-emphasis' => $intent->status === \App\Enums\PosPaymentIntentStatus::Pending,
                                    'bg-success-subtle text-success-emphasis' => $intent->status === \App\Enums\PosPaymentIntentStatus::Completed,
                                    'bg-secondary-subtle text-secondary-emphasis' => in_array($intent->status, [\App\Enums\PosPaymentIntentStatus::Abandoned, \App\Enums\PosPaymentIntentStatus::Cancelled], true),
                                ])>{{ $intent->status->label() }}</span>
                            </td>
                            <td class="small text-muted">{{ $intent->created_at?->timezone(config('app.timezone'))->format('d M Y H:i') }}</td>
                            <td class="text-end">
                                <a href="{{ route('pos.upi.intents.show', $intent) }}" class="btn btn-sm btn-outline-secondary">Open</a>
                                @if($canVerify && $intent->status === \App\Enums\PosPaymentIntentStatus::Pending)
                                    <a href="{{ route('pos.upi.payments.show', $intent) }}" class="btn btn-sm btn-outline-primary">Verify</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-muted">No UPI payments match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $intents->links() }}</div>
    </div>
@endsection
