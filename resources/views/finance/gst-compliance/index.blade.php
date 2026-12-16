@extends('layouts.app')

@section('title', 'GST Compliance')

@section('content')
    <div class="mb-3">
        <h1 class="h4 mb-1">GST Compliance</h1>
        <p class="text-muted small mb-0">Read-only notices, ledger balances, and GSTR-2B. Nothing is fetched until you ask.</p>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'gst_compliance'])

    <div
        id="gst-compliance"
        data-location="{{ $location }}"
        data-connected-mumbai="{{ $connected['mumbai'] ? '1' : '0' }}"
        data-connected-delhi="{{ $connected['delhi'] ? '1' : '0' }}"
        data-ready-mumbai="{{ $ready['mumbai'] ? '1' : '0' }}"
        data-ready-delhi="{{ $ready['delhi'] ? '1' : '0' }}"
        data-otp-url="{{ route('finance.gst-compliance.otp') }}"
        data-verify-url="{{ route('finance.gst-compliance.otp.verify') }}"
        data-notices-url="{{ route('finance.gst-compliance.notices') }}"
        data-notice-url="{{ route('finance.gst-compliance.notices.show', ['refId' => '__REF__']) }}"
        data-balances-url="{{ route('finance.gst-compliance.balances') }}"
        data-gstr2b-url="{{ route('finance.gst-compliance.gstr2b') }}"
    >
        <div class="d-flex flex-wrap align-items-center gap-2 border rounded px-2 py-2 mb-3">
            <div class="btn-group btn-group-sm" role="group" aria-label="GST location">
                <button type="button" class="btn btn-outline-secondary" data-gst-location="mumbai" aria-pressed="{{ $location === 'mumbai' ? 'true' : 'false' }}">Mumbai (27)</button>
                <button type="button" class="btn btn-outline-secondary" data-gst-location="delhi" aria-pressed="{{ $location === 'delhi' ? 'true' : 'false' }}">Delhi (07)</button>
            </div>
            <span class="small text-muted">GSTN Session</span>
            <span class="small fw-semibold" id="gst-session-state">Disconnected</span>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="gst-send-otp">Send OTP</button>
            <label class="visually-hidden" for="gst-otp">OTP</label>
            <input id="gst-otp" class="form-control form-control-sm" style="width: 7rem;" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}" placeholder="6-digit OTP">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="gst-verify-otp">Verify</button>
        </div>

        <p class="small mb-3" id="gst-compliance-status" role="status"></p>

        <ul class="nav nav-tabs" role="tablist">
            <li class="nav-item"><button type="button" class="nav-link active" data-gst-tab="notices">Notices</button></li>
            <li class="nav-item"><button type="button" class="nav-link" data-gst-tab="balances">Balances</button></li>
            <li class="nav-item"><button type="button" class="nav-link" data-gst-tab="gstr2b">GSTR-2B</button></li>
        </ul>

        <div class="border border-top-0 rounded-bottom p-3" data-gst-panel="notices">
            <div class="d-flex align-items-center gap-2 mb-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="gst-load-notices">Load notices</button>
                <span class="small text-muted">Last 60 days</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Ref ID</th>
                            <th>Issued Date</th>
                            <th>Due Date</th>
                            <th class="text-end">Demand</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="gst-notices-body">
                        <tr><td colspan="6" class="text-muted">Load notices to see the last 60 days.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="border border-top-0 rounded-bottom p-3 d-none" data-gst-panel="balances">
            <div class="d-flex align-items-center gap-2 mb-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="gst-load-balances">Load balances</button>
                <span class="small text-muted" id="gst-balance-period">Current return period</span>
            </div>
            <div class="d-flex flex-wrap gap-4 border rounded px-3 py-2 mb-2" id="gst-balance-strip">
                <div><div class="text-muted small">Cash</div><div class="fw-semibold" data-gst-metric="cash">—</div></div>
                <div><div class="text-muted small">ITC Credit</div><div class="fw-semibold" data-gst-metric="itc">—</div></div>
                <div><div class="text-muted small">Liability</div><div class="fw-semibold" data-gst-metric="liability">—</div></div>
                <div><div class="text-muted small">Blocked Credit</div><div class="fw-semibold" data-gst-metric="blocked">—</div></div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Head</th>
                            <th class="text-end">Cash</th>
                            <th class="text-end">ITC</th>
                            <th class="text-end">Liability</th>
                            <th class="text-end">Blocked</th>
                        </tr>
                    </thead>
                    <tbody id="gst-balance-heads">
                        <tr><td colspan="5" class="text-muted">Load balances when you need them.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="border border-top-0 rounded-bottom p-3 d-none" data-gst-panel="gstr2b">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <label class="small text-muted mb-0" for="gst-2b-period">Month</label>
                <input id="gst-2b-period" class="form-control form-control-sm" style="width: 8rem;" inputmode="numeric" maxlength="6" placeholder="MMYYYY" value="{{ $period }}">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="gst-fetch-2b">Fetch 2B</button>
            </div>
            <div class="d-flex flex-wrap gap-4 border rounded px-3 py-2 mb-2" id="gst-2b-strip">
                <div><div class="text-muted small">Suppliers</div><div class="fw-semibold" data-gst-2b="supplier_count">—</div></div>
                <div><div class="text-muted small">Invoices</div><div class="fw-semibold" data-gst-2b="invoice_count">—</div></div>
                <div><div class="text-muted small">Taxable</div><div class="fw-semibold" data-gst-2b="taxable_value">—</div></div>
                <div><div class="text-muted small">IGST</div><div class="fw-semibold" data-gst-2b="igst">—</div></div>
                <div><div class="text-muted small">CGST</div><div class="fw-semibold" data-gst-2b="cgst">—</div></div>
                <div><div class="text-muted small">SGST</div><div class="fw-semibold" data-gst-2b="sgst">—</div></div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Supplier GSTIN</th>
                            <th class="text-end">Invoices</th>
                            <th class="text-end">Taxable</th>
                            <th class="text-end">IGST</th>
                            <th class="text-end">CGST</th>
                            <th class="text-end">SGST</th>
                        </tr>
                    </thead>
                    <tbody id="gst-2b-body">
                        <tr><td colspan="6" class="text-muted">Choose a month and fetch GSTR-2B.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <dialog id="gst-notice-dialog" class="border rounded p-0 shadow-sm" style="max-width: 32rem; width: calc(100% - 2rem);">
        <div class="px-3 py-2 border-bottom d-flex justify-content-between align-items-center">
            <strong class="small">Notice details</strong>
            <button type="button" class="btn btn-sm btn-link" id="gst-notice-close">Close</button>
        </div>
        <div class="p-3 small" id="gst-notice-body"></div>
    </dialog>
@endsection

@push('scripts')
    <script>
        (() => {
            const root = document.getElementById('gst-compliance');
            if (!root) {
                return;
            }

            const status = document.getElementById('gst-compliance-status');
            const sessionState = document.getElementById('gst-session-state');
            const otpInput = document.getElementById('gst-otp');
            const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
            let location = root.dataset.location || 'mumbai';

            const money = (value) => {
                if (value === null || value === undefined || value === '') {
                    return '—';
                }
                const number = Number(value);
                if (!Number.isFinite(number)) {
                    return '—';
                }
                return '₹' + number.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            };

            const setStatus = (message) => {
                status.textContent = message || '';
            };

            const paintSession = () => {
                const connected = root.dataset['connected' + location.charAt(0).toUpperCase() + location.slice(1)] === '1';
                sessionState.textContent = connected ? 'Connected' : 'Disconnected';
                root.querySelectorAll('[data-gst-location]').forEach((button) => {
                    const selected = button.dataset.gstLocation === location;
                    button.setAttribute('aria-pressed', selected ? 'true' : 'false');
                    button.classList.toggle('btn-secondary', selected);
                    button.classList.toggle('btn-outline-secondary', !selected);
                });
            };

            const request = async (url, options = {}) => {
                const response = await fetch(url, {
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': token,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    ...options,
                });
                const payload = await response.json().catch(() => ({
                    ok: false,
                    code: 'unavailable',
                    message: 'WhiteBooks could not complete this request.',
                }));
                if (payload.code === 'session_expired') {
                    root.dataset['connected' + location.charAt(0).toUpperCase() + location.slice(1)] = '0';
                    paintSession();
                }
                if (!payload.ok) {
                    setStatus(payload.message || 'WhiteBooks could not complete this request.');
                }
                return payload;
            };

            const withLocation = (url) => {
                const target = new URL(url, window.location.origin);
                target.searchParams.set('location', location);
                return target.toString();
            };

            root.querySelectorAll('[data-gst-location]').forEach((button) => {
                button.addEventListener('click', () => {
                    location = button.dataset.gstLocation;
                    setStatus('');
                    paintSession();
                });
            });

            root.querySelectorAll('[data-gst-tab]').forEach((button) => {
                button.addEventListener('click', () => {
                    const tab = button.dataset.gstTab;
                    root.querySelectorAll('[data-gst-tab]').forEach((item) => {
                        item.classList.toggle('active', item === button);
                    });
                    root.querySelectorAll('[data-gst-panel]').forEach((panel) => {
                        panel.classList.toggle('d-none', panel.dataset.gstPanel !== tab);
                    });
                });
            });

            document.getElementById('gst-send-otp')?.addEventListener('click', async () => {
                setStatus('');
                const payload = await request(root.dataset.otpUrl, {
                    method: 'POST',
                    body: JSON.stringify({ location }),
                });
                if (payload.ok) {
                    setStatus(payload.message);
                    otpInput.focus();
                }
            });

            document.getElementById('gst-verify-otp')?.addEventListener('click', async () => {
                setStatus('');
                const payload = await request(root.dataset.verifyUrl, {
                    method: 'POST',
                    body: JSON.stringify({ location, otp: otpInput.value.trim() }),
                });
                if (payload.ok) {
                    root.dataset['connected' + location.charAt(0).toUpperCase() + location.slice(1)] = '1';
                    otpInput.value = '';
                    paintSession();
                    setStatus(payload.message);
                }
            });

            document.getElementById('gst-load-notices')?.addEventListener('click', async () => {
                setStatus('');
                const payload = await request(withLocation(root.dataset.noticesUrl));
                const body = document.getElementById('gst-notices-body');
                body.replaceChildren();
                if (!payload.ok) {
                    return;
                }
                const notices = payload.data?.notices ?? [];
                if (notices.length === 0) {
                    const row = document.createElement('tr');
                    const cell = document.createElement('td');
                    cell.colSpan = 6;
                    cell.className = 'text-muted';
                    cell.textContent = 'No notices in the last 60 days.';
                    row.append(cell);
                    body.append(row);
                    return;
                }
                notices.forEach((notice) => {
                    const row = document.createElement('tr');
                    [notice.ref_id, notice.issued_date || '—', notice.due_date || '—'].forEach((value) => {
                        const cell = document.createElement('td');
                        cell.textContent = value || '—';
                        row.append(cell);
                    });
                    const demand = document.createElement('td');
                    demand.className = 'text-end';
                    demand.textContent = money(notice.demand);
                    row.append(demand);
                    const state = document.createElement('td');
                    state.textContent = notice.status || '—';
                    row.append(state);
                    const action = document.createElement('td');
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn btn-sm btn-link p-0';
                    button.textContent = 'Details';
                    button.addEventListener('click', () => openNotice(notice.ref_id));
                    action.append(button);
                    row.append(action);
                    body.append(row);
                });
            });

            const openNotice = async (refId) => {
                const url = withLocation(root.dataset.noticeUrl.replace('__REF__', encodeURIComponent(refId)));
                const payload = await request(url);
                if (!payload.ok) {
                    return;
                }
                const detail = payload.data ?? {};
                const box = document.getElementById('gst-notice-body');
                box.replaceChildren();
                const lines = [
                    ['Ref ID', detail.ref_id],
                    ['Type', detail.type],
                    ['Section', detail.section],
                    ['Issued', detail.issued_date],
                    ['Due', detail.due_date],
                    ['Demand', money(detail.demand)],
                    ['Status', detail.status],
                    ['IGST', money(detail.igst)],
                    ['CGST', money(detail.cgst)],
                    ['SGST', money(detail.sgst)],
                    ['Description', detail.description],
                ];
                lines.forEach(([label, value]) => {
                    const row = document.createElement('div');
                    row.className = 'd-flex gap-3 py-1 border-bottom';
                    const name = document.createElement('div');
                    name.className = 'text-muted';
                    name.style.width = '7rem';
                    name.textContent = label;
                    const text = document.createElement('div');
                    text.textContent = value || '—';
                    row.append(name, text);
                    box.append(row);
                });
                document.getElementById('gst-notice-dialog')?.showModal();
            };

            document.getElementById('gst-notice-close')?.addEventListener('click', () => {
                document.getElementById('gst-notice-dialog')?.close();
            });

            document.getElementById('gst-load-balances')?.addEventListener('click', async () => {
                setStatus('');
                const payload = await request(withLocation(root.dataset.balancesUrl));
                if (!payload.ok) {
                    return;
                }
                const data = payload.data ?? {};
                document.querySelector('[data-gst-metric="cash"]').textContent = money(data.cash);
                document.querySelector('[data-gst-metric="itc"]').textContent = money(data.itc);
                document.querySelector('[data-gst-metric="liability"]').textContent = money(data.liability);
                document.querySelector('[data-gst-metric="blocked"]').textContent = money(data.blocked);
                document.getElementById('gst-balance-period').textContent = data.period ? 'Period ' + data.period : 'Current return period';
                const body = document.getElementById('gst-balance-heads');
                body.replaceChildren();
                (data.heads ?? []).forEach((head) => {
                    const row = document.createElement('tr');
                    [head.head, money(head.cash), money(head.itc), money(head.liability), money(head.blocked)].forEach((value, index) => {
                        const cell = document.createElement('td');
                        if (index > 0) {
                            cell.className = 'text-end';
                        }
                        cell.textContent = value;
                        row.append(cell);
                    });
                    body.append(row);
                });
                if ((data.warnings ?? []).length > 0) {
                    setStatus(data.warnings.join(' '));
                }
            });

            document.getElementById('gst-fetch-2b')?.addEventListener('click', async () => {
                setStatus('');
                const period = document.getElementById('gst-2b-period').value.trim();
                const url = new URL(root.dataset.gstr2bUrl, window.location.origin);
                url.searchParams.set('location', location);
                url.searchParams.set('period', period);
                const payload = await request(url.toString());
                if (!payload.ok) {
                    return;
                }
                const data = payload.data ?? {};
                ['supplier_count', 'invoice_count'].forEach((key) => {
                    document.querySelector('[data-gst-2b="' + key + '"]').textContent = String(data[key] ?? '—');
                });
                ['taxable_value', 'igst', 'cgst', 'sgst'].forEach((key) => {
                    document.querySelector('[data-gst-2b="' + key + '"]').textContent = money(data[key]);
                });
                const body = document.getElementById('gst-2b-body');
                body.replaceChildren();
                const suppliers = data.suppliers ?? [];
                if (suppliers.length === 0) {
                    const row = document.createElement('tr');
                    const cell = document.createElement('td');
                    cell.colSpan = 6;
                    cell.className = 'text-muted';
                    cell.textContent = 'No supplier invoices in this GSTR-2B.';
                    row.append(cell);
                    body.append(row);
                    return;
                }
                suppliers.forEach((supplier) => {
                    const row = document.createElement('tr');
                    const values = [
                        supplier.gstin,
                        String(supplier.invoice_count ?? 0),
                        money(supplier.taxable_value),
                        money(supplier.igst),
                        money(supplier.cgst),
                        money(supplier.sgst),
                    ];
                    values.forEach((value, index) => {
                        const cell = document.createElement('td');
                        if (index > 0) {
                            cell.className = 'text-end';
                        }
                        cell.textContent = value;
                        row.append(cell);
                    });
                    body.append(row);
                });
            });

            paintSession();
        })();
    </script>
@endpush
