@extends('layouts.app')

@section('title', 'Customer / WhatsApp UPI requests')

@section('content')
    @php
        use App\Enums\UpiPaymentRequestStatus;

        $activeStatus = $filters['status'] ?? 'pending';
        $count = fn (string $status): int => (int) ($statusCounts[$status] ?? 0);
        $tab = fn (string $status, string $label) => route('pos.upi.customer-requests.index', array_filter([
            'status' => $status,
            'q' => $filters['q'] ?? null,
        ]));
    @endphp
    <div class="mb-4">
        <p class="text-muted small text-uppercase fw-semibold mb-1">POS</p>
        <h1 class="h3 mb-1">Customer / WhatsApp UPI requests</h1>
        <p class="text-muted mb-0">Verify UPI credits from Customer 360 and WhatsApp Inbox QR sends. QR delivery is not payment proof.</p>
    </div>
    @include('pos.partials.workspace-nav', ['active' => 'upi-customer-requests'])

    <ul class="nav nav-pills flex-wrap gap-2 mb-3">
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $activeStatus === 'pending']) href="{{ $tab('pending', 'Pending') }}">Pending ({{ $count('pending') }})</a>
        </li>
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $activeStatus === 'verified']) href="{{ $tab('verified', 'Verified') }}">Verified ({{ $count('verified') }})</a>
        </li>
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $activeStatus === 'expired']) href="{{ $tab('expired', 'Expired') }}">Expired ({{ $count('expired') }})</a>
        </li>
        <li class="nav-item">
            <a @class(['nav-link', 'active' => $activeStatus === 'cancelled']) href="{{ $tab('cancelled', 'Cancelled') }}">Cancelled ({{ $count('cancelled') }})</a>
        </li>
    </ul>

    <form method="GET" class="row g-2 mb-3">
        <input type="hidden" name="status" value="{{ $activeStatus }}">
        <div class="col-md-8">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control" placeholder="Reference, TR, UTR, customer">
        </div>
        <div class="col-md-2">
            <button class="btn btn-outline-secondary w-100">Search</button>
        </div>
    </form>

    <div class="vstack gap-3">
        @forelse($paymentRequests as $paymentRequest)
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <div>
                            <span class="font-monospace fw-semibold">{{ $paymentRequest->public_ref }}</span>
                            <span class="badge {{ $paymentRequest->status->badgeClass() }} ms-2">{{ $paymentRequest->status->label() }}</span>
                            @if($paymentRequest->verifier_ping_badge)
                                <span class="badge bg-success-subtle text-success border ms-1">{{ $paymentRequest->verifier_ping_badge }}</span>
                            @endif
                        </div>
                        <div class="fs-5 fw-semibold">₹{{ number_format((float) $paymentRequest->amount, 2) }}</div>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-md-4">
                            <div class="text-muted">Customer</div>
                            <div>{{ $paymentRequest->customer_name }} · {{ $paymentRequest->customer_phone }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="text-muted">Order</div>
                            @if($paymentRequest->order)
                                <a href="{{ route('dashboard', ['q' => $paymentRequest->order->order_id]) }}">{{ $paymentRequest->order->order_id }}</a>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </div>
                        <div class="col-md-3">
                            <div class="text-muted">Sent by</div>
                            <div>{{ $paymentRequest->createdBy?->name ?? '—' }}</div>
                        </div>
                        <div class="col-md-2">
                            <div class="text-muted">Created</div>
                            <div>{{ $paymentRequest->created_at?->timezone(config('app.timezone'))->format('d M H:i') }}</div>
                        </div>
                    </div>
                    @if($paymentRequest->note)
                        <div class="small text-muted mt-2">Note: {{ $paymentRequest->note }}</div>
                    @endif
                    @if($paymentRequest->verifier_ping_utr_hint)
                        <div class="small text-muted mt-1">Agent UTR hint: <span class="font-monospace">{{ $paymentRequest->verifier_ping_utr_hint }}</span></div>
                    @endif

                    @if($paymentRequest->status === UpiPaymentRequestStatus::Pending)
                        <hr class="my-3">
                        <form method="POST" action="{{ route('pos.upi.customer-requests.verify', $paymentRequest) }}" class="row g-3 align-items-end" data-once-submit>
                            @csrf
                            <div class="col-md-3">
                                <label class="form-label">UTR / bank reference</label>
                                <input type="text" name="utr" class="form-control font-monospace" required maxlength="64" value="{{ old('utr', $paymentRequest->verifier_ping_utr_hint) }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Amount in bank</label>
                                <input type="number" step="0.01" min="0.01" name="confirmed_amount" class="form-control" required value="{{ old('confirmed_amount', $paymentRequest->amount) }}">
                            </div>
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="bank_checked" value="1" id="bank_checked_{{ $paymentRequest->id }}" required>
                                    <label class="form-check-label" for="bank_checked_{{ $paymentRequest->id }}">I checked the live bank statement</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="credit_radium_money_wallet" value="1" id="wallet_credit_{{ $paymentRequest->id }}" checked>
                                    <label class="form-check-label" for="wallet_credit_{{ $paymentRequest->id }}">Credit verified amount to Customer's Radium Money Wallet</label>
                                </div>
                            </div>
                            <div class="col-md-3 d-flex gap-2">
                                <button type="submit" class="btn btn-success flex-grow-1">Verify &amp; Credit</button>
                                <a href="{{ route('pos.upi.customer-requests.show', $paymentRequest) }}" class="btn btn-outline-secondary">Open</a>
                            </div>
                        </form>
                    @else
                        <div class="mt-3">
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
@endsection