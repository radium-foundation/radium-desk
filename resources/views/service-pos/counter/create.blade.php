@extends('layouts.app')

@section('title', 'Service counter')

@section('content')
    <div class="pos-counter-page">
        <p class="pos-section-eyebrow mb-1">Service POS</p>
        <div class="pos-counter-header mb-3">
            <h1 class="h3 mb-1">Service counter</h1>
            <p class="text-muted mb-0 small">Create an internal proforma (quote). This is <strong>not</strong> a GST invoice.</p>
        </div>

        @include('service-pos.partials.workspace-nav')

        @if($branches->isEmpty())
            <div class="alert alert-secondary">No active branches available.</div>
        @else
            @php
                $placeSameChecked = filter_var(old('place_of_supply_same_as_billing', '1'), FILTER_VALIDATE_BOOLEAN);
                $restoredServiceLines = [];
                foreach (is_array(old('lines')) ? old('lines') : [] as $restoredLine) {
                    if (! is_array($restoredLine)) {
                        continue;
                    }
                    $restoredDescription = trim((string) ($restoredLine['description'] ?? ''));
                    $restoredItemId = $restoredLine['service_item_id'] ?? null;
                    if (($restoredItemId === null || $restoredItemId === '') && $restoredDescription === '') {
                        continue;
                    }
                    $restoredServiceLines[] = $restoredLine;
                }
                $billingStateHint = old('billing_state');
                $billingStateHint = is_string($billingStateHint) && $billingStateHint !== '' ? $billingStateHint : '—';
            @endphp
            <form method="POST" action="{{ route('service-pos.quotes.store') }}" id="service-pos-form">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <div class="row g-3">
                    <div class="col-lg-7 pos-counter-main">
                        <div class="card pos-counter-card mb-3">
                            <div class="card-header pos-counter-card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
                                <h2 class="h6 mb-0">Add services</h2>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="svc-add-custom">Add custom line</button>
                            </div>
                            <div class="card-body">
                                <div class="row g-2 mb-3">
                                    <div class="col-md-4">
                                        <label class="form-label visually-hidden" for="svc-category-filter">Category</label>
                                        <select id="svc-category-filter" class="form-select">
                                            <option value="">All categories</option>
                                            @foreach($categories as $category)
                                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-8">
                                        <label class="form-label" for="svc-item-search">Search services</label>
                                        <div class="pos-product-search-wrap">
                                            <span class="pos-product-search-icon" aria-hidden="true">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M11.742 10.344a6.5 6.5 0 1 0-1.397 1.398h-.001l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85zm-5.242 1.156a5 5 0 1 1 0-10 5 5 0 0 1 0 10z"/></svg>
                                            </span>
                                            <input type="search" id="svc-item-search" class="form-control pos-product-search-input" placeholder="Search service code or name" autocomplete="off">
                                            <kbd class="pos-product-search-kbd" aria-hidden="true">/</kbd>
                                        </div>
                                    </div>
                                </div>
                                <div id="svc-search-results" class="list-group svc-search-results mb-3"></div>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0 pos-cart-table">
                                        <thead class="table-light">
                                            <tr>
                                                <th scope="col">Service</th>
                                                <th scope="col">SAC</th>
                                                <th scope="col" class="text-end">Qty</th>
                                                <th scope="col" class="text-end">Ex-GST</th>
                                                <th scope="col" class="text-end">GST%</th>
                                                <th scope="col" class="text-end">Line</th>
                                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                                            </tr>
                                        </thead>
                                        <tbody id="svc-cart-body">
                                            @foreach($restoredServiceLines as $index => $line)
                                                <tr>
                                                    <td>{{ $line['description'] ?? '' }}</td>
                                                    <td>{{ ($line['sac_code'] ?? '') !== '' ? $line['sac_code'] : '—' }}</td>
                                                    <td class="text-end"><input type="number" name="lines[{{ $index }}][qty]" min="1" max="9999" step="1" required class="form-control form-control-sm text-end svc-qty" data-index="{{ $index }}" value="{{ (int) ($line['qty'] ?? 1) }}"></td>
                                                    <td class="text-end"><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end svc-price" data-index="{{ $index }}" value="{{ number_format((float) ($line['unit_price_ex_gst'] ?? 0), 2, '.', '') }}"></td>
                                                    <td class="text-end">{{ $line['gst_rate'] ?? 0 }}%</td>
                                                    <td class="text-end" data-line-total="{{ $index }}"></td>
                                                    <td><button type="button" class="btn btn-sm btn-link text-danger" data-remove="{{ $index }}">Remove</button></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div id="svc-line-fields">
                                    @foreach($restoredServiceLines as $index => $line)
                                        <input type="hidden" name="lines[{{ $index }}][service_item_id]" value="{{ $line['service_item_id'] ?? '' }}">
                                        <input type="hidden" name="lines[{{ $index }}][description]" value="{{ $line['description'] ?? '' }}">
                                        <input type="hidden" name="lines[{{ $index }}][unit_price_ex_gst]" value="{{ $line['unit_price_ex_gst'] ?? 0 }}">
                                        <input type="hidden" name="lines[{{ $index }}][sac_code]" value="{{ $line['sac_code'] ?? '' }}">
                                        <input type="hidden" name="lines[{{ $index }}][gst_rate]" value="{{ $line['gst_rate'] ?? 0 }}">
                                        <input type="hidden" name="lines[{{ $index }}][discount]" value="{{ $line['discount'] ?? 0 }}">
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-5 pos-counter-checkout-rail">
                        <div class="card pos-counter-card mb-3">
                            <div class="card-header pos-counter-card-header">
                                <h2 class="h6 mb-0">Customer</h2>
                            </div>
                            <div class="card-body">
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="svc-customer-name">Name</label>
                                        <input name="customer_name" id="svc-customer-name" class="form-control" required value="{{ old('customer_name') }}" autocomplete="off">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="svc-customer-phone">Phone</label>
                                        <input name="customer_phone" id="svc-customer-phone" class="form-control" required value="{{ old('customer_phone') }}" autocomplete="off">
                                    </div>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="svc-customer-email">Email</label>
                                        <input name="customer_email" id="svc-customer-email" type="email" class="form-control" value="{{ old('customer_email') }}" autocomplete="off">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="svc-buyer-gstin">GSTIN</label>
                                        <input name="buyer_gstin" id="svc-buyer-gstin" class="form-control" value="{{ old('buyer_gstin') }}">
                                    </div>
                                </div>
                                <p class="small text-muted mb-2">Search by name, phone, or email to select an existing customer.</p>
                                <div id="svc-customer-results" class="list-group mb-2 d-none pos-customer-lookup-results"></div>
                                <p class="small text-muted mb-2" id="svc-customer-status"></p>
                                <div id="pos-customer-lookup-root" class="d-none" data-config='@json($customerLookupConfig)'></div>
                                <hr class="pos-section-divider my-3">
                                <p class="pos-section-divider-label small text-muted text-uppercase fw-semibold mb-3">Billing &amp; GST details</p>
                                <div class="mb-2">
                                    <label class="form-label" for="svc-billing-address">Billing address</label>
                                    <textarea name="billing_address" id="svc-billing-address" class="form-control" rows="2">{{ old('billing_address') }}</textarea>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-7">
                                        <label class="form-label" for="svc-billing-city">Billing city</label>
                                        <input name="billing_city" id="svc-billing-city" class="form-control" value="{{ old('billing_city') }}" maxlength="120" autocomplete="off">@error('billing_city')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-5">
                                        <label class="form-label" for="svc-billing-pincode">Billing PIN</label>
                                        <input name="billing_pincode" id="svc-billing-pincode" class="form-control" value="{{ old('billing_pincode') }}" maxlength="6" inputmode="numeric" autocomplete="off">@error('billing_pincode')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="svc-billing-state">Billing state</label>
                                        <select name="billing_state" id="svc-billing-state" class="form-select" required>
                                            <option value="" @selected(old('billing_state') === null || old('billing_state') === '')>Select billing state</option>
                                            @foreach($placeOfSupplyStates as $state)
                                                <option value="{{ $state }}" @selected(old('billing_state') === $state)>{{ $state }}</option>
                                            @endforeach
                                        </select>
                                        @error('billing_state')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Branch</label>
                                        <select name="branch_id" class="form-select" required>
                                            @foreach($branches as $branch)
                                                <option value="{{ $branch->id }}" @selected((int) ($operatingBranch?->id) === (int) $branch->id)>{{ $branch->code }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="mb-2">
                                    <input type="hidden" name="place_of_supply_same_as_billing" value="0">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="place_of_supply_same_as_billing" id="svc-place-same-as-billing" value="1" @checked($placeSameChecked)>
                                        <label class="form-check-label" for="svc-place-same-as-billing">Place of supply same as billing</label>
                                    </div>
                                    <p class="small text-muted mb-1" id="svc-place-same-hint" @if(! $placeSameChecked) hidden @endif>Using billing state: {{ $billingStateHint }}</p>
                                    <div id="svc-place-manual" @if($placeSameChecked) hidden @endif>
                                        <label class="form-label" for="svc-place-of-supply">Place of supply</label>
                                        <select name="place_of_supply_state" id="svc-place-of-supply" class="form-select" @disabled($placeSameChecked) @required(! $placeSameChecked)>
                                            <option value="" @selected(old('place_of_supply_state') === null || old('place_of_supply_state') === '')>Select place of supply</option>
                                            @foreach($placeOfSupplyStates as $state)
                                                <option value="{{ $state }}" @selected(old('place_of_supply_state') === $state)>{{ $state }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    @error('place_of_supply_state')<div class="text-danger small">{{ $message }}</div>@enderror
                                </div>
                                <div class="mb-0">
                                    <label class="form-label" for="svc-payment-reference">PO / Reference Number</label>
                                    <input name="payment_reference" id="svc-payment-reference" class="form-control" value="{{ old('payment_reference') }}" maxlength="128" autocomplete="off">
                                </div>
                            </div>
                        </div>
                        <div class="card pos-counter-card pos-checkout-summary">
                            <div class="card-header pos-counter-card-header">
                                <h2 class="h6 mb-0">Totals</h2>
                            </div>
                            <div class="card-body">
                                <div class="pos-totals-breakdown">
                                    <div class="pos-totals-row d-flex justify-content-between align-items-center">
                                        <span class="text-muted">Subtotal (ex-GST)</span>
                                        <strong id="svc-subtotal">₹0.00</strong>
                                    </div>
                                    <div class="pos-totals-row d-flex justify-content-between align-items-center">
                                        <span class="text-muted">Tax</span>
                                        <strong id="svc-tax">₹0.00</strong>
                                    </div>
                                    <div class="pos-totals-row pos-totals-total d-flex justify-content-between align-items-center fw-semibold fs-5 mt-3 pt-3 border-top">
                                        <span>Total</span>
                                        <strong id="svc-total">₹0.00</strong>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-primary btn-lg fw-semibold w-100 mt-3">Create internal proforma</button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        @endif
    </div>
@endsection

@push('styles')
    @if($branches->isNotEmpty())
        <style>
            .pos-counter-page {
                --pos-radius: 12px;
                --pos-border: 1px solid #e5e7eb;
                --pos-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
                --pos-focus-ring: 0 0 0 0.2rem rgba(37, 99, 235, 0.15);
            }

            .pos-counter-page .pos-section-eyebrow {
                font-size: 0.75rem;
                letter-spacing: 0.06em;
                text-transform: uppercase;
                font-weight: 600;
                color: #6b7280;
            }

            .pos-counter-page .pos-counter-card {
                border: var(--pos-border);
                border-radius: var(--pos-radius);
                box-shadow: var(--pos-shadow);
                background: #fff;
                overflow: visible;
            }

            .pos-counter-page .pos-counter-card-header {
                background: #f9fafb;
                border-bottom: var(--pos-border);
                padding: 0.65rem 1rem;
            }

            .pos-counter-page .pos-counter-card-header h2 {
                font-size: 0.8125rem;
                letter-spacing: 0.04em;
                text-transform: uppercase;
                font-weight: 600;
                color: #374151;
            }

            .pos-counter-page .form-control:focus,
            .pos-counter-page .form-select:focus {
                border-color: #93c5fd;
                box-shadow: var(--pos-focus-ring);
            }

            .pos-counter-page .pos-product-search-wrap {
                position: relative;
            }

            .pos-counter-page .pos-product-search-icon {
                position: absolute;
                left: 0.875rem;
                top: 50%;
                transform: translateY(-50%);
                color: #9ca3af;
                pointer-events: none;
                display: flex;
            }

            .pos-counter-page .pos-product-search-input {
                padding-left: 2.5rem;
                padding-right: 2.75rem;
            }

            .pos-counter-page .pos-product-search-kbd {
                position: absolute;
                right: 0.65rem;
                top: 50%;
                transform: translateY(-50%);
                font-size: 0.7rem;
                padding: 0.15rem 0.4rem;
                border-radius: 0.35rem;
                border: 1px solid #e5e7eb;
                background: #f3f4f6;
                color: #6b7280;
                line-height: 1.2;
            }

            .pos-counter-page .svc-search-results,
            .pos-counter-page #svc-search-results {
                max-height: 16rem;
                overflow-y: auto;
                border: var(--pos-border);
                border-radius: 0.5rem;
                box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
            }

            .pos-counter-page .svc-search-results:empty,
            .pos-counter-page #svc-search-results:empty {
                border: none;
                box-shadow: none;
            }

            .pos-counter-page #svc-search-results .list-group-item:hover {
                background-color: #f3f4f6;
            }

            .pos-counter-page .pos-cart-table thead th {
                font-size: 0.75rem;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                color: #6b7280;
                font-weight: 600;
                padding: 0.5rem 0.75rem;
                white-space: nowrap;
            }

            .pos-counter-page .pos-cart-table tbody td {
                padding: 0.65rem 0.75rem;
                vertical-align: middle;
            }

            .pos-counter-page #svc-subtotal,
            .pos-counter-page #svc-tax,
            .pos-counter-page #svc-total,
            .pos-counter-page .pos-cart-table .text-end,
            .pos-counter-page .svc-qty,
            .pos-counter-page .svc-price {
                font-variant-numeric: tabular-nums;
            }

            .pos-counter-page .pos-section-divider {
                border-color: #e5e7eb;
                opacity: 1;
            }

            .pos-counter-page .pos-section-divider-label {
                font-size: 0.7rem;
                letter-spacing: 0.05em;
            }

            .pos-counter-page .pos-customer-lookup-results {
                position: relative;
                z-index: 30;
                max-height: 16rem;
                overflow-y: auto;
                border: var(--pos-border);
                border-radius: 0.5rem;
                box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
            }

            .pos-counter-page .pos-totals-row {
                font-size: 0.9375rem;
                padding: 0.2rem 0;
            }

            .pos-counter-page .pos-checkout-summary {
                box-shadow: 0 4px 14px rgba(15, 23, 42, 0.07);
            }

            .pos-counter-page .pos-totals-total {
                color: #111827;
            }

            .pos-counter-page .pos-totals-total #svc-total {
                color: #1d4ed8;
            }

            @media (min-width: 992px) {
                .pos-counter-page .pos-counter-checkout-rail {
                    position: sticky;
                    top: 1rem;
                    align-self: flex-start;
                    z-index: 5;
                }
            }
        </style>
    @endif
@endpush

@push('scripts')
@vite('resources/js/pages/pos-customer-lookup-bootstrap.js')
<script>
(() => {
    const searchUrl = @json($searchItemsUrl);
    const cart = [];
    const cartBody = document.getElementById('svc-cart-body');
    const lineFields = document.getElementById('svc-line-fields');
    const searchInput = document.getElementById('svc-item-search');
    const categoryFilter = document.getElementById('svc-category-filter');
    const results = document.getElementById('svc-search-results');
    const sameAsBilling = document.getElementById('svc-place-same-as-billing');
    const placeSelect = document.getElementById('svc-place-of-supply');
    const placeManual = document.getElementById('svc-place-manual');
    const placeHint = document.getElementById('svc-place-same-hint');
    const billingState = document.getElementById('svc-billing-state');

    function moneyAmount(n) { return Number(n).toFixed(2); }
    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }
    function money(n) { return '₹' + moneyAmount(n); }
    // service-pos-line-pricing:start
    function roundMoney(amount) {
        const value = Number(amount);
        if (!Number.isFinite(value)) {
            return 0;
        }
        const sign = value < 0 ? -1 : 1;
        return sign * Math.round(Math.abs(value) * 100) / 100;
    }
    function priceServiceLine(line) {
        const unit = roundMoney(line.unit_price_ex_gst);
        const discount = roundMoney(line.discount || 0);
        const gstRate = roundMoney(line.gst_rate);
        const lineSubtotal = roundMoney(unit * line.qty);
        const taxable = roundMoney(lineSubtotal - discount);
        const tax = roundMoney(taxable * (gstRate / 100));
        const total = roundMoney(taxable + tax);
        return { lineSubtotal, taxable, tax, total };
    }
    function parseQty(raw) {
        if (typeof raw !== 'string' || !/^[0-9]+$/.test(raw)) {
            return null;
        }
        const qty = Number(raw);
        if (!Number.isInteger(qty) || qty < 1 || qty > 9999) {
            return null;
        }
        return qty;
    }
    // service-pos-line-pricing:end
    function syncLineFields() {
        lineFields.innerHTML = cart.map((line, i) => `
            <input type="hidden" name="lines[${i}][service_item_id]" value="${escapeHtml(line.service_item_id || '')}">
            <input type="hidden" name="lines[${i}][description]" value="${escapeHtml(line.description)}">
            <input type="hidden" name="lines[${i}][unit_price_ex_gst]" value="${escapeHtml(line.unit_price_ex_gst)}">
            <input type="hidden" name="lines[${i}][sac_code]" value="${escapeHtml(line.sac_code || '')}">
            <input type="hidden" name="lines[${i}][gst_rate]" value="${escapeHtml(line.gst_rate)}">
            <input type="hidden" name="lines[${i}][discount]" value="${escapeHtml(line.discount || 0)}">
        `).join('');
    }
    function renderTotals() {
        let subtotal = 0, tax = 0, total = 0;
        cart.forEach(line => {
            const priced = priceServiceLine(line);
            subtotal = roundMoney(subtotal + priced.lineSubtotal);
            tax = roundMoney(tax + priced.tax);
            total = roundMoney(total + priced.total);
        });
        document.getElementById('svc-subtotal').textContent = money(subtotal);
        document.getElementById('svc-tax').textContent = money(tax);
        document.getElementById('svc-total').textContent = money(total);
    }
    function renderCart() {
        cartBody.innerHTML = cart.map((line, i) => `
            <tr>
                <td>${escapeHtml(line.description)}</td>
                <td>${escapeHtml(line.sac_code || '—')}</td>
                <td class="text-end"><input type="number" name="lines[${i}][qty]" min="1" max="9999" step="1" required class="form-control form-control-sm text-end svc-qty" data-index="${i}" value="${line.qty}"></td>
                <td class="text-end"><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end svc-price" data-index="${i}" value="${moneyAmount(line.unit_price_ex_gst)}"></td>
                <td class="text-end">${line.gst_rate}%</td>
                <td class="text-end" data-line-total="${i}">${moneyAmount(priceServiceLine(line).total)}</td>
                <td><button type="button" class="btn btn-sm btn-link text-danger" data-remove="${i}">Remove</button></td>
            </tr>`).join('');
        syncLineFields();
        renderTotals();
    }
    cartBody.addEventListener('click', (event) => {
        const btn = event.target.closest('[data-remove]');
        if (!btn) {
            return;
        }
        cart.splice(Number(btn.dataset.remove), 1);
        renderCart();
    });
    cartBody.addEventListener('input', (event) => {
        const field = event.target;
        const index = parseInt(field.dataset.index, 10);
        if (Number.isNaN(index) || !cart[index]) {
            return;
        }
        if (field.classList.contains('svc-qty')) {
            const qty = parseQty(field.value);
            if (qty === null) {
                field.setCustomValidity('Enter a whole quantity from 1 to 9999.');
                return;
            }
            field.setCustomValidity('');
            cart[index].qty = qty;
            const totalCell = cartBody.querySelector(`[data-line-total="${index}"]`);
            if (totalCell) {
                totalCell.textContent = moneyAmount(priceServiceLine(cart[index]).total);
            }
            renderTotals();
            return;
        }
        if (!field.classList.contains('svc-price')) {
            return;
        }
        cart[index].unit_price_ex_gst = Math.max(0, parseFloat(field.value) || 0);
        const totalCell = cartBody.querySelector(`[data-line-total="${index}"]`);
        if (totalCell) {
            totalCell.textContent = moneyAmount(priceServiceLine(cart[index]).total);
        }
        renderTotals();
        syncLineFields();
    });
    document.getElementById('service-pos-form')?.addEventListener('submit', (event) => {
        const qtyFields = cartBody.querySelectorAll('.svc-qty');
        for (const field of qtyFields) {
            if (parseQty(field.value) === null) {
                field.setCustomValidity('Enter a whole quantity from 1 to 9999.');
                field.reportValidity();
                event.preventDefault();
                return;
            }
            field.setCustomValidity('');
        }
    });
    function addLine(line) { cart.push(line); renderCart(); }
    async function search() {
        const q = searchInput.value.trim();
        if (q.length < 1) { results.innerHTML = ''; return; }
        const params = new URLSearchParams({ q, category_id: categoryFilter.value || '' });
        const res = await fetch(`${searchUrl}?${params}`);
        const data = await res.json();
        results.innerHTML = data.items.map(item => `
            <button type="button" class="list-group-item list-group-item-action" data-item='${JSON.stringify(item)}'>
                <div class="fw-semibold">${item.name}</div>
                <div class="small text-muted">${item.category || ''} · SAC ${item.sac_code || '—'} · ₹${item.price_ex_gst} ex-GST</div>
            </button>`).join('');
        results.querySelectorAll('[data-item]').forEach(btn => btn.addEventListener('click', () => {
            const item = JSON.parse(btn.dataset.item);
            addLine({ service_item_id: item.id, description: item.name, qty: 1, unit_price_ex_gst: item.price_ex_gst, sac_code: item.sac_code, gst_rate: item.gst_rate, discount: 0 });
            results.innerHTML = '';
            searchInput.value = '';
        }));
    }
    searchInput?.addEventListener('input', search);
    categoryFilter?.addEventListener('change', search);
    document.addEventListener('keydown', function (event) {
        if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey) {
            return;
        }
        const target = event.target;
        if (!target || !(target instanceof Element)) {
            return;
        }
        if (target.closest('input, textarea, select, [contenteditable="true"]')) {
            return;
        }
        if (!searchInput) {
            return;
        }
        event.preventDefault();
        searchInput.focus();
    });
    document.getElementById('svc-add-custom')?.addEventListener('click', () => {
        const desc = prompt('Custom service description');
        if (!desc) return;
        const price = Number(prompt('Price ex-GST', '0') || 0);
        const sac = prompt('SAC (6 digits)', '998313') || '';
        const gst = Number(prompt('GST %', '18') || 18);
        addLine({ service_item_id: null, description: desc, qty: 1, unit_price_ex_gst: price, sac_code: sac, gst_rate: gst, discount: 0 });
    });
    function syncPlaceOfSupplyUi() {
        if (!sameAsBilling || !placeSelect || !placeManual || !placeHint) {
            return;
        }
        const same = sameAsBilling.checked;
        placeManual.hidden = same;
        placeHint.hidden = !same;
        placeSelect.disabled = same;
        placeSelect.required = !same;
        const selected = billingState?.value || '—';
        placeHint.textContent = `Using billing state: ${selected}`;
    }
    sameAsBilling?.addEventListener('change', syncPlaceOfSupplyUi);
    billingState?.addEventListener('change', syncPlaceOfSupplyUi);
    syncPlaceOfSupplyUi();
    const restoredLines = @json(old('lines', []));
    if (Array.isArray(restoredLines)) {
        restoredLines.forEach((line) => {
            if (!line || typeof line !== 'object') {
                return;
            }
            const description = String(line.description ?? '');
            const serviceItemId = line.service_item_id === null || line.service_item_id === undefined || String(line.service_item_id) === ''
                ? null
                : line.service_item_id;
            if (serviceItemId === null && description.trim() === '') {
                return;
            }
            cart.push({
                service_item_id: serviceItemId,
                description,
                sac_code: String(line.sac_code ?? ''),
                qty: parseQty(String(line.qty ?? '')) ?? 1,
                unit_price_ex_gst: Math.max(0, Number(line.unit_price_ex_gst) || 0),
                discount: Math.max(0, Number(line.discount) || 0),
                gst_rate: Number(line.gst_rate) || 0,
            });
        });
    }
    if (cart.length > 0) {
        renderCart();
    }
})();
</script>
@endpush