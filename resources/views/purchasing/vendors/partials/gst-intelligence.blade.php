@php
    $publicFy = sprintf(
        '%d-%02d',
        ($fyStart = \App\Services\StatutoryInvoice\StatutoryFinancialYear::containing(now('Asia/Kolkata'))->startYear),
        ($fyStart + 1) % 100,
    );
@endphp

<div class="card border-0 shadow-sm p-4 mt-4" id="vendor-gst-intelligence">
    <h2 class="h5 mb-1">GST intelligence</h2>
    <p class="text-muted small mb-3">On demand only. Nothing is sent to WhiteBooks until you click.</p>

    <div class="row g-3">
        <div class="col-lg-6">
            <h3 class="h6">Registration and filing</h3>
            <div class="d-flex flex-wrap gap-2 align-items-end mb-2">
                <div>
                    <label for="vendor-gst-fy" class="form-label small mb-1">Financial year</label>
                    <input id="vendor-gst-fy" class="form-control" value="{{ $publicFy }}" maxlength="7" inputmode="numeric" autocomplete="off">
                </div>
                <button type="button" class="btn btn-outline-primary" id="vendor-gst-check"
                    data-url="{{ route('purchasing.vendors.gst-filing-status', $vendor) }}">
                    Check GST &amp; Filing Status
                </button>
            </div>
            <div id="vendor-gst-result" class="small" aria-live="polite"></div>
        </div>
        <div class="col-lg-6">
            <h3 class="h6">Lookup GSTINs by PAN</h3>
            <div class="d-flex flex-wrap gap-2 align-items-end mb-2">
                <div>
                    <label for="vendor-pan-lookup" class="form-label small mb-1">PAN</label>
                    <input id="vendor-pan-lookup" class="form-control text-uppercase" value="{{ $vendor->pan }}" maxlength="10" autocomplete="off" placeholder="AAAAA9999A">
                </div>
                <button type="button" class="btn btn-outline-secondary" id="vendor-pan-check"
                    data-url="{{ route('purchasing.vendors.gstin-by-pan') }}">
                    Lookup GSTINs by PAN
                </button>
            </div>
            <div id="vendor-pan-result" class="small" aria-live="polite"></div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    function text(label, value) {
        const row = document.createElement('div');
        const strong = document.createElement('strong');
        strong.textContent = label;
        row.append(strong, document.createTextNode(' ' + (value || '—')));
        return row;
    }

    function badge(risk) {
        const span = document.createElement('span');
        span.className = 'badge';
        if (risk === 'up_to_date') {
            span.classList.add('text-bg-success');
            span.textContent = 'Up to date';
        } else if (risk === 'pending_returns') {
            span.classList.add('text-bg-warning');
            span.textContent = 'Pending returns';
        } else {
            span.classList.add('text-bg-secondary');
            span.textContent = 'Unknown';
        }
        return span;
    }

    function filingLine(label, filing) {
        if (!filing) {
            return text(label, 'Not returned');
        }
        const when = filing.filed_on ? ' on ' + filing.filed_on : '';
        const period = filing.period ? ' (' + filing.period + ')' : '';
        return text(label, (filing.status || 'Unknown') + period + when);
    }

    async function readBody(response) {
        const body = await response.json().catch(function () { return null; });
        if (!body || typeof body.message !== 'string') {
            return { ok: false, code: 'unavailable', message: 'GST lookup failed. Try again.' };
        }
        return body;
    }

    function renderTaxpayer(target, body) {
        target.replaceChildren();
        const alert = document.createElement('div');
        alert.className = body.ok ? 'alert alert-light border mb-2' : 'alert alert-warning mb-2';
        alert.textContent = body.message;
        target.append(alert);
        const taxpayer = body.data && body.data.taxpayer;
        if (!taxpayer) {
            return;
        }
        target.append(text('Registration status:', taxpayer.status));
        target.append(text('Taxpayer type:', taxpayer.taxpayer_type));
        if (taxpayer.composition_warning) {
            const warn = document.createElement('div');
            warn.className = 'alert alert-warning py-2 mt-2 mb-2';
            warn.textContent = 'Composition taxpayer. Input tax credit treatment differs from a regular registration.';
            target.append(warn);
        }
        target.append(text('Legal name:', taxpayer.legal_name));
        target.append(text('Trade name:', taxpayer.trade_name));
        target.append(text('Registration date:', taxpayer.registration_date));
        target.append(text('Cancellation date:', taxpayer.cancellation_date));
        const address = taxpayer.address && taxpayer.address.formatted;
        target.append(text('Principal address:', address));
        const returnsError = body.data.returns_error;
        if (returnsError && returnsError.message) {
            const filingAlert = document.createElement('div');
            filingAlert.className = 'alert alert-warning py-2 mt-2 mb-2';
            filingAlert.textContent = returnsError.message;
            target.append(filingAlert);
        }
        const returns = body.data.returns;
        if (!returns) {
            return;
        }
        const riskRow = document.createElement('div');
        riskRow.className = 'mt-2 mb-1';
        riskRow.append(document.createTextNode('ITC risk '), badge(returns.itc_risk));
        target.append(riskRow);
        target.append(filingLine('GSTR-1:', returns.gstr1));
        target.append(filingLine('GSTR-3B:', returns.gstr3b));
    }

    function renderPan(target, body) {
        target.replaceChildren();
        const alert = document.createElement('div');
        alert.className = body.ok ? 'alert alert-light border mb-2' : 'alert alert-warning mb-2';
        alert.textContent = body.message;
        target.append(alert);
        const gstins = body.data && body.data.gstins;
        if (!Array.isArray(gstins) || gstins.length === 0) {
            return;
        }
        const list = document.createElement('ul');
        list.className = 'mb-0 ps-3';
        gstins.forEach(function (row) {
            const item = document.createElement('li');
            const state = row.state_name || row.state_code || '';
            const status = row.status ? ' · ' + row.status : '';
            item.textContent = row.gstin + (state ? ' · ' + state : '') + status;
            list.append(item);
        });
        target.append(list);
    }

    async function post(url, payload) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload)
        });
        return readBody(response);
    }

    document.getElementById('vendor-gst-check')?.addEventListener('click', async function () {
        const button = this;
        const target = document.getElementById('vendor-gst-result');
        button.disabled = true;
        target.textContent = 'Checking GST and filing status…';
        try {
            const body = await post(button.dataset.url, {
                fy: document.getElementById('vendor-gst-fy').value.trim()
            });
            renderTaxpayer(target, body);
        } catch (error) {
            target.textContent = 'GST lookup failed. Try again.';
        } finally {
            button.disabled = false;
        }
    });

    document.getElementById('vendor-pan-check')?.addEventListener('click', async function () {
        const button = this;
        const target = document.getElementById('vendor-pan-result');
        button.disabled = true;
        target.textContent = 'Looking up GSTINs…';
        try {
            const body = await post(button.dataset.url, {
                pan: document.getElementById('vendor-pan-lookup').value.trim()
            });
            renderPan(target, body);
        } catch (error) {
            target.textContent = 'GST lookup failed. Try again.';
        } finally {
            button.disabled = false;
        }
    });
})();
</script>
@endpush
