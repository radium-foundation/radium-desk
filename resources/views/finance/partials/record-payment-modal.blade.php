@php
    $returnTo = request()->getRequestUri();
    if (! \App\Support\Finance\FinanceReturnTo::isSafe($returnTo)) {
        $returnTo = '/finance/receivables';
    }
    $paymentToday = now('Asia/Kolkata')->toDateString();
@endphp

<div class="modal fade" id="recordPaymentModal" tabindex="-1" aria-labelledby="recordPaymentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="recordPaymentModalLabel">Record payment</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form method="POST" action="{{ route('finance.payments.store') }}" class="d-none" id="record-payment-single-form" data-today="{{ $paymentToday }}">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}" class="record-payment-idempotency">
                <input type="hidden" name="return_to" value="{{ $returnTo }}">
                <input type="hidden" name="statutory_invoice_id" id="record-payment-invoice-id" value="">
                <input type="hidden" name="customer_id" id="record-payment-customer-id" value="">
                <div class="modal-body">
                    <div class="mb-3">
                        <div class="fw-semibold" id="record-payment-company"></div>
                        <div class="small text-muted" id="record-payment-summary"></div>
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

            <form method="POST" action="{{ route('finance.payments.lump-sum') }}" class="d-none" id="record-payment-lump-form" data-today="{{ $paymentToday }}">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}" class="record-payment-idempotency">
                <input type="hidden" name="return_to" value="{{ $returnTo }}">
                <input type="hidden" name="customer_id" id="lump-payment-customer-id" value="">
                <div class="modal-body">
                    <div class="mb-3">
                        <div class="fw-semibold" id="lump-payment-company"></div>
                        <div class="small text-muted">Distribute one receipt across open invoices and save any remainder as advance credit.</div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label" for="lump-payment-total">Total received amount (₹)</label>
                            <input type="number" step="0.01" min="0.01" name="amount" id="lump-payment-total" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="lump-payment-method">Method</label>
                            <select name="method" id="lump-payment-method" class="form-select" required>
                                <option value="">Select method</option>
                                @foreach(\App\Support\Finance\FinanceReceiptMethod::options() as $method)
                                    <option value="{{ $method }}">{{ $method }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="lump-payment-date">Payment date</label>
                            <input type="date" name="payment_date" id="lump-payment-date" class="form-control" required value="{{ $paymentToday }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="lump-payment-reference">Reference / UTR</label>
                            <input type="text" name="reference" id="lump-payment-reference" class="form-control" maxlength="128" placeholder="UTR / UPI Ref / Cheque # / Details">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="lump-payment-notes">Notes</label>
                            <input type="text" name="notes" id="lump-payment-notes" class="form-control" maxlength="500">
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="small fw-semibold">Open invoices</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="lump-payment-fifo-btn">Auto-FIFO</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="lump-payment-clear-btn">Clear</button>
                        <span class="small text-muted ms-auto" id="lump-payment-summary-line">Allocated: ₹0.00 · Unallocated advance credit: ₹0.00</span>
                    </div>
                    <div class="border rounded" style="max-height: 220px; overflow-y: auto;" id="lump-payment-invoice-list"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary">Record lump-sum / advance</button>
                </div>
            </form>
        </div>
    </div>
</div>

@once
    @push('scripts')
        <script>
            (function () {
                const modal = document.getElementById('recordPaymentModal');
                const singleForm = document.getElementById('record-payment-single-form');
                const lumpForm = document.getElementById('record-payment-lump-form');
                if (!modal || !singleForm || !lumpForm) {
                    return;
                }

                const companyEl = document.getElementById('record-payment-company');
                const summaryEl = document.getElementById('record-payment-summary');
                const invoiceIdInput = document.getElementById('record-payment-invoice-id');
                const customerIdInput = document.getElementById('record-payment-customer-id');
                const amountInput = document.getElementById('record-payment-amount');
                const methodInput = document.getElementById('record-payment-method');
                const dateInput = document.getElementById('record-payment-date');
                const referenceInput = document.getElementById('record-payment-reference');
                const notesInput = document.getElementById('record-payment-notes');

                const lumpCompanyEl = document.getElementById('lump-payment-company');
                const lumpCustomerInput = document.getElementById('lump-payment-customer-id');
                const lumpTotalInput = document.getElementById('lump-payment-total');
                const lumpMethodInput = document.getElementById('lump-payment-method');
                const lumpDateInput = document.getElementById('lump-payment-date');
                const lumpReferenceInput = document.getElementById('lump-payment-reference');
                const lumpNotesInput = document.getElementById('lump-payment-notes');
                const lumpList = document.getElementById('lump-payment-invoice-list');
                const lumpSummaryLine = document.getElementById('lump-payment-summary-line');
                const lumpFifoBtn = document.getElementById('lump-payment-fifo-btn');
                const lumpClearBtn = document.getElementById('lump-payment-clear-btn');
                let currentInvoices = [];
                let allocationIndex = 0;
                let manualSelectionMode = false;

                function formatMoney(value) {
                    const amount = Number(value || 0);
                    const parts = amount.toFixed(2).split('.');
                    const grouped = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');

                    return '₹' + grouped + '.' + parts[1];
                }

                function refreshIdempotency(form) {
                    const field = form.querySelector('.record-payment-idempotency');
                    if (field && window.crypto && typeof window.crypto.randomUUID === 'function') {
                        field.value = window.crypto.randomUUID();
                    }
                }

                function fillSingleInvoice(invoice) {
                    invoiceIdInput.value = invoice.id || '';
                    customerIdInput.value = invoice.customer_id || '';
                    amountInput.value = invoice.outstanding || '';
                    summaryEl.textContent = 'Invoice ' + (invoice.number || '') + ' · Outstanding ' + formatMoney(invoice.outstanding);
                }

                function renderLumpRows() {
                    lumpList.innerHTML = '';
                    allocationIndex = 0;
                    currentInvoices.forEach(function (invoice) {
                        const row = document.createElement('div');
                        row.className = 'd-flex flex-wrap align-items-center gap-2 px-3 py-2 border-bottom';
                        row.setAttribute('data-outstanding', invoice.outstanding || '0');
                        row.innerHTML =
                            '<div class="form-check mb-0" style="min-width: 2rem;">' +
                            '<input class="form-check-input lump-invoice-check" type="checkbox" checked data-invoice-id="' + invoice.id + '">' +
                            '</div>' +
                            '<div class="flex-grow-1 small">' +
                            '<span class="fw-semibold d-block">' + (invoice.number || 'Invoice') + '</span>' +
                            '<span class="text-muted">Outstanding ' + formatMoney(invoice.outstanding) + '</span>' +
                            '</div>' +
                            '<input type="hidden" name="allocations[' + allocationIndex + '][statutory_invoice_id]" value="' + invoice.id + '" class="lump-invoice-id-field">' +
                            '<input type="number" step="0.01" min="0" name="allocations[' + allocationIndex + '][amount]" class="form-control form-control-sm lump-invoice-amount" style="width: 7rem;" value="' + (invoice.outstanding || '') + '">';
                        lumpList.appendChild(row);
                        allocationIndex++;
                    });
                    updateLumpSummary();
                }

                function activeLumpRows() {
                    return Array.from(lumpList.querySelectorAll('.d-flex')).filter(function (row) {
                        const check = row.querySelector('.lump-invoice-check');
                        return check && check.checked;
                    });
                }

                function allocatedTotalExcludingRow(excludeRow) {
                    let allocated = 0;
                    activeLumpRows().forEach(function (row) {
                        if (row === excludeRow) {
                            return;
                        }
                        const amountField = row.querySelector('.lump-invoice-amount');
                        allocated += Number(amountField && amountField.value ? amountField.value : 0);
                    });

                    return allocated;
                }

                function clearLumpSelections() {
                    manualSelectionMode = true;
                    lumpList.querySelectorAll('.d-flex').forEach(function (row) {
                        const check = row.querySelector('.lump-invoice-check');
                        const amountField = row.querySelector('.lump-invoice-amount');
                        const idField = row.querySelector('.lump-invoice-id-field');
                        if (check) {
                            check.checked = false;
                        }
                        if (amountField) {
                            amountField.value = '0.00';
                            amountField.disabled = true;
                        }
                        if (idField) {
                            idField.disabled = true;
                        }
                    });
                    reindexLumpAllocations();
                    updateLumpSummary();
                }

                function distributeFifo() {
                    let remaining = Number(lumpTotalInput.value || 0);
                    if (!(remaining > 0)) {
                        return;
                    }
                    lumpList.querySelectorAll('.d-flex').forEach(function (row) {
                        const check = row.querySelector('.lump-invoice-check');
                        const amountField = row.querySelector('.lump-invoice-amount');
                        const idField = row.querySelector('.lump-invoice-id-field');
                        if (!check || !amountField) {
                            return;
                        }
                        const outstanding = Number(row.getAttribute('data-outstanding') || amountField.getAttribute('data-max') || amountField.value || 0);
                        if (remaining > 0) {
                            check.checked = true;
                            if (idField) {
                                idField.disabled = false;
                            }
                            amountField.disabled = false;
                            const slice = Math.min(remaining, outstanding);
                            amountField.value = slice.toFixed(2);
                            remaining = Math.max(0, remaining - slice);
                        } else {
                            check.checked = false;
                            amountField.value = '0.00';
                            amountField.disabled = true;
                            if (idField) {
                                idField.disabled = true;
                            }
                        }
                    });
                    reindexLumpAllocations();
                    updateLumpSummary();
                }

                function reindexLumpAllocations() {
                    let index = 0;
                    lumpList.querySelectorAll('.d-flex').forEach(function (row) {
                        const check = row.querySelector('.lump-invoice-check');
                        const idField = row.querySelector('.lump-invoice-id-field');
                        const amountField = row.querySelector('.lump-invoice-amount');
                        if (!check || !idField || !amountField) {
                            return;
                        }
                        const enabled = check.checked && Number(amountField.value || 0) > 0;
                        idField.name = enabled ? 'allocations[' + index + '][statutory_invoice_id]' : 'allocations_disabled[' + index + '][statutory_invoice_id]';
                        amountField.name = enabled ? 'allocations[' + index + '][amount]' : 'allocations_disabled[' + index + '][amount]';
                        if (check.checked) {
                            amountField.disabled = false;
                            idField.disabled = false;
                        } else {
                            amountField.disabled = true;
                            idField.disabled = true;
                        }
                        if (enabled) {
                            index++;
                        }
                    });
                }

                function updateLumpSummary() {
                    const total = Number(lumpTotalInput.value || 0);
                    let allocated = 0;
                    activeLumpRows().forEach(function (row) {
                        const amountField = row.querySelector('.lump-invoice-amount');
                        allocated += Number(amountField && amountField.value ? amountField.value : 0);
                    });
                    const advance = Math.max(0, total - allocated);
                    if (total > 0 && allocated > total + 0.005) {
                        lumpSummaryLine.className = 'small text-danger ms-auto';
                        lumpSummaryLine.textContent = 'Over-allocated by ' + formatMoney(allocated - total);
                    } else {
                        lumpSummaryLine.className = 'small text-muted ms-auto';
                        lumpSummaryLine.textContent = 'Allocated: ' + formatMoney(allocated) + ' · Unallocated advance credit: ' + formatMoney(advance);
                    }
                    reindexLumpAllocations();
                }

                function onLumpCheckboxChange(row) {
                    manualSelectionMode = true;
                    const check = row.querySelector('.lump-invoice-check');
                    const amountField = row.querySelector('.lump-invoice-amount');
                    const idField = row.querySelector('.lump-invoice-id-field');
                    if (!check || !amountField) {
                        return;
                    }
                    const outstanding = Number(row.getAttribute('data-outstanding') || 0);
                    const total = Number(lumpTotalInput.value || 0);
                    if (check.checked) {
                        amountField.disabled = false;
                        if (idField) {
                            idField.disabled = false;
                        }
                        const allocatedOthers = allocatedTotalExcludingRow(row);
                        const remaining = Math.max(0, total - allocatedOthers);
                        if (Number(amountField.value || 0) <= 0) {
                            if (total > 0) {
                                amountField.value = Math.min(remaining, outstanding).toFixed(2);
                            } else {
                                amountField.value = outstanding.toFixed(2);
                            }
                        }
                    } else {
                        amountField.value = '0.00';
                        amountField.disabled = true;
                        if (idField) {
                            idField.disabled = true;
                        }
                    }
                    updateLumpSummary();
                }

                function bindLumpRowEvents(row) {
                    const outstanding = row.querySelector('.lump-invoice-amount');
                    const check = row.querySelector('.lump-invoice-check');
                    if (outstanding) {
                        row.setAttribute('data-outstanding', outstanding.value);
                    }
                    if (check) {
                        check.addEventListener('change', function () {
                            onLumpCheckboxChange(row);
                        });
                    }
                    if (outstanding) {
                        outstanding.addEventListener('input', function () {
                            manualSelectionMode = true;
                            updateLumpSummary();
                        });
                    }
                }

                lumpTotalInput.addEventListener('input', function () {
                    if (!manualSelectionMode) {
                        distributeFifo();
                    } else {
                        updateLumpSummary();
                    }
                });
                lumpFifoBtn.addEventListener('click', function () {
                    manualSelectionMode = false;
                    distributeFifo();
                });
                if (lumpClearBtn) {
                    lumpClearBtn.addEventListener('click', clearLumpSelections);
                }

                modal.addEventListener('show.bs.modal', function (event) {
                    const trigger = event.relatedTarget;
                    if (!trigger) {
                        return;
                    }

                    singleForm.classList.add('d-none');
                    lumpForm.classList.add('d-none');

                    if (trigger.getAttribute('data-record-payment-scope') === 'company') {
                        lumpForm.classList.remove('d-none');
                        document.getElementById('recordPaymentModalLabel').textContent = 'Record lump-sum / advance';
                        lumpCompanyEl.textContent = trigger.getAttribute('data-company-name') || '';
                        lumpCustomerInput.value = trigger.getAttribute('data-customer-id') || '';
                        lumpMethodInput.value = '';
                        lumpReferenceInput.value = '';
                        lumpNotesInput.value = '';
                        lumpDateInput.value = lumpForm.getAttribute('data-today') || lumpDateInput.value;
                        refreshIdempotency(lumpForm);

                        manualSelectionMode = false;
                        const holder = document.getElementById(trigger.getAttribute('data-open-invoices-id') || '');
                        currentInvoices = holder ? JSON.parse(holder.textContent || '[]') : [];
                        renderLumpRows();
                        lumpList.querySelectorAll('.d-flex').forEach(bindLumpRowEvents);
                        lumpTotalInput.value = '';
                        updateLumpSummary();
                        return;
                    }

                    singleForm.classList.remove('d-none');
                    document.getElementById('recordPaymentModalLabel').textContent = 'Record payment';
                    companyEl.textContent = trigger.getAttribute('data-company-name') || '';
                    methodInput.value = '';
                    referenceInput.value = '';
                    notesInput.value = '';
                    dateInput.value = singleForm.getAttribute('data-today') || dateInput.value;
                    refreshIdempotency(singleForm);

                    fillSingleInvoice({
                        id: trigger.getAttribute('data-invoice-id'),
                        number: trigger.getAttribute('data-invoice-number'),
                        outstanding: trigger.getAttribute('data-outstanding'),
                        customer_id: trigger.getAttribute('data-customer-id'),
                    });
                });
            })();
        </script>
    @endpush
@endonce