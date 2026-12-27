@extends('layouts.app')

@section('title', 'Customer / WhatsApp UPI requests')

@section('content')
    @include('commerce.partials.list-polish-styles')

    @php
        use App\Enums\UpiPaymentRequestStatus;

        $activeStatus = $filters['status'] ?? 'pending';
        $count = fn (string $status): int => (int) ($statusCounts[$status] ?? 0);
        $tab = fn (string $status, string $label) => route('pos.upi.customer-requests.index', array_filter([
            'status' => $status,
            'q' => $filters['q'] ?? null,
        ]));
        $requestFiltersActive = filled($filters['q'] ?? null);
    @endphp
    <div class="commerce-list-page">
    @include('pos.partials.workspace-nav', ['active' => 'upi-customer-requests'])

    <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
        <h1 class="commerce-list-title mb-0">Customer / WhatsApp UPI requests</h1>
        <span class="text-muted small">Verify UPI credits from Customer 360 and WhatsApp Inbox QR sends. QR delivery is not payment proof.</span>
    </div>

    <div class="btn-group btn-group-sm flex-wrap mb-3" role="tablist" aria-label="UPI request status">
        <a @class(['btn', $activeStatus === 'pending' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ $tab('pending', 'Pending') }}">Pending <span class="badge text-bg-light text-dark ms-1">{{ $count('pending') }}</span></a>
        <a @class(['btn', $activeStatus === 'verified' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ $tab('verified', 'Verified') }}">Verified <span class="badge text-bg-light text-dark ms-1">{{ $count('verified') }}</span></a>
        <a @class(['btn', $activeStatus === 'expired' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ $tab('expired', 'Expired') }}">Expired <span class="badge text-bg-light text-dark ms-1">{{ $count('expired') }}</span></a>
        <a @class(['btn', $activeStatus === 'cancelled' ? 'btn-primary' : 'btn-outline-secondary']) href="{{ $tab('cancelled', 'Cancelled') }}">Cancelled <span class="badge text-bg-light text-dark ms-1">{{ $count('cancelled') }}</span></a>
    </div>

    <form method="GET" class="commerce-filter-bar d-flex flex-wrap align-items-center gap-2 mb-3">
        <input type="hidden" name="status" value="{{ $activeStatus }}">
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control form-control-sm flex-grow-1" placeholder="Reference, TR, UTR, customer" aria-label="Search">
        <button class="btn btn-outline-secondary btn-sm">Search</button>
        @if($requestFiltersActive)
            <a href="{{ route('pos.upi.customer-requests.index', ['status' => $activeStatus]) }}" class="btn btn-link btn-sm text-decoration-none">Clear</a>
        @endif
    </form>

    <div class="vstack gap-2">
        @forelse($paymentRequests as $paymentRequest)
            <div class="card border-0 shadow-sm upi-request-card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <div>
                            <span class="font-monospace fw-semibold">{{ $paymentRequest->public_ref }}</span>
                            <span class="badge {{ $paymentRequest->status->badgeClass() }} ms-2">{{ $paymentRequest->status->label() }}</span>
                            @if($paymentRequest->verifier_ping_badge)
                                <span class="badge bg-success-subtle text-success border ms-1">{{ $paymentRequest->verifier_ping_badge }}</span>
                            @endif
                        </div>
                        <div class="fw-semibold font-monospace">₹{{ number_format((float) $paymentRequest->amount, 2) }}</div>
                    </div>
                    <div class="d-flex flex-wrap gap-3 upi-request-meta text-muted">
                        <span>Customer <span class="text-body">{{ $paymentRequest->customer_name }} · {{ $paymentRequest->customer_phone }}</span></span>
                        <span>Order
                            @if($paymentRequest->order)
                                <a href="{{ route('dashboard', ['q' => $paymentRequest->order->order_id]) }}">{{ $paymentRequest->order->order_id }}</a>
                            @else
                                —
                            @endif
                        </span>
                        <span>Sent by <span class="text-body">{{ $paymentRequest->createdBy?->name ?? '—' }}</span></span>
                        <span>Created <span class="text-body">{{ $paymentRequest->created_at?->timezone(config('app.timezone'))->format('d M H:i') }}</span></span>
                    </div>
                    @if($paymentRequest->note)
                        <div class="small text-muted mt-2">Note: {{ $paymentRequest->note }}</div>
                    @endif
                    @if($paymentRequest->verifier_ping_utr_hint)
                        <div class="small text-muted mt-1">Agent UTR hint: <span class="font-monospace">{{ $paymentRequest->verifier_ping_utr_hint }}</span></div>
                    @endif

                    @if($paymentRequest->status === UpiPaymentRequestStatus::Pending)
                        <hr class="my-2">
                        <form method="POST" action="{{ route('pos.upi.customer-requests.verify', $paymentRequest) }}" class="row g-2 align-items-end" data-once-submit>
                            @csrf
                            <div class="col-md-3">
                                <label class="form-label small mb-1">UTR / bank reference</label>
                                <input type="text" name="utr" class="form-control form-control-sm font-monospace" required maxlength="64" value="{{ old('utr', $paymentRequest->verifier_ping_utr_hint) }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small mb-1">Amount in bank</label>
                                <input type="number" step="0.01" min="0.01" name="confirmed_amount" class="form-control form-control-sm" required value="{{ old('confirmed_amount', $paymentRequest->amount) }}">
                            </div>
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="bank_checked" value="1" id="bank_checked_{{ $paymentRequest->id }}" required>
                                    <label class="form-check-label small" for="bank_checked_{{ $paymentRequest->id }}">I checked the live bank statement</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="credit_radium_money_wallet" value="1" id="wallet_credit_{{ $paymentRequest->id }}" checked>
                                    <label class="form-check-label small" for="wallet_credit_{{ $paymentRequest->id }}">Credit verified amount to Customer's Radium Money Wallet</label>
                                </div>
                            </div>
                            <div class="col-md-3 d-flex gap-2">
                                <button type="submit" class="btn btn-success btn-sm flex-grow-1">Verify &amp; Credit</button>
                                <a href="{{ route('pos.upi.customer-requests.show', $paymentRequest) }}" class="btn btn-outline-secondary btn-sm">Open</a>
                            </div>
                        </form>
                    @else
                        <div class="mt-2">
                            <a href="{{ route('pos.upi.customer-requests.show', $paymentRequest) }}" class="btn btn-sm btn-outline-primary">Open</a>
                        </div>
                    @endif
                </div>
            </div>
        @empty
            <div class="card border-0 shadow-sm">
                <div class="card-body text-muted text-center py-4">No UPI payment requests match these filters.</div>
            </div>
        @endforelse
    </div>

    <div class="mt-3">{{ $paymentRequests->links() }}</div>
    </div>
@endsection
