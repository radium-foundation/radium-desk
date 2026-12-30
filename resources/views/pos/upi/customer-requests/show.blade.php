@extends('layouts.app')

@section('title', 'Verify '.$paymentRequest->public_ref)

@section('content')
    <div class="mb-4 d-flex justify-content-between flex-wrap gap-2">
        <div>
            <p class="text-muted small text-uppercase fw-semibold mb-1">POS</p>
            <h1 class="h3 mb-1">{{ $paymentRequest->public_ref }}</h1>
            <p class="text-muted mb-0">{{ $paymentRequest->status->label() }} · Customer / WhatsApp UPI</p>
        </div>
        <a href="{{ route('pos.upi.customer-requests.index') }}" class="btn btn-outline-secondary">All customer UPI requests</a>
    </div>
    @include('pos.partials.workspace-nav', ['active' => 'upi-customer-requests'])

    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <div class="alert alert-warning">
        Sending or displaying a QR does not confirm payment. Verify only after checking the live bank account.
    </div>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h2 class="h6 text-muted">Request</h2>
                    <div class="fs-4 fw-semibold">{{ number_format((float) $paymentRequest->amount, 2) }} {{ $paymentRequest->currency }}</div>
                    <div class="mt-2">{{ $paymentRequest->receivingAccountLabel() }}</div>
                    <div class="small text-muted font-monospace">{{ $paymentRequest->vpa_snapshot }}</div>
                    <div class="mt-3">
                        <div>{{ $paymentRequest->customer_name }}</div>
                        <div>{{ $paymentRequest->customer_phone }}</div>
                    </div>
                    @if($paymentRequest->order)
                        <div class="small text-muted mt-2">Order <a href="{{ route('dashboard', ['q' => $paymentRequest->order->order_id]) }}">{{ $paymentRequest->order->order_id }}</a></div>
                    @endif
                    @if($paymentRequest->note)
                        <div class="small text-muted mt-2">{{ $paymentRequest->note }}</div>
                    @endif
                    <div class="small text-muted mt-2">TR {{ $paymentRequest->tr }}</div>
                    <div class="small text-muted">Created {{ $paymentRequest->created_at?->timezone(config('app.timezone'))->format('d M Y H:i') }}</div>
                    @if($pingMeta)
                        <div class="small text-success mt-2">Agent ping · {{ $pingMeta['pinged_by_name'] ?? 'Agent' }}
                            @if(! empty($pingMeta['utr_hint'])) · UTR hint {{ $pingMeta['utr_hint'] }} @endif
                        </div>
                    @endif
                    @if($paymentRequest->verified_at)
                        <div class="mt-3 text-success">Verified {{ $paymentRequest->verified_at->timezone(config('app.timezone'))->format('d M Y H:i') }}
                            @if($paymentRequest->utr) · UTR {{ $paymentRequest->utr }} @endif
                        </div>
                    @endif
                    @if($walletCredit)
                        <div class="badge bg-success mt-2">Credited ₹{{ number_format((float) $walletCredit->amount, 2) }} to Radium Money</div>
                    @elseif($paymentRequest->status === \App\Enums\UpiPaymentRequestStatus::Verified)
                        <div class="badge bg-light text-dark border mt-2">Verified without wallet credit</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            @if(in_array($paymentRequest->status, [\App\Enums\UpiPaymentRequestStatus::Pending, \App\Enums\UpiPaymentRequestStatus::Expired], true))
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-body">
                        <h2 class="h6">Bank verification</h2>
                        @if($paymentRequest->status === \App\Enums\UpiPaymentRequestStatus::Expired)
                            <p class="text-muted small">This QR request expired, but you can still verify it if the payment is confirmed in the live bank account.</p>
                        @endif
                        <form method="POST" action="{{ route('pos.upi.customer-requests.verify', $paymentRequest) }}" data-once-submit>
                            @csrf
                            <div class="mb-3">
                                <label class="form-label" for="confirmed_amount">Amount seen in the bank</label>
                                <input type="number" step="0.01" min="0.01" name="confirmed_amount" id="confirmed_amount" class="form-control" required value="{{ old('confirmed_amount', $paymentRequest->amount) }}">
                                @error('confirmed_amount')<div class="text-danger small">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="utr">UTR / bank reference</label>
                                <input type="text" name="utr" id="utr" class="form-control" required maxlength="64" value="{{ old('utr', is_array($pingMeta) ? ($pingMeta['utr_hint'] ?? '') : '') }}" autocomplete="off">
                                @error('utr')<div class="text-danger small">{{ $message }}</div>@enderror
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="bank_checked" value="1" id="bank_checked" required @checked(old('bank_checked'))>
                                <label class="form-check-label" for="bank_checked">I checked the live bank account for this credit.</label>
                                @error('bank_checked')<div class="text-danger small">{{ $message }}</div>@enderror
                            </div>
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="credit_radium_money_wallet" value="1" id="credit_radium_money_wallet" @checked(old('credit_radium_money_wallet', true))>
                                <label class="form-check-label" for="credit_radium_money_wallet">Credit verified amount to Customer's Radium Money Wallet</label>
                            </div>
                            @error('request')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                            @error('wallet')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                            <button class="btn btn-success" type="submit">Verify &amp; Credit</button>
                        </form>
                    </div>
                </div>
                @if($paymentRequest->status === \App\Enums\UpiPaymentRequestStatus::Pending)
                    <form method="POST" action="{{ route('pos.upi.customer-requests.cancel', $paymentRequest) }}" data-once-submit>
                        @csrf
                        <input type="hidden" name="reason" value="Cancelled from verification screen">
                        <button class="btn btn-outline-secondary">Cancel request</button>
                    </form>
                @endif
            @endif
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        document.querySelectorAll('form[data-once-submit]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }
                form.dataset.submitting = '1';
            });
        });
    </script>
@endpush