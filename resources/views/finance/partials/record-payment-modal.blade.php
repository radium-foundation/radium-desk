@php
    $returnTo = request()->getRequestUri();
    if (! \App\Support\Finance\FinanceReturnTo::isSafe($returnTo)) {
        $returnTo = '/finance/receivables';
    }
    $paymentToday = now('Asia/Kolkata')->toDateString();
@endphp

<div class="modal fade" id="recordPaymentModal" tabindex="-1" aria-labelledby="recordPaymentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="{{ route('finance.payments.store') }}" class="modal-content" id="record-payment-form" data-today="{{ $paymentToday }}">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}" id="record-payment-idempotency">
            <input type="hidden" name="return_to" value="{{ $returnTo }}">
            <input type="hidden" name="statutory_invoice_id" id="record-payment-invoice-id" value="">
            <input type="hidden" name="customer_id" id="record-payment-customer-id" value="">
            <div class="modal-header">
                <h2 class="modal-title h5" id="recordPaymentModalLabel">Record payment</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="fw-semibold" id="record-payment-company"></div>
                    <div class="small text-muted" id="record-payment-summary"></div>
                </div>
                <div class="mb-3 d-none" id="record-payment-invoice-picker">
                    <label class="form-label" for="record-payment-invoice-select">Invoice</label>
                    <select id="record-payment-invoice-select" class="form-select"></select>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="record-payment-amount">Amount (₹)</label>
                        <input type="number" step="0.01" min="0.01" name="amount" id="record-payment-amount" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="record-payment-method">Method</label>
                        <select name="method" id="record-payment-method" class="form-select" required>
                            <option value="">Select method</option>
                            @foreach(\App\Support\Finance\FinanceReceiptMethod::options() as $method)
                                <option value="{{ $method }}">{{ $method }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="record-payment-date">Payment date</label>
                        <input type="date" name="payment_date" id="record-payment-date" class="form-control" required value="{{ $paymentToday }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="record-payment-reference">Reference / UTR</label>
                        <input type="text" name="reference" id="record-payment-reference" class="form-control" maxlength="128" placeholder="UTR / UPI Ref / Cheque # / Details">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="record-payment-notes">Notes</label>
                        <input type="text" name="notes" id="record-payment-notes" class="form-control" maxlength="500">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Record payment</button>
            </div>
        </form>
    </div>
</div>

@once
    @push('scripts')
        <script>
            (function () {
                const modal = document.getElementById('recordPaymentModal');
                const form = document.getElementById('record-payment-form');
                if (!modal || !form) {
                    return;
                }

                const companyEl = document.getElementById('record-payment-company');
                const summaryEl = document.getElementById('record-payment-summary');
                const picker = document.getElementById('record-payment-invoice-picker');
                const select = document.getElementById('record-payment-invoice-select');
                const invoiceIdInput = document.getElementById('record-payment-invoice-id');
                const customerIdInput = document.getElementById('record-payment-customer-id');
                const amountInput = document.getElementById('record-payment-amount');
                const methodInput = document.getElementById('record-payment-method');
                const dateInput = document.getElementById('record-payment-date');
                const referenceInput = document.getElementById('record-payment-reference');
                const notesInput = document.getElementById('record-payment-notes');
                const idempotencyInput = document.getElementById('record-payment-idempotency');
                let currentInvoices = [];

                function formatMoney(value) {
                    const amount = Number(value || 0);
                    const parts = amount.toFixed(2).split('.');
                    const grouped = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');

                    return '₹' + grouped + '.' + parts[1];
                }

                function fillInvoice(invoice) {
                    invoiceIdInput.value = invoice.id || '';
                    customerIdInput.value = invoice.customer_id || '';
                    amountInput.value = invoice.outstanding || '';
                    summaryEl.textContent = 'Invoice ' + (invoice.number || '') + ' · Outstanding ' + formatMoney(invoice.outstanding);
                }

                select.addEventListener('change', function () {
                    const invoice = currentInvoices.find(function (row) {
                        return String(row.id) === select.value;
                    });
                    if (invoice) {
                        fillInvoice(invoice);
                    }
                });

                modal.addEventListener('show.bs.modal', function (event) {
                    const trigger = event.relatedTarget;
                    if (!trigger) {
                        return;
                    }

                    companyEl.textContent = trigger.getAttribute('data-company-name') || '';
                    methodInput.value = '';
                    referenceInput.value = '';
                    notesInput.value = '';
                    dateInput.value = form.getAttribute('data-today') || dateInput.value;
                    if (idempotencyInput && window.crypto && typeof window.crypto.randomUUID === 'function') {
                        idempotencyInput.value = window.crypto.randomUUID();
                    }

                    if (trigger.getAttribute('data-record-payment-scope') === 'company') {
                        const holder = document.getElementById(trigger.getAttribute('data-open-invoices-id') || '');
                        currentInvoices = holder ? JSON.parse(holder.textContent || '[]') : [];
                        picker.classList.remove('d-none');
                        select.innerHTML = '';
                        currentInvoices.forEach(function (invoice) {
                            const option = document.createElement('option');
                            option.value = String(invoice.id);
                            option.textContent = (invoice.number || 'Invoice') + ' · ' + formatMoney(invoice.outstanding);
                            select.appendChild(option);
                        });
                        if (currentInvoices[0]) {
                            select.value = String(currentInvoices[0].id);
                            fillInvoice(currentInvoices[0]);
                        }
                        return;
                    }

                    currentInvoices = [{
                        id: trigger.getAttribute('data-invoice-id'),
                        number: trigger.getAttribute('data-invoice-number'),
                        outstanding: trigger.getAttribute('data-outstanding'),
                        customer_id: trigger.getAttribute('data-customer-id'),
                    }];
                    picker.classList.add('d-none');
                    select.innerHTML = '';
                    fillInvoice(currentInvoices[0]);
                });
            })();
        </script>
    @endpush
@endonce
