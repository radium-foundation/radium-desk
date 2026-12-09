@extends('layouts.app')

@section('title', 'Customer Payments')

@section('content')
    <div class="mb-4">
        <h1 class="h3 mb-1">Customer payments</h1>
        <p class="text-muted mb-0">Record inbound payments against Desk service or POS statutory invoices. POS checkout tender is not Finance payment evidence until recorded here.</p>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'payments'])

    @if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    @if($canRecord)
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h6">Record payment &amp; allocation</h2>
                <form method="GET" action="{{ route('finance.payments.index') }}" class="row g-2 mb-3" id="payment-invoice-search">
                    @if($selectedInvoice)
                        <input type="hidden" name="invoice_id" value="{{ $selectedInvoice->id }}">
                    @endif
                    <div class="col-md-6">
                        <label class="form-label" for="payment-invoice-search-input">Find invoice</label>
                        <div class="input-group">
                            <input
                                type="search"
                                name="q"
                                id="payment-invoice-search-input"
                                class="form-control"
                                value="{{ $invoiceQuery }}"
                                placeholder="Search invoice # or buyer name (e.g. INV-0767727)"
                            >
                            <button class="btn btn-outline-secondary" type="submit">Search</button>
                        </div>
                    </div>
                </form>
                <form method="POST" action="{{ route('finance.payments.store') }}" class="row g-3" id="finance-payment-form">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="col-md-6">
                        <label class="form-label" for="payment-invoice-select">Statutory invoice</label>
                        <select name="statutory_invoice_id" class="form-select" required id="payment-invoice-select">
                            <option value="">Select invoice</option>
                            @foreach($payableInvoices as $invoice)
                                <option value="{{ $invoice->id }}" @selected($selectedInvoice && $selectedInvoice->id === $invoice->id)>
                                    {{ $invoice->invoice_number }} — {{ $invoice->channel->label() }} — {{ $invoice->buyer_name }} — ₹{{ number_format((float) $invoice->invoice_value, 2) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Customer ID</label>
                        <input type="number" name="customer_id" class="form-control" required value="{{ old('customer_id', $selectedCustomerId) }}">
                        <div class="form-text">Use the inventory customer linked to the POS sale or invoice buyer phone.</div>
                    </div>
                    @if($outstanding !== null)
                        <div class="col-12"><div class="alert alert-info mb-0">Outstanding on selected invoice: <strong>₹{{ number_format($outstanding, 2) }}</strong></div></div>
                    @endif
                    <div class="col-md-3">
                        <label class="form-label" for="payment-amount-input">Amount (₹)</label>
                        <input type="number" step="0.01" min="0.01" name="amount" id="payment-amount-input" class="form-control" required value="{{ old('amount', $outstanding !== null ? number_format($outstanding, 2, '.', '') : '') }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="payment-method-input">Method</label>
                        <select name="method" class="form-select" required id="payment-method-input">
                            <option value="">Select method</option>
                            @foreach(\App\Support\Finance\FinanceReceiptMethod::options() as $method)
                                <option value="{{ $method }}" @selected(old('method') === $method)>{{ $method }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="payment-date-input">Payment date</label>
                        <input type="date" name="payment_date" id="payment-date-input" class="form-control" required value="{{ old('payment_date', now('Asia/Kolkata')->toDateString()) }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="payment-reference-input">Reference / UTR</label>
                        <input type="text" name="reference" class="form-control" value="{{ old('reference') }}" id="payment-reference-input" maxlength="128" placeholder="UTR / UPI Ref / Cheque # / Details">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="payment-notes-input">Notes</label>
                        <input type="text" name="notes" id="payment-notes-input" class="form-control" maxlength="500" value="{{ old('notes') }}">
                    </div>
                    <div class="col-12"><button class="btn btn-primary">Record payment</button></div>
                </form>
            </div>
        </div>
    @else
        <div class="alert alert-secondary">You can view this screen but cannot record payments.</div>
    @endif
@endsection
