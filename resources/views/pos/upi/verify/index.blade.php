@extends('layouts.app')

@section('title', 'Verify UPI payments')

@section('content')
    @include('commerce.partials.list-polish-styles')

    <div class="commerce-list-page">
    @include('pos.partials.workspace-nav', ['active' => 'upi-verify'])
    @include('inventory.partials.branch-scope-empty')

    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
        <h1 class="commerce-list-title mb-0">Verify UPI payments</h1>
        <span class="text-muted small">Check the live bank account, then enter the UTR. A QR is never confirmation.</span>
    </div>

    @php
        $verifyFiltersActive = filled($filters['q'] ?? null)
            || filled($filters['amount'] ?? null)
            || filled($filters['receiving_bank_account_id'] ?? null)
            || filled($filters['from'] ?? null)
            || filled($filters['to'] ?? null)
            || (($filters['status'] ?? 'pending') !== 'pending');
    @endphp
    <form method="GET" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control form-control-sm" placeholder="Reference, TR, UTR, customer" aria-label="Search">
        <input type="number" step="0.01" name="amount" value="{{ $filters['amount'] ?? '' }}" class="form-control form-control-sm" placeholder="Amount" aria-label="Amount">
        <select name="receiving_bank_account_id" class="form-select form-select-sm" aria-label="Receiving account">
            <option value="">All receiving accounts</option>
            @foreach($accounts as $account)
                <option value="{{ $account->id }}" @selected((string) ($filters['receiving_bank_account_id'] ?? '') === (string) $account->id)>
                    {{ $account->bank_name }} · {{ $account->last_four }}
                </option>
            @endforeach
        </select>
        <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="form-control form-control-sm" aria-label="From date">
        <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="form-control form-control-sm" aria-label="To date">
        <select name="status" class="form-select form-select-sm" aria-label="Status">
            <option value="pending" @selected(($filters['status'] ?? 'pending') === 'pending')>Pending</option>
            <option value="completed" @selected(($filters['status'] ?? '') === 'completed')>Completed</option>
            <option value="abandoned" @selected(($filters['status'] ?? '') === 'abandoned')>Abandoned</option>
            <option value="cancelled" @selected(($filters['status'] ?? '') === 'cancelled')>Cancelled</option>
        </select>
        <button class="btn btn-outline-secondary btn-sm">Search</button>
        @if($verifyFiltersActive)
            <a href="{{ route('pos.upi.payments.index') }}" class="btn btn-link btn-sm text-decoration-none">Clear</a>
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
                            <td class="small text-muted">{{ $intent->created_at?->timezone(config('app.timezone'))->format('d M Y H:i') }}</td>
                            <td class="text-end">
                                <a href="{{ route('pos.upi.payments.show', $intent) }}" class="btn btn-sm btn-primary">Verify</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-muted">No UPI payments match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $intents->links() }}</div>
    </div>
@endsection
