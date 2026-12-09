<button
    type="button"
    class="btn btn-sm btn-outline-primary {{ isset($compactLabel) ? '' : 'finance-record-payment-btn' }}"
    title="{{ $compactLabel ?? 'Record payment' }}"
    aria-label="{{ $compactLabel ?? 'Record payment' }}"
    data-bs-toggle="modal"
    data-bs-target="#recordPaymentModal"
    data-record-payment-scope="{{ $scope }}"
    data-company-name="{{ $companyName }}"
    @if($scope === 'company')
        data-open-invoices-id="{{ $openInvoicesId }}"
        data-customer-id="{{ $customerId ?? '' }}"
    @else
        data-invoice-id="{{ $invoiceId }}"
        data-customer-id="{{ $customerId }}"
        data-invoice-number="{{ $invoiceNumber }}"
        data-outstanding="{{ $outstanding }}"
    @endif
>
    @if(! empty($compactLabel))
        {{ $compactLabel }}
    @else
    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true" focusable="false">
        <rect x="1.4" y="4.2" width="13.2" height="9.2" rx="1.6" stroke="currentColor" stroke-width="1.4"/>
        <path d="M1.4 7.1h13.2" stroke="currentColor" stroke-width="1.4"/>
        <path d="M10.6 9.6h2.5" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>
        <path d="M5.1 2.15v2.5M3.85 3.4h2.5" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>
    </svg>
    @endif
</button>
