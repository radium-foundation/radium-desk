<form method="POST" action="{{ route('finance.payments.apply-advance') }}" class="d-inline">
    @csrf
    <input type="hidden" name="customer_id" value="{{ $customerId }}">
    <input type="hidden" name="statutory_invoice_id" value="{{ $invoiceId }}">
    <input type="hidden" name="return_to" value="{{ $returnTo }}">
    <button
        type="submit"
        class="btn btn-sm btn-outline-success finance-apply-advance-btn"
        title="Apply advance credit"
        aria-label="Apply advance credit"
    >
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true" focusable="false">
            <path d="M3 8.5h7.2M8.3 5.4 11.4 8.5 8.3 11.6" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M2.4 3.6h6.2c2.2 0 4 1.8 4 4s-1.8 4-4 4H5.8" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>
        </svg>
    </button>
</form>