@php
    $formEmail = old('customer_email', $prefillEmail ?? '');
    $formPhone = old('customer_phone', $prefillPhone ?? '');
    $emailLocked = (bool) ($lockCustomerEmail ?? false) && $formEmail !== '';
@endphp

<form method="POST" action="{{ route('finance.radium-money.requests.store') }}" class="row g-2 radium-money-credit-form">
    @csrf
    <div class="col-12">
        @if($emailLocked)
            <div class="small text-muted mb-1">Customer</div>
            <div class="fw-medium">{{ $formEmail }}</div>
            @if($formPhone !== '')
                <div class="text-muted small">{{ $formPhone }}</div>
            @endif
            <input type="hidden" name="customer_email" value="{{ $formEmail }}">
        @else
            <div class="col-md-6 px-0">
                <label class="form-label small text-muted mb-1" for="manual-credit-email">Customer email</label>
                <input id="manual-credit-email" type="email" name="customer_email" class="form-control form-control-sm @error('customer_email') is-invalid @enderror" value="{{ $formEmail }}" required maxlength="191">
                @error('customer_email')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        @endif
    </div>
    @if(! $emailLocked)
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1" for="manual-credit-phone">Phone</label>
            <input id="manual-credit-phone" type="text" name="customer_phone" class="form-control form-control-sm @error('customer_phone') is-invalid @enderror" value="{{ $formPhone }}" maxlength="32" placeholder="Optional">
            @error('customer_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
    @elseif($formPhone !== '')
        <input type="hidden" name="customer_phone" value="{{ $formPhone }}">
    @else
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1" for="manual-credit-phone-locked">Phone</label>
            <input id="manual-credit-phone-locked" type="text" name="customer_phone" class="form-control form-control-sm @error('customer_phone') is-invalid @enderror" value="" maxlength="32" placeholder="Optional">
            @error('customer_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
    @endif
    <div class="col-md-3">
        <label class="form-label small text-muted mb-1" for="manual-credit-amount">Amount (₹)</label>
        <input id="manual-credit-amount" type="number" name="amount" class="form-control form-control-sm @error('amount') is-invalid @enderror" value="{{ old('amount') }}" min="1" max="100000" step="0.01" required>
        @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label small text-muted mb-1" for="manual-credit-category">Reason</label>
        <select id="manual-credit-category" name="reason_category" class="form-select form-select-sm @error('reason_category') is-invalid @enderror" required>
            <option value="">Select</option>
            @foreach($reasonOptions as $value => $label)
                <option value="{{ $value }}" @selected(old('reason_category') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @error('reason_category')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label small text-muted mb-1" for="manual-credit-reference">Business reference</label>
        <input id="manual-credit-reference" type="text" name="business_reference" class="form-control form-control-sm @error('business_reference') is-invalid @enderror" value="{{ old('business_reference') }}" maxlength="191" placeholder="SC24924 or order ID">
        @error('business_reference')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-8">
        <label class="form-label small text-muted mb-1" for="manual-credit-note">Note</label>
        <input id="manual-credit-note" type="text" name="reason_note" class="form-control form-control-sm @error('reason_note') is-invalid @enderror" value="{{ old('reason_note') }}" required maxlength="5000" placeholder="Why this credit is needed">
        @error('reason_note')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4 d-flex align-items-end">
        <button class="btn btn-sm btn-primary w-100">Request manual credit</button>
    </div>
</form>