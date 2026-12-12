@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <div class="mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h1 class="h3 mb-1">Dashboard</h1>
            <p class="text-muted mb-0">Operational finance overview.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if($canOpenCashBook)
                <a href="{{ route('cash-book.create') }}" class="btn btn-primary">+ Cash Entry</a>
            @endif
            @if($canRecordExpense)
                <a href="{{ route('finance.expenses.create') }}" class="btn btn-outline-primary">+ Bank/UPI Expense</a>
            @endif
            @if($canOpenCashBook)
                <a href="{{ route('cash-book.index') }}" class="btn btn-outline-secondary">Cash Book</a>
            @endif
        </div>
    </div>

    @include('finance.partials.workspace-nav', ['active' => 'dashboard'])

    @include('finance.partials.startek-acpl-panel')

    @php
        $kpiMeta = [
            'cash_book_balance' => [
                'drilldown_url' => route('finance.dashboard.drilldown.cash-drawer'),
            ],
            'todays_collection' => [
                'drilldown_url' => route('finance.dashboard.drilldown.today-collection'),
            ],
            'todays_expense' => [
                'drilldown_url' => route('finance.dashboard.drilldown.today-expense'),
            ],
            'pending_refunds' => [
                'href' => route('refunds.index'),
            ],
            'draft_expenses' => [
                'href' => route('finance.expenses.index', ['status' => 'draft']),
            ],
        ];
    @endphp

    <div class="row g-3 mb-4" id="finance-kpi-row">
        @foreach($kpis as $kpi)
            @php
                $meta = $kpiMeta[$kpi['key']] ?? [];
                $isDrilldown = isset($meta['drilldown_url']);
                $isLink = isset($meta['href']);
            @endphp
            <div class="col-12 col-sm-6 col-xl" data-finance-kpi="{{ $kpi['key'] }}">
                <div class="card border-0 shadow-sm h-100 finance-kpi-card @if($isDrilldown || $isLink) finance-kpi-card--interactive @endif"
                     @if($isDrilldown) data-finance-drilldown-url="{{ $meta['drilldown_url'] }}" role="button" tabindex="0" @endif
                     @if($isLink) data-finance-href="{{ $meta['href'] }}" role="link" tabindex="0" @endif>
                    <div class="card-body position-relative">
                        <div class="text-muted small mb-1 d-flex justify-content-between align-items-start gap-2">
                            <span>{{ $kpi['label'] }}</span>
                            @if($isDrilldown || $isLink)
                                <span class="text-muted opacity-75" aria-hidden="true">›</span>
                            @endif
                        </div>
                        <div class="fs-4 fw-semibold" style="font-variant-numeric: tabular-nums;">{{ $kpi['value'] }}</div>
                        <div class="small text-muted mt-1">{{ $kpi['hint'] }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <p class="visually-hidden" id="finance-kpi-drilldown-live" aria-live="polite" aria-atomic="true"></p>

    <section class="card border-0 shadow-sm mb-4 d-none" id="finance-kpi-drilldown-panel">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0" id="finance-kpi-drilldown-title">Breakdown</h2>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="finance-kpi-drilldown-close">Close</button>
        </div>
        <div class="card-body">
            <div class="d-flex align-items-center gap-2 text-muted mb-3 d-none" id="finance-kpi-drilldown-loading">
                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                <span>Loading breakdown…</span>
            </div>
            <div id="finance-kpi-drilldown-body"></div>
        </div>
    </section>

    <style>
        .finance-kpi-card--interactive {
            cursor: pointer;
            transition: box-shadow 0.15s ease, border-color 0.15s ease;
            border: 1px solid transparent !important;
        }
        .finance-kpi-card--interactive:hover,
        .finance-kpi-card--interactive:focus-visible {
            box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.08) !important;
            border-color: rgba(13, 110, 253, 0.35) !important;
        }
        .finance-kpi-card--active {
            border-color: rgba(13, 110, 253, 0.55) !important;
            box-shadow: 0 0.5rem 1rem rgba(13, 110, 253, 0.12) !important;
        }
        .finance-drilldown-table th,
        .finance-drilldown-table td {
            font-variant-numeric: tabular-nums;
        }
        .finance-drilldown-details summary {
            cursor: pointer;
        }
    </style>

    <script>
    (() => {
        const panel = document.getElementById('finance-kpi-drilldown-panel');
        const titleEl = document.getElementById('finance-kpi-drilldown-title');
        const bodyEl = document.getElementById('finance-kpi-drilldown-body');
        const loadingEl = document.getElementById('finance-kpi-drilldown-loading');
        const liveEl = document.getElementById('finance-kpi-drilldown-live');
        const closeBtn = document.getElementById('finance-kpi-drilldown-close');
        let activeCard = null;
        let activeKey = null;

        const escapeHtml = (value) => String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');

        const roleBadge = (role) => {
            if (!role) return '';
            return `<span class="badge text-bg-light border ms-1">${escapeHtml(role)}</span>`;
        };

        const renderCashDrawer = (data) => {
            const rows = [...(data.rows ?? []), data.reconciliation].filter(Boolean);
            const tr = rows.map((row) => {
                const action = row.is_reconciliation
                    ? ''
                    : `<a href="${escapeHtml(row.entries_url)}" class="small">View entries</a>`;
                const nameCell = row.is_reconciliation
                    ? `<strong>${escapeHtml(row.person)}</strong>`
                    : `${escapeHtml(row.person)}${roleBadge(row.role)}`;
                const rowClass = row.is_reconciliation ? 'table-secondary' : '';
                return `<tr class="${rowClass}">
                    <td>${nameCell}</td>
                    <td class="text-end">${escapeHtml(row.cash_in)}</td>
                    <td class="text-end">${escapeHtml(row.cash_out)}</td>
                    <td class="text-end">${escapeHtml(row.handovers)}</td>
                    <td class="text-end fw-semibold">${escapeHtml(row.net_cash_held)}</td>
                    <td>${action}</td>
                </tr>`;
            }).join('');

            return `<div class="table-responsive">
                <table class="table table-sm align-middle finance-drilldown-table mb-3">
                    <thead><tr>
                        <th>Person</th><th class="text-end">Cash In</th><th class="text-end">Cash Out</th>
                        <th class="text-end">Handovers</th><th class="text-end">Net Cash Held</th><th></th>
                    </tr></thead>
                    <tbody>${tr}</tbody>
                    <tfoot><tr>
                        <th>Total</th><th colspan="3"></th>
                        <th class="text-end">${escapeHtml(data.total)}</th><th></th>
                    </tr></tfoot>
                </table>
            </div>`;
        };

        const renderCollection = (data) => {
            if (data.empty_message) {
                return `<p class="text-muted mb-0">${escapeHtml(data.empty_message)}</p>`;
            }
            const tr = (data.rows ?? []).map((row) => {
                const details = (row.details ?? []).map((item) =>
                    `<li class="small">${escapeHtml(item.label)} · ${escapeHtml(item.amount)} · ${escapeHtml(item.at)}${item.remark ? ` · ${escapeHtml(item.remark)}` : ''}</li>`
                ).join('');
                const detailsBlock = details
                    ? `<details class="finance-drilldown-details mt-1"><summary class="small">Details</summary><ul class="mb-0 ps-3">${details}</ul></details>`
                    : '';
                return `<tr>
                    <td>${escapeHtml(row.person_name)}${roleBadge(row.role)}</td>
                    <td>${escapeHtml(row.mode)}</td>
                    <td class="text-end">${row.count}</td>
                    <td class="text-end fw-semibold">${escapeHtml(row.total)}</td>
                    <td>${escapeHtml(row.latest_time)}${detailsBlock}</td>
                </tr>`;
            }).join('');

            return `<div class="table-responsive">
                <table class="table table-sm align-middle finance-drilldown-table mb-3">
                    <thead><tr>
                        <th>Person</th><th>Mode</th><th class="text-end">Count</th>
                        <th class="text-end">Total Amount</th><th>Latest Time (IST)</th>
                    </tr></thead>
                    <tbody>${tr}</tbody>
                    <tfoot><tr>
                        <th colspan="3">Total</th>
                        <th class="text-end">${escapeHtml(data.total)}</th><th></th>
                    </tr></tfoot>
                </table>
            </div>`;
        };

        const renderExpense = (data) => {
            if (data.empty_message) {
                return `<p class="text-muted mb-0">${escapeHtml(data.empty_message)}</p>`;
            }
            const tr = (data.rows ?? []).map((row) => {
                const items = (row.items ?? []).map((item) => {
                    const receipt = item.receipt_url
                        ? ` · <a href="${escapeHtml(item.receipt_url)}" target="_blank" rel="noopener">Receipt</a>`
                        : '';
                    return `<li class="small">${escapeHtml(item.reference)} · ${escapeHtml(item.category)} · ${escapeHtml(item.amount)} · <span class="badge text-bg-light border">${escapeHtml(item.approval_status)}</span>${receipt}</li>`;
                }).join('');
                const itemsBlock = items
                    ? `<details class="finance-drilldown-details mt-1"><summary class="small">Today's items</summary><ul class="mb-0 ps-3">${items}</ul></details>`
                    : '';
                return `<tr>
                    <td>${escapeHtml(row.person_name)}${roleBadge(row.role)}</td>
                    <td class="text-end">${escapeHtml(row.cash_expenses_fmt)}</td>
                    <td class="text-end">${escapeHtml(row.bank_upi_expenses_fmt)}</td>
                    <td class="text-end">${row.count}</td>
                    <td>${escapeHtml(row.receipts)}</td>
                    <td class="text-end fw-semibold">${escapeHtml(row.total)}${itemsBlock}</td>
                </tr>`;
            }).join('');

            return `<div class="table-responsive">
                <table class="table table-sm align-middle finance-drilldown-table mb-3">
                    <thead><tr>
                        <th>Person</th><th class="text-end">Cash Expenses</th><th class="text-end">Bank/UPI</th>
                        <th class="text-end">Count</th><th>Receipts</th><th class="text-end">Total Amount</th>
                    </tr></thead>
                    <tbody>${tr}</tbody>
                    <tfoot><tr>
                        <th colspan="5">Total</th>
                        <th class="text-end">${escapeHtml(data.total)}</th>
                    </tr></tfoot>
                </table>
            </div>`;
        };

        const renderers = {
            cash_book_balance: renderCashDrawer,
            todays_collection: renderCollection,
            todays_expense: renderExpense,
        };

        const setActiveCard = (card, key) => {
            document.querySelectorAll('.finance-kpi-card--active').forEach((el) => el.classList.remove('finance-kpi-card--active'));
            activeCard = card;
            activeKey = key;
            card?.classList.add('finance-kpi-card--active');
        };

        const openDrilldown = async (card, key, url) => {
            setActiveCard(card, key);
            panel.classList.remove('d-none');
            loadingEl.classList.remove('d-none');
            bodyEl.innerHTML = '';
            titleEl.textContent = 'Breakdown';
            liveEl.textContent = 'Loading breakdown';

            try {
                const res = await fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    bodyEl.innerHTML = `<p class="text-danger mb-0">${escapeHtml(data.message ?? 'Unable to load breakdown.')}</p>`;
                    liveEl.textContent = 'Breakdown failed to load';
                    return;
                }
                titleEl.textContent = data.title ?? 'Breakdown';
                const render = renderers[key];
                bodyEl.innerHTML = render ? render(data) : '<p class="text-muted mb-0">No renderer for this breakdown.</p>';
                liveEl.textContent = `${data.title ?? 'Breakdown'} loaded`;
            } catch {
                bodyEl.innerHTML = '<p class="text-danger mb-0">Unable to load breakdown.</p>';
                liveEl.textContent = 'Breakdown failed to load';
            } finally {
                loadingEl.classList.add('d-none');
                panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        };

        document.querySelectorAll('[data-finance-drilldown-url]').forEach((card) => {
            const col = card.closest('[data-finance-kpi]');
            const key = col?.getAttribute('data-finance-kpi');
            const url = card.getAttribute('data-finance-drilldown-url');
            const activate = () => {
                if (!key || !url) return;
                if (activeKey === key && !panel.classList.contains('d-none')) {
                    panel.classList.add('d-none');
                    card.classList.remove('finance-kpi-card--active');
                    activeKey = null;
                    return;
                }
                void openDrilldown(card, key, url);
            };
            card.addEventListener('click', activate);
            card.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    activate();
                }
            });
        });

        document.querySelectorAll('[data-finance-href]').forEach((card) => {
            const href = card.getAttribute('data-finance-href');
            const go = () => { if (href) window.location.href = href; };
            card.addEventListener('click', go);
            card.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    go();
                }
            });
        });

        closeBtn?.addEventListener('click', () => {
            panel.classList.add('d-none');
            activeCard?.classList.remove('finance-kpi-card--active');
            activeCard = null;
            activeKey = null;
        });
    })();
    </script>
@endsection