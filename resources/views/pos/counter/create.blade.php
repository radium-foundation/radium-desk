@extends('layouts.app')

@section('title', 'POS counter')

@section('content')
    <div class="pos-counter-page">
    <p class="pos-section-eyebrow text-muted mb-1">POS</p>
    <div class="pos-counter-header mb-3 d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div class="pos-counter-header-copy">
            <h1 class="h3 mb-1">Retail counter</h1>
            <p class="text-muted mb-0 small">Search products, add them to the cart, then complete the sale. Stock is taken only when the sale succeeds.</p>
        </div>
        @if($branches->isNotEmpty())
            <form method="GET" action="{{ route('pos.counter.create') }}" class="pos-branch-bar d-flex align-items-center gap-2 ms-lg-auto flex-shrink-0">
                <label class="pos-section-eyebrow mb-0" for="operating_branch_id">Selling from</label>
                <select
                    name="branch_id"
                    id="operating_branch_id"
                    class="form-select form-select-sm"
                    style="width: auto; min-width: 14rem; max-width: 22rem"
                    onchange="this.form.submit()"
                    @disabled($branches->count() === 1)
                >
                    @foreach($branches as $branch)
                        <option value="{{ $branch->id }}" @selected((int) ($operatingBranch?->id) === (int) $branch->id)>{{ $branch->codeAndNameLabel() }}</option>
                    @endforeach
                </select>
            </form>
        @endif
    </div>

    @include('pos.partials.workspace-nav', ['active' => 'counter'])
    @include('inventory.partials.branch-scope-empty')

    @if($branches->isEmpty())
        <div class="alert alert-secondary">No active branches are available for this login.</div>
    @elseif($operatingBranch)
            <form method="POST" action="{{ route('pos.counter.store') }}" id="pos-counter-form">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $operatingBranch->id }}">
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                <div class="row g-3">
                    <div class="col-lg-7 pos-counter-main">
                        <div class="card pos-counter-card mb-3">
                            <div class="card-header pos-counter-card-header">
                                <h2 class="h6 mb-0">Add products</h2>
                            </div>
                            <div class="card-body">
                                <label class="form-label visually-hidden" for="pos-product-search">Product / SKU search</label>
                                <div class="pos-product-search-wrap">
                                    <span class="pos-product-search-icon" aria-hidden="true">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M11.742 10.344a6.5 6.5 0 1 0-1.397 1.398h-.001l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85zm-5.242 1.156a5 5 0 1 1 0-10 5 5 0 0 1 0 10z"/></svg>
                                    </span>
                                    <input type="search" id="pos-product-search" class="form-control pos-product-search-input" placeholder="Type SKU or name" autocomplete="off">
                                </div>
                                <div id="pos-product-results" class="list-group pos-product-results mt-2 d-none"></div>
                                @error('lines')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
                            </div>
                        </div>

                        <div class="card pos-counter-card pos-serial-card mb-3" id="pos-serial-card" hidden>
                            <div class="card-header pos-serial-card-header">
                                <h2 class="h6 mb-0" id="pos-serial-heading">Available serials</h2>
                            </div>
                            <div class="card-body">
                                <div id="pos-serial-selected-wrap" hidden>
                                    <div class="small fw-semibold mb-2" id="pos-serial-selected-heading">Selected serials (0)</div>
                                    <div id="pos-serial-selected" class="d-flex flex-wrap gap-2 mb-3"></div>
                                </div>
                                <label class="form-label" for="pos-serial-entry">Add serials</label>
                                <textarea id="pos-serial-entry" class="form-control font-monospace" rows="4" placeholder="Paste or type serial numbers…" autocomplete="off"></textarea>
                                <p class="small text-muted mb-2 mt-1">Separate with newlines, commas, semicolons, or spaces. One serial is one unit.</p>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="pos-serial-submit">Validate and add</button>
                                <div id="pos-serial-feedback" class="small mt-2" hidden></div>
                                <label class="form-label mt-3" for="pos-serial-filter">Browse available</label>
                                <input type="search" id="pos-serial-filter" class="form-control form-control-sm" placeholder="Filter available serials..." autocomplete="off">
                                <div id="pos-serial-results" class="list-group pos-serial-results mt-2"></div>
                                <p class="small text-muted mb-0 mt-2">Sold or reserved serials will not appear in browse.</p>
                            </div>
                        </div>

                        <div class="card pos-counter-card">
                            <div class="card-header pos-counter-card-header d-flex align-items-center justify-content-between">
                                <h2 class="h6 mb-0">Cart</h2>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0 pos-cart-table">
                                        <thead class="table-light">
                                            <tr>
                                                <th scope="col">Item</th>
                                                <th scope="col" class="text-end">Qty</th>
                                                <th scope="col" class="text-end">Price</th>
                                                <th scope="col" class="text-end">Disc.</th>
                                                <th scope="col" class="text-end" title="GST-inclusive line total">Line (incl. GST)</th>
                                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                                            </tr>
                                        </thead>
                                        <tbody id="pos-cart-body">
                                            <tr id="pos-cart-empty">
                                                <td colspan="6" class="pos-cart-empty-state text-muted text-center py-5">Cart is empty. Search a product to add it.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div id="pos-cart-fields" class="d-none"></div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-5 pos-counter-checkout-rail">
                        <div class="card pos-counter-card mb-3">
                            <div class="card-header pos-counter-card-header">
                                <h2 class="h6 mb-0">Customer</h2>
                            </div>
                            <div class="card-body">
                                @include('pos.partials.customer-identity-conflict')
                                <div class="mb-2">
                                    <label class="form-label" for="pos_order_id_lookup">Fetch by Order ID</label>
                                    <div class="input-group">
                                        <input type="text" id="pos_order_id_lookup" class="form-control" placeholder="RBP3525, RD…, RDS…, POS-…" autocomplete="off">
                                        <button type="button" class="btn btn-outline-primary" id="pos-order-id-fetch">Fetch</button>
                                    </div>
                                    <p class="small text-muted mb-0 mt-1" id="pos-order-id-status"></p>
                                </div>
                                <p class="small mb-2 d-none" id="pos-radium-money-badge"></p>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="customer_phone">Phone</label>
                                        <input type="text" name="customer_phone" id="customer_phone" class="form-control" required value="{{ old('customer_phone') }}" autocomplete="off">
                                        @error('customer_phone')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="customer_name">Name</label>
                                        <input type="text" name="customer_name" id="customer_name" class="form-control" required value="{{ old('customer_name') }}" autocomplete="off">
                                        @error('customer_name')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="customer_email">Email</label>
                                        <input type="email" name="customer_email" id="customer_email" class="form-control" value="{{ old('customer_email') }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="buyer_gstin">Buyer GSTIN</label>
                                        <input type="text" name="buyer_gstin" id="buyer_gstin" class="form-control" value="{{ old('buyer_gstin') }}" maxlength="32" autocomplete="off" placeholder="Optional — leave blank for B2C">
                                        @error('buyer_gstin')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div id="pos-customer-results" class="list-group mb-2 d-none pos-customer-lookup-results"></div>
                                <p class="small text-muted mb-2" id="pos-customer-status"></p>
                                <div id="pos-customer-lookup-root" class="d-none" data-config='@json($customerLookupConfig)'></div>
                                <hr class="pos-section-divider my-3">
                                <p class="pos-section-divider-label small text-muted text-uppercase fw-semibold mb-3">Billing &amp; GST details</p>
                                <div class="mb-2">
                                    <label class="form-label" for="billing_address">Billing address</label>
                                    <textarea name="billing_address" id="billing_address" class="form-control" rows="2" maxlength="1000">{{ old('billing_address', $defaultBillingAddress) }}</textarea>
                                    @error('billing_address')<div class="text-danger small">{{ $message }}</div>@enderror
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-7">
                                        <label class="form-label" for="billing_city">Billing city</label>
                                        <input type="text" name="billing_city" id="billing_city" class="form-control" value="{{ old('billing_city') }}" maxlength="120" autocomplete="off">
                                        @error('billing_city')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-5">
                                        <label class="form-label" for="billing_pincode">Billing PIN</label>
                                        <input type="text" name="billing_pincode" id="billing_pincode" class="form-control" value="{{ old('billing_pincode') }}" maxlength="6" inputmode="numeric" autocomplete="off">
                                        @error('billing_pincode')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="billing_state">Billing state</label>
                                        <select name="billing_state" id="billing_state" class="form-select">
                                            <option value="">Select billing state (required for B2B)</option>
                                            @foreach($placeOfSupplyStates as $state)
                                                <option value="{{ $state }}" @selected(old('billing_state') === $state)>{{ $state }}</option>
                                            @endforeach
                                        </select>
                                        @error('billing_state')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="place_of_supply_state">Place of supply</label>
                                        <select name="place_of_supply_state" id="place_of_supply_state" class="form-select" aria-describedby="pos-gstin-pos-warning pos-place-of-supply-hint">
                                            <option value="">Select state (required for B2B GST invoice)</option>
                                            @foreach($placeOfSupplyStates as $state)
                                                <option value="{{ $state }}" @selected(old('place_of_supply_state', $defaultPlaceOfSupplyState) === $state)>{{ $state }}</option>
                                            @endforeach
                                        </select>
                                        @error('place_of_supply_state')<div class="text-danger small">{{ $message }}</div>@enderror
                                        <p id="pos-place-of-supply-hint" class="small text-muted mb-1 mt-1">
                                            <button type="button" class="btn btn-link btn-sm p-0 align-baseline d-none" id="pos-use-billing-state-for-pos">Use billing state as place of supply</button>
                                        </p>
                                        <div id="pos-gstin-pos-warning" class="small text-warning d-none" role="status"></div>
                                    </div>
                                </div>
                                <p class="small text-muted mb-0 mt-2">Search by name, phone, or email. These values are stored on the sale for Finance Hub. Completing the sale does not issue a GST invoice.</p>
                            </div>
                        </div>

                        <div class="card pos-counter-card mb-3">
                            <div class="card-header pos-counter-card-header">
                                <h2 class="h6 mb-0">Payment</h2>
                            </div>
                            <div class="card-body">
                                <div class="border rounded p-2 mb-2 d-none" id="pos-wallet-apply-wrap">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" id="pos-apply-wallet" value="1">
                                        <label class="form-check-label" for="pos-apply-wallet">Apply Radium Money Wallet</label>
                                    </div>
                                    <label class="form-label" for="wallet_amount">Wallet amount</label>
                                    <input type="number" step="0.01" min="0" name="wallet_amount" id="wallet_amount" class="form-control" value="{{ old('wallet_amount', 0) }}">
                                    @error('wallet_amount')<div class="text-danger small">{{ $message }}</div>@enderror
                                    <p class="small text-muted mb-0 mt-1" id="pos-wallet-remaining">Remaining payable: ₹0.00</p>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="payment_method">Payment method</label>
                                        <select name="payment_method" id="payment_method" class="form-select" required>
                                            @foreach($posPaymentMethods as $method)
                                                <option value="{{ $method }}" @selected(old('payment_method', \App\Http\Controllers\Pos\CounterController::POS_PAYMENT_METHOD_UNPAID) === $method)>{{ $method }}</option>
                                            @endforeach
                                        </select>
                                        @error('payment_method')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-6" id="payment-reference-wrap">
                                        <label class="form-label" for="payment_reference">Reference</label>
                                        <input type="text" name="payment_reference" id="payment_reference" class="form-control" value="{{ old('payment_reference') }}">
                                    </div>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label" for="discount">Header discount</label>
                                        <input type="number" step="0.01" min="0" name="discount" id="discount" class="form-control" value="{{ old('discount', 0) }}">
                                        @error('discount')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="shipping_amount">Shipping (pre-tax)</label>
                                        <input type="number" step="0.01" min="0" name="shipping_amount" id="shipping_amount" class="form-control" value="{{ old('shipping_amount', 0) }}">
                                        @error('shipping_amount')<div class="text-danger small">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div>
                                    <label class="form-label" for="notes">Notes</label>
                                    <input type="text" name="notes" id="notes" class="form-control" value="{{ old('notes') }}">
                                </div>
                            </div>
                        </div>

                        <div class="card pos-counter-card pos-checkout-summary mb-3">
                            <div class="card-header pos-counter-card-header">
                                <h2 class="h6 mb-0">Checkout</h2>
                            </div>
                            <div class="card-body">
                                <div class="pos-totals-breakdown">
                                    <div class="pos-totals-row d-flex justify-content-between"><span class="text-muted">Subtotal</span><span id="pos-subtotal">0.00</span></div>
                                    <div class="pos-totals-row d-flex justify-content-between"><span class="text-muted">Discount</span><span id="pos-discount">0.00</span></div>
                                    <div class="pos-totals-row d-flex justify-content-between"><span class="text-muted">Shipping</span><span id="pos-shipping">0.00</span></div>
                                    <div class="pos-totals-row d-flex justify-content-between"><span class="text-muted">Tax</span><span id="pos-tax">0.00</span></div>
                                    <div class="pos-totals-row pos-totals-total d-flex justify-content-between align-items-center fw-semibold fs-5 mt-3 pt-3 border-top"><span>Total</span><span id="pos-total">0.00</span></div>
                                </div>
                                <p class="small text-muted mb-3 mt-2">Internal invoice only — not a GST e-invoice.</p>
                                <button class="btn btn-primary btn-lg fw-semibold w-100" id="pos-complete" type="submit">Complete sale</button>
                                <div class="row g-2 mt-2">
                                    <div class="col-6">
                                        <a href="{{ route('pos.sales.index') }}" class="btn btn-sm btn-outline-secondary w-100">Sale history</a>
                                    </div>
                                    <div class="col-6">
                                        <a href="{{ route('pos.upi.intents.index') }}" class="btn btn-sm btn-outline-secondary w-100">Recover pending UPI</a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>

            <div class="modal fade pos-unpaid-modal" id="pos-unpaid-confirm-modal" tabindex="-1" aria-labelledby="pos-unpaid-confirm-modal-label" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title h5" id="pos-unpaid-confirm-modal-label">Payment not received</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-0">This sale will be completed as Unpaid. No payment will be recorded.</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="pos-unpaid-confirm-submit">Complete as Unpaid</button>
                        </div>
                    </div>
                </div>
            </div>
    @endif
    </div>
@endsection

@push('scripts')
    @if($operatingBranch)
        @vite('resources/js/pages/pos-customer-lookup-bootstrap.js')
        <script>
            (function () {
                const branchId = @json($operatingBranch->id);
                const productSearchUrl = @json($searchProductsUrl);
                const serialSearchUrl = @json($searchSerialsUrl);
                const matchSerialsUrl = @json($matchSerialsUrl);
                const matchSerialsPostUrl = @json($matchSerialsPostUrl);
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const oldLines = @json(array_values(old('lines', [])));
                const addonOptions = @json($posLineAddonOptions);

                const productInput = document.getElementById('pos-product-search');
                const productResults = document.getElementById('pos-product-results');
                const serialCard = document.getElementById('pos-serial-card');
                const serialHeading = document.getElementById('pos-serial-heading');
                const serialEntry = document.getElementById('pos-serial-entry');
                const serialFilter = document.getElementById('pos-serial-filter');
                const serialResults = document.getElementById('pos-serial-results');
                const serialSelectedWrap = document.getElementById('pos-serial-selected-wrap');
                const serialSelectedHeading = document.getElementById('pos-serial-selected-heading');
                const serialSelected = document.getElementById('pos-serial-selected');
                const serialFeedback = document.getElementById('pos-serial-feedback');
                const cartBody = document.getElementById('pos-cart-body');
                const cartEmpty = document.getElementById('pos-cart-empty');
                const cartFields = document.getElementById('pos-cart-fields');
                const headerDiscount = document.getElementById('discount');
                const shippingAmount = document.getElementById('shipping_amount');
                const form = document.getElementById('pos-counter-form');
                const completeButton = document.getElementById('pos-complete');
                const paymentMethod = document.getElementById('payment_method');
                const paymentReferenceWrap = document.getElementById('payment-reference-wrap');
                const paymentReference = document.getElementById('payment_reference');
                const unpaidConfirmModalEl = document.getElementById('pos-unpaid-confirm-modal');
                const unpaidConfirmSubmit = document.getElementById('pos-unpaid-confirm-submit');
                const paymentMethodUnpaidValue = @json(\App\Http\Controllers\Pos\CounterController::POS_PAYMENT_METHOD_UNPAID);
                let unpaidSubmitConfirmed = false;

                function isPaymentPending() {
                    return paymentMethod && paymentMethod.value === paymentMethodUnpaidValue;
                }

                function syncPaymentMethod() {
                    const pending = isPaymentPending();
                    paymentReferenceWrap.hidden = pending;
                    if (pending && paymentReference) {
                        paymentReference.value = '';
                    }
                    if (completeButton) {
                        completeButton.textContent = 'Complete sale';
                    }
                }

                if (paymentMethod) {
                    paymentMethod.addEventListener('change', function () {
                        unpaidSubmitConfirmed = false;
                        syncPaymentMethod();
                    });
                }
                syncPaymentMethod();

                const lookupUrl = @json(route('pos.customers.lookup'));
                const radiumMoneyMethod = @json(\App\Http\Controllers\Pos\CounterController::POS_PAYMENT_METHOD_RADIUM_MONEY);
                const orderIdInput = document.getElementById('pos_order_id_lookup');
                const orderIdFetch = document.getElementById('pos-order-id-fetch');
                const orderIdStatus = document.getElementById('pos-order-id-status');
                const walletBadge = document.getElementById('pos-radium-money-badge');
                const walletWrap = document.getElementById('pos-wallet-apply-wrap');
                const applyWallet = document.getElementById('pos-apply-wallet');
                const walletAmountInput = document.getElementById('wallet_amount');
                const walletRemaining = document.getElementById('pos-wallet-remaining');
                let liveWalletBalance = 0;

                function moneyNumber(value) {
                    const parsed = parseFloat(String(value || '0').replace(/,/g, ''));
                    return Number.isFinite(parsed) ? parsed : 0;
                }

                function cartTotal() {
                    return moneyNumber(document.getElementById('pos-total')?.textContent);
                }

                function ensureRadiumMoneyOption(enabled) {
                    if (!paymentMethod) {
                        return;
                    }
                    const existing = Array.from(paymentMethod.options).find((option) => option.value === radiumMoneyMethod);
                    if (enabled && !existing) {
                        const option = document.createElement('option');
                        option.value = radiumMoneyMethod;
                        option.textContent = radiumMoneyMethod;
                        paymentMethod.appendChild(option);
                    }
                    if (!enabled && existing) {
                        existing.remove();
                    }
                }

                function syncWalletUi() {
                    const total = cartTotal();
                    const showWallet = liveWalletBalance > 0.001;
                    if (walletBadge) {
                        walletBadge.classList.toggle('d-none', !showWallet && liveWalletBalance <= 0);
                        walletBadge.textContent = 'Radium Money balance: ₹' + liveWalletBalance.toFixed(2);
                        walletBadge.classList.toggle('d-none', liveWalletBalance <= 0 && !showWallet);
                        if (liveWalletBalance > 0) {
                            walletBadge.classList.remove('d-none');
                        }
                    }
                    if (walletWrap) {
                        walletWrap.classList.toggle('d-none', !showWallet);
                    }
                    if (!showWallet) {
                        if (applyWallet) {
                            applyWallet.checked = false;
                        }
                        if (walletAmountInput) {
                            walletAmountInput.value = '0';
                        }
                        ensureRadiumMoneyOption(false);
                        return;
                    }
                    const applied = !!(applyWallet && applyWallet.checked);
                    let walletAmount = applied ? moneyNumber(walletAmountInput?.value) : 0;
                    const cap = Math.min(liveWalletBalance, total);
                    if (walletAmount > cap) {
                        walletAmount = cap;
                    }
                    if (applied && walletAmountInput && moneyNumber(walletAmountInput.value) !== walletAmount) {
                        walletAmountInput.value = walletAmount.toFixed(2);
                    }
                    if (!applied && walletAmountInput) {
                        walletAmountInput.value = '0.00';
                    }
                    const remaining = Math.max(0, total - walletAmount);
                    if (walletRemaining) {
                        walletRemaining.textContent = 'Remaining payable: ₹' + remaining.toFixed(2);
                    }
                    const fullWallet = applied && walletAmount > 0 && remaining <= 0.001;
                    ensureRadiumMoneyOption(fullWallet);
                    if (fullWallet && paymentMethod) {
                        paymentMethod.value = radiumMoneyMethod;
                    }
                }

                window.posOnCustomerApplied = function (data) {
                    liveWalletBalance = moneyNumber(data?.radium_money_balance);
                    if (applyWallet) {
                        applyWallet.checked = liveWalletBalance > 0;
                    }
                    if (walletAmountInput && liveWalletBalance > 0) {
                        walletAmountInput.value = Math.min(liveWalletBalance, cartTotal() || liveWalletBalance).toFixed(2);
                    }
                    syncWalletUi();
                };

                function applyLookupPayload(data) {
                    if (!data || !data.found) {
                        return false;
                    }
                    const setValue = function (id, value) {
                        const el = document.getElementById(id);
                        if (el) {
                            el.value = value || '';
                        }
                    };
                    setValue('customer_name', data.name);
                    setValue('customer_phone', data.phone);
                    setValue('customer_email', data.email);
                    setValue('buyer_gstin', data.gstin);
                    setValue('billing_address', data.billing_address);
                    setValue('billing_city', data.billing_city);
                    setValue('billing_state', data.billing_state);
                    setValue('billing_pincode', data.billing_pincode);
                    setValue('place_of_supply_state', data.place_of_supply_state);
                    window.posOnCustomerApplied(data);
                    return true;
                }

                function fetchByOrderId() {
                    const orderId = (orderIdInput?.value || '').trim();
                    if (!orderId) {
                        if (orderIdStatus) {
                            orderIdStatus.textContent = 'Enter a previous Order ID.';
                        }
                        return;
                    }
                    if (orderIdStatus) {
                        orderIdStatus.textContent = 'Looking up order…';
                    }
                    fetch(lookupUrl + '?order_id=' + encodeURIComponent(orderId), {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    })
                        .then(function (response) {
                            if (!response.ok) {
                                throw new Error('order-lookup-failed');
                            }
                            return response.json();
                        })
                        .then(function (data) {
                            if (applyLookupPayload(data)) {
                                if (orderIdStatus) {
                                    orderIdStatus.textContent = 'Customer loaded from ' + orderId + '.';
                                }
                            } else if (orderIdStatus) {
                                orderIdStatus.textContent = 'No customer found for that Order ID.';
                            }
                        })
                        .catch(function () {
                            if (orderIdStatus) {
                                orderIdStatus.textContent = 'Could not look up that Order ID. Try again.';
                            }
                        });
                }

                if (orderIdFetch) {
                    orderIdFetch.addEventListener('click', fetchByOrderId);
                }
                if (orderIdInput) {
                    orderIdInput.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            fetchByOrderId();
                        }
                    });
                }
                if (applyWallet) {
                    applyWallet.addEventListener('change', function () {
                        if (applyWallet.checked && walletAmountInput) {
                            walletAmountInput.value = Math.min(liveWalletBalance, cartTotal()).toFixed(2);
                        }
                        syncWalletUi();
                    });
                }
                if (walletAmountInput) {
                    walletAmountInput.addEventListener('input', syncWalletUi);
                }

                const buyerGstin = document.getElementById('buyer_gstin');
                const billingState = document.getElementById('billing_state');
                const placeOfSupply = document.getElementById('place_of_supply_state');
                const useBillingForPosButton = document.getElementById('pos-use-billing-state-for-pos');
                const gstinPosWarning = document.getElementById('pos-gstin-pos-warning');

                const gstinStateNames = @json(collect(\App\Support\Finance\GstStateCodes::namesByCode())->mapWithKeys(fn ($name, $code) => [$code => $name])->all());

                function gstinStateCode(value) {
                    const normalized = (value || '').trim().toUpperCase();
                    if (normalized.length < 2) {
                        return null;
                    }
                    return normalized.slice(0, 2);
                }

                function syncBillingStateFromPlaceOfSupply() {
                    if (!buyerGstin || !billingState || !placeOfSupply) {
                        return;
                    }
                    if ((buyerGstin.value || '').trim() === '') {
                        return;
                    }
                    if ((billingState.value || '').trim() !== '') {
                        return;
                    }
                    if ((placeOfSupply.value || '').trim() !== '') {
                        billingState.value = placeOfSupply.value;
                    }
                }

                function updateBillingStateSuggestion() {
                    if (!useBillingForPosButton || !billingState || !placeOfSupply) {
                        return;
                    }
                    const billing = (billingState.value || '').trim();
                    const pos = (placeOfSupply.value || '').trim();
                    const show = billing !== '' && pos === '';
                    useBillingForPosButton.classList.toggle('d-none', !show);
                }

                function updateGstinPlaceOfSupplyWarning() {
                    if (!gstinPosWarning || !buyerGstin || !placeOfSupply) {
                        return;
                    }
                    const code = gstinStateCode(buyerGstin.value);
                    const pos = (placeOfSupply.value || '').trim();
                    if (!code || pos === '') {
                        gstinPosWarning.classList.add('d-none');
                        gstinPosWarning.textContent = '';
                        return;
                    }
                    const gstinStateName = gstinStateNames[code] || null;
                    if (gstinStateName !== null && gstinStateName !== pos) {
                        gstinPosWarning.textContent = 'GSTIN registered state (' + gstinStateName + ') differs from the selected place of supply. Confirm the legal place of supply before completing.';
                        gstinPosWarning.classList.remove('d-none');
                    } else {
                        gstinPosWarning.classList.add('d-none');
                        gstinPosWarning.textContent = '';
                    }
                }

                if (placeOfSupply) {
                    placeOfSupply.addEventListener('change', function () {
                        syncBillingStateFromPlaceOfSupply();
                        updateBillingStateSuggestion();
                        updateGstinPlaceOfSupplyWarning();
                    });
                }
                if (billingState) {
                    billingState.addEventListener('change', updateBillingStateSuggestion);
                }
                if (buyerGstin) {
                    buyerGstin.addEventListener('input', function () {
                        syncBillingStateFromPlaceOfSupply();
                        updateGstinPlaceOfSupplyWarning();
                    });
                }
                if (useBillingForPosButton && billingState && placeOfSupply) {
                    useBillingForPosButton.addEventListener('click', function () {
                        const billing = (billingState.value || '').trim();
                        if (billing === '' || (placeOfSupply.value || '').trim() !== '') {
                            return;
                        }
                        placeOfSupply.value = billing;
                        placeOfSupply.dispatchEvent(new Event('change', { bubbles: true }));
                    });
                }
                updateBillingStateSuggestion();
                updateGstinPlaceOfSupplyWarning();

                let cart = [];
                let pendingProduct = null;
                let searchTimer = null;
                let serialFilterTimer = null;
                let submitting = false;
                let serialProcessing = false;

                function normalizeSerial(value) {
                    return (value || '').trim().toUpperCase();
                }

                function parseSerialList(value) {
                    if (!value) {
                        return [];
                    }

                    return value
                        .split(/[\s,;]+/)
                        .map(normalizeSerial)
                        .filter(Boolean)
                        .filter(function (serial, index, list) {
                            return list.indexOf(serial) === index;
                        });
                }

                function escapeHtml(value) {
                    return String(value)
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;');
                }

                function cartHasSerial(serialNumber) {
                    return cart.some(function (item) {
                        return item.serials.indexOf(serialNumber) !== -1;
                    });
                }

                function pendingCartItem() {
                    if (!pendingProduct) {
                        return null;
                    }

                    const variantId = pendingProduct.variant ? pendingProduct.variant.id : null;

                    return cart.find(function (item) {
                        return item.is_serialized
                            && item.product_id === pendingProduct.product.id
                            && item.variant_id === variantId
                            && addonSignature(item) === '';
                    }) || null;
                }

                function pendingSerials() {
                    const item = pendingCartItem();

                    return item ? item.serials.slice() : [];
                }

                function showSerialFeedback(kind, lines) {
                    if (!serialFeedback) {
                        return;
                    }

                    if (!lines.length) {
                        serialFeedback.hidden = true;
                        serialFeedback.innerHTML = '';

                        return;
                    }

                    const className = kind === 'success' ? 'text-success' : 'text-danger';
                    serialFeedback.hidden = false;
                    serialFeedback.className = 'small mt-2 ' + className;
                    serialFeedback.innerHTML = lines.map(function (line) {
                        return '<div>' + escapeHtml(line) + '</div>';
                    }).join('');
                }

                function renderPendingSerials() {
                    if (!serialSelected || !serialSelectedWrap || !serialSelectedHeading) {
                        return;
                    }

                    const serials = pendingSerials();
                    serialSelected.innerHTML = '';
                    serialSelectedHeading.textContent = 'Selected serials (' + serials.length + ')';
                    serialSelectedWrap.hidden = serials.length === 0;

                    serials.forEach(function (serialNumber) {
                        const chip = document.createElement('span');
                        chip.className = 'badge text-bg-light border d-inline-flex align-items-center gap-2 py-2 px-2';
                        chip.innerHTML = '<span class="font-monospace">' + escapeHtml(serialNumber) + '</span>'
                            + '<button type="button" class="btn-close btn-close-sm" aria-label="Remove serial"></button>';
                        chip.querySelector('button').addEventListener('click', function () {
                            removePendingSerial(serialNumber);
                        });
                        serialSelected.appendChild(chip);
                    });
                }

                function removePendingSerial(serialNumber) {
                    const variantId = pendingProduct && pendingProduct.variant ? pendingProduct.variant.id : null;
                    const index = cart.findIndex(function (item) {
                        return item.is_serialized
                            && item.product_id === (pendingProduct ? pendingProduct.product.id : null)
                            && item.variant_id === variantId;
                    });

                    if (index === -1) {
                        return;
                    }

                    const item = cart[index];
                    item.serials = item.serials.filter(function (serial) {
                        return serial !== serialNumber;
                    });

                    if (item.serials.length === 0) {
                        cart.splice(index, 1);
                    } else {
                        item.qty = item.serials.length;
                    }

                    renderCart();
                    renderPendingSerials();
                    loadSerials(serialFilter ? serialFilter.value.trim() : '');
                }

                function money(value) {
                    return (Math.round(value * 100) / 100).toFixed(2);
                }

                function moneyPaise(value) {
                    return Math.round(moneyValue(value) * 100);
                }

                function moneyValue(value) {
                    return Math.round(value * 100) / 100;
                }

                function lineTotals(item) {
                    const lineSubtotal = moneyValue(item.unit_price * item.qty);
                    const taxable = moneyValue(Math.max(0, lineSubtotal - item.discount));
                    const tax = moneyValue(taxable * (item.gst_percentage / 100));
                    return { lineSubtotal, tax, lineTotal: moneyValue(taxable + tax) };
                }

                function unitPriceFromInclusiveLine(lineInclGst, qty, discount, gstRate) {
                    const grossPaise = moneyPaise(Math.max(0, lineInclGst));
                    const rate = parseFloat(gstRate) || 0;
                    const safeQty = Math.max(1, parseInt(qty, 10) || 1);
                    if (grossPaise <= 0 || rate <= 0) {
                        return 0;
                    }
                    const taxablePaise = moneyPaise(moneyValue(lineInclGst / (1 + (rate / 100))));
                    const taxable = taxablePaise / 100;
                    const lineSubtotalNeeded = moneyValue(taxable + discount);
                    let unitPrice = moneyValue(lineSubtotalNeeded / safeQty);
                    let forwardPaise = moneyPaise(lineTotals({
                        unit_price: unitPrice,
                        qty: safeQty,
                        discount: discount,
                        gst_percentage: rate,
                    }).lineTotal);
                    if (Math.abs(forwardPaise - grossPaise) > 1) {
                        const up = moneyValue(unitPrice + 0.01);
                        const down = moneyValue(Math.max(0, unitPrice - 0.01));
                        const upPaise = moneyPaise(lineTotals({
                            unit_price: up,
                            qty: safeQty,
                            discount: discount,
                            gst_percentage: rate,
                        }).lineTotal);
                        const downPaise = moneyPaise(lineTotals({
                            unit_price: down,
                            qty: safeQty,
                            discount: discount,
                            gst_percentage: rate,
                        }).lineTotal);
                        if (Math.abs(upPaise - grossPaise) < Math.abs(forwardPaise - grossPaise)) {
                            unitPrice = up;
                        } else if (Math.abs(downPaise - grossPaise) < Math.abs(forwardPaise - grossPaise)) {
                            unitPrice = down;
                        }
                    }

                    return unitPrice;
                }

                function exclusiveUnitFromCatalogSellingPrice(catalogPrice, gstRate) {
                    const price = parseFloat(catalogPrice) || 0;
                    const rate = parseFloat(gstRate) || 0;
                    if (price <= 0) {
                        return 0;
                    }
                    if (rate <= 0) {
                        return moneyValue(price);
                    }

                    return unitPriceFromInclusiveLine(price, 1, 0, rate);
                }

                function maxLineGstRate() {
                    let maxRate = 0;
                    cart.forEach(function (item) {
                        maxRate = Math.max(maxRate, parseFloat(item.gst_percentage) || 0);
                    });

                    return maxRate;
                }

                function shippingTaxAmount(shipping) {
                    const rate = maxLineGstRate();
                    if (shipping <= 0 || rate <= 0) {
                        return 0;
                    }

                    return shipping * (rate / 100);
                }

                function emptyAddons() {
                    return { rd_service: '', warranty: '', otg: '' };
                }

                function normalizeCartAddons(raw) {
                    const addons = emptyAddons();
                    if (!raw || typeof raw !== 'object') {
                        return addons;
                    }
                    ['rd_service', 'warranty', 'otg'].forEach(function (key) {
                        const value = raw[key] == null ? '' : String(raw[key]);
                        if (value !== '' && addonOptions[key] && addonOptions[key][value]) {
                            addons[key] = value;
                        }
                    });

                    return addons;
                }

                function addonSignature(item) {
                    const addons = normalizeCartAddons(item && item.addons);
                    return (addons.rd_service || '') + '|' + (addons.warranty || '') + '|' + (addons.otg || '');
                }

                function serializedCartKey(item) {
                    return item.product_id + ':' + (item.variant_id || 0) + ':' + addonSignature(item);
                }

                function shouldShowAddonSelectors(item) {
                    return !!(item.is_serialized || item.rd_service_available || item.amc_available);
                }

                function addonSelectHtml(index, key, current, emptyLabel) {
                    const options = addonOptions[key] || {};
                    let html = '<select class="form-select form-select-sm pos-addon-select" data-index="' + index + '" data-addon-key="' + key + '">';
                    html += '<option value="">' + emptyLabel + '</option>';
                    Object.keys(options).forEach(function (value) {
                        html += '<option value="' + value + '"' + (current === value ? ' selected' : '') + '>' + options[value] + '</option>';
                    });
                    html += '</select>';

                    return html;
                }

                function addonSelectorsHtml(item, index) {
                    if (!shouldShowAddonSelectors(item)) {
                        return '';
                    }
                    const addons = normalizeCartAddons(item.addons);

                    return '<div class="d-flex flex-wrap gap-1 mt-1 pos-addon-row">'
                        + addonSelectHtml(index, 'rd_service', addons.rd_service, 'RD: None')
                        + addonSelectHtml(index, 'warranty', addons.warranty, 'Warranty: Standard')
                        + addonSelectHtml(index, 'otg', addons.otg, 'OTG: None')
                        + '</div>';
                }

                function consolidateSerializedCart() {
                    const consolidated = [];
                    const indexByKey = {};

                    cart.forEach(function (item) {
                        if (!item.is_serialized) {
                            consolidated.push(item);

                            return;
                        }

                        const key = serializedCartKey(item);
                        if (indexByKey[key] === undefined) {
                            indexByKey[key] = consolidated.length;
                            consolidated.push(item);

                            return;
                        }

                        const existing = consolidated[indexByKey[key]];
                        item.serials.forEach(function (serial) {
                            if (existing.serials.indexOf(serial) === -1) {
                                existing.serials.push(serial);
                            }
                        });
                        existing.qty = existing.serials.length;
                    });

                    cart = consolidated;
                }

                function renderCart() {
                    consolidateSerializedCart();
                    cartBody.querySelectorAll('tr.pos-cart-row').forEach(function (row) { row.remove(); });
                    cartEmpty.hidden = cart.length > 0;
                    cart.forEach(function (item, index) {
                        const totals = lineTotals(item);
                        const row = document.createElement('tr');
                        row.className = 'pos-cart-row';
                        const serialNote = item.serials.length ? '<div class="small text-muted">' + item.serials.join(', ') + '</div>' : '';
                        const variantNote = item.variant_name ? ' · ' + item.variant_name : '';
                        row.innerHTML =
                            '<td>' + item.sku + ' — ' + item.name + variantNote + serialNote + addonSelectorsHtml(item, index) + '</td>' +
                            '<td class="text-end"><input type="number" min="1" class="form-control form-control-sm text-end pos-qty" data-index="' + index + '" value="' + item.qty + '"' + (item.is_serialized ? ' readonly' : '') + '></td>' +
                            '<td class="text-end"><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end pos-price" data-index="' + index + '" value="' + money(item.unit_price) + '"></td>' +
                            '<td class="text-end"><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end pos-line-discount" data-index="' + index + '" value="' + money(item.discount) + '"></td>' +
                            '<td class="text-end"><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end pos-line-total" data-index="' + index + '" value="' + money(totals.lineTotal) + '" title="GST-inclusive line total"></td>' +
                            '<td><button type="button" class="btn btn-sm btn-outline-danger pos-remove" data-index="' + index + '">Remove</button></td>';
                        cartBody.appendChild(row);
                    });
                    renderTotals();
                    syncFields();
                    renderPendingSerials();
                }

                function cartRowForIndex(index) {
                    const anchor = cartBody.querySelector('.pos-cart-row input[data-index="' + index + '"]');

                    return anchor ? anchor.closest('tr.pos-cart-row') : null;
                }

                function parseCartDecimalInput(raw) {
                    const trimmed = String(raw ?? '').trim();
                    if (trimmed === '' || trimmed === '.') {
                        return 0;
                    }

                    return Math.max(0, parseFloat(trimmed) || 0);
                }

                function refreshCartRowInPlace(index, activeField) {
                    const row = cartRowForIndex(index);
                    const item = cart[index];
                    if (!row || !item) {
                        return;
                    }

                    const totals = lineTotals(item);
                    const active = activeField || document.activeElement;
                    const qtyInput = row.querySelector('.pos-qty');
                    const priceInput = row.querySelector('.pos-price');
                    const discountInput = row.querySelector('.pos-line-discount');
                    const lineTotalInput = row.querySelector('.pos-line-total');

                    if (qtyInput && qtyInput !== active) {
                        qtyInput.value = String(item.qty);
                    }
                    if (discountInput && discountInput !== active) {
                        discountInput.value = money(item.discount);
                    }
                    if (priceInput && priceInput !== active) {
                        priceInput.value = money(item.unit_price);
                    }
                    if (lineTotalInput && lineTotalInput !== active) {
                        lineTotalInput.value = money(totals.lineTotal);
                    }
                }

                function formatCartMoneyFieldOnBlur(field) {
                    const index = parseInt(field.getAttribute('data-index'), 10);
                    if (Number.isNaN(index) || !cart[index]) {
                        return;
                    }

                    const formatted = money(parseCartDecimalInput(field.value));
                    field.value = formatted;

                    if (field.classList.contains('pos-price')) {
                        cart[index].unit_price = parseFloat(formatted) || 0;
                    } else if (field.classList.contains('pos-line-discount')) {
                        cart[index].discount = parseFloat(formatted) || 0;
                    } else if (field.classList.contains('pos-line-total')) {
                        cart[index].unit_price = unitPriceFromInclusiveLine(
                            parseFloat(formatted) || 0,
                            cart[index].qty,
                            cart[index].discount,
                            cart[index].gst_percentage,
                        );
                        refreshCartRowInPlace(index, field);
                    }

                    renderTotals();
                    syncFields();
                }

                function renderTotals() {
                    let subtotal = 0;
                    let lineDiscount = 0;
                    let tax = 0;
                    cart.forEach(function (item) {
                        const totals = lineTotals(item);
                        subtotal += totals.lineSubtotal;
                        lineDiscount += item.discount;
                        tax += totals.tax;
                    });
                    const header = parseFloat(headerDiscount.value || '0') || 0;
                    const shipping = parseFloat(shippingAmount.value || '0') || 0;
                    const discount = header + lineDiscount;
                    const shippingTax = shippingTaxAmount(shipping);
                    const total = subtotal - discount + shipping + tax + shippingTax;
                    document.getElementById('pos-subtotal').textContent = money(subtotal);
                    document.getElementById('pos-discount').textContent = money(discount);
                    document.getElementById('pos-shipping').textContent = money(shipping);
                    document.getElementById('pos-tax').textContent = money(tax + shippingTax);
                    document.getElementById('pos-total').textContent = money(Math.max(0, total));
                    syncWalletUi();
                }

                function syncFields() {
                    cartFields.innerHTML = '';
                    cart.forEach(function (item, index) {
                        const add = function (name, value) {
                            const input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = 'lines[' + index + '][' + name + ']';
                            input.value = value;
                            cartFields.appendChild(input);
                        };
                        add('product_id', item.product_id);
                        if (item.variant_id) {
                            add('variant_id', item.variant_id);
                        }
                        add('qty', item.qty);
                        add('unit_price', money(item.unit_price));
                        add('discount', money(item.discount));
                        add('gst_percentage', String(item.gst_percentage));
                        add('serials', item.serials.join('\n'));
                        const addons = normalizeCartAddons(item.addons);
                        ['rd_service', 'warranty', 'otg'].forEach(function (key) {
                            if (addons[key]) {
                                const input = document.createElement('input');
                                input.type = 'hidden';
                                input.name = 'lines[' + index + '][addons][' + key + ']';
                                input.value = addons[key];
                                cartFields.appendChild(input);
                            }
                        });
                    });
                }

                function addQuantityItem(product, variant) {
                    const variantId = variant ? variant.id : null;
                    const existing = cart.find(function (item) {
                        return item.product_id === product.id
                            && item.variant_id === variantId
                            && !item.is_serialized
                            && addonSignature(item) === '';
                    });
                    if (existing) {
                        existing.qty += 1;
                    } else {
                        const catalogPrice = variant ? variant.unit_price : product.unit_price;
                        cart.push({
                            product_id: product.id,
                            variant_id: variantId,
                            sku: variant && variant.sku ? variant.sku : product.sku,
                            name: product.name,
                            variant_name: variant ? variant.name : '',
                            is_serialized: false,
                            rd_service_available: !!product.rd_service_available,
                            amc_available: !!product.amc_available,
                            gst_percentage: product.gst_percentage,
                            unit_price: exclusiveUnitFromCatalogSellingPrice(catalogPrice, product.gst_percentage),
                            qty: 1,
                            discount: 0,
                            serials: [],
                            addons: emptyAddons(),
                        });
                    }
                    renderCart();
                    productInput.value = '';
                    productResults.classList.add('d-none');
                }

                function addSerializedItem(product, variant, serialNumber) {
                    const normalized = normalizeSerial(serialNumber);
                    if (normalized === '') {
                        return { added: false, reason: 'empty' };
                    }

                    const variantId = variant ? variant.id : null;
                    if (cartHasSerial(normalized)) {
                        return { added: false, reason: 'duplicate', serial: normalized };
                    }

                    const existing = cart.find(function (item) {
                        return item.is_serialized
                            && item.product_id === product.id
                            && item.variant_id === variantId
                            && addonSignature(item) === '';
                    });

                    if (existing) {
                        existing.serials.push(normalized);
                        existing.qty = existing.serials.length;
                    } else {
                        const catalogPrice = variant ? variant.unit_price : product.unit_price;
                        cart.push({
                            product_id: product.id,
                            variant_id: variantId,
                            sku: variant && variant.sku ? variant.sku : product.sku,
                            name: product.name,
                            variant_name: variant ? variant.name : '',
                            is_serialized: true,
                            rd_service_available: !!product.rd_service_available,
                            amc_available: !!product.amc_available,
                            gst_percentage: product.gst_percentage,
                            unit_price: exclusiveUnitFromCatalogSellingPrice(catalogPrice, product.gst_percentage),
                            qty: 1,
                            discount: 0,
                            serials: [normalized],
                            addons: emptyAddons(),
                        });
                    }

                    renderCart();

                    return { added: true, serial: normalized };
                }

                function matchSerialTokens(tokens) {
                    if (!pendingProduct || !tokens.length) {
                        return Promise.resolve({ results: [], parsed_count: 0 });
                    }

                    const payload = {
                        branch_id: branchId,
                        product_id: pendingProduct.product.id,
                        serials: tokens.join('\n'),
                    };
                    if (pendingProduct.variant) {
                        payload.variant_id = pendingProduct.variant.id;
                    }

                    return fetch(matchSerialsPostUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify(payload),
                    }).then(function (response) {
                        if (!response.ok) {
                            throw new Error('serial-match-failed');
                        }

                        return response.json();
                    });
                }

                function processSerialTokens(tokens) {
                    if (!pendingProduct || !tokens.length || serialProcessing) {
                        return Promise.resolve();
                    }

                    serialProcessing = true;
                    const parsedCount = tokens.length;
                    const alreadySelected = [];
                    const toValidate = [];

                    tokens.forEach(function (token) {
                        const normalized = normalizeSerial(token);
                        if (normalized === '') {
                            return;
                        }
                        if (cartHasSerial(normalized)) {
                            alreadySelected.push(normalized);

                            return;
                        }
                        toValidate.push(normalized);
                    });

                    if (!toValidate.length) {
                        const lines = [];
                        if (alreadySelected.length) {
                            lines.push('Already selected: ' + alreadySelected.join(', '));
                        }
                        showSerialFeedback(alreadySelected.length ? 'error' : 'success', lines);
                        serialProcessing = false;

                        return Promise.resolve();
                    }

                    return matchSerialTokens(toValidate)
                        .then(function (data) {
                            const added = [];
                            const unavailable = [];
                            const notFound = [];
                            const wrongBranch = [];

                            (data.results || []).forEach(function (result) {
                                const serialNumber = result.serial_number || result.input;
                                if (result.status === 'available') {
                                    const outcome = addSerializedItem(
                                        pendingProduct.product,
                                        pendingProduct.variant,
                                        serialNumber,
                                    );
                                    if (outcome.added) {
                                        added.push(outcome.serial);
                                    } else if (outcome.reason === 'duplicate') {
                                        alreadySelected.push(outcome.serial);
                                    }

                                    return;
                                }

                                if (result.status === 'wrong_branch') {
                                    wrongBranch.push(serialNumber);

                                    return;
                                }

                                if (result.status === 'not_found' || result.status === 'wrong_product' || result.status === 'wrong_variant') {
                                    notFound.push(serialNumber);

                                    return;
                                }

                                unavailable.push(serialNumber);
                            });

                            const lines = [];
                            const serverParsed = typeof data.parsed_count === 'number' ? data.parsed_count : parsedCount;
                            lines.push('Parsed ' + parsedCount + ' serial' + (parsedCount === 1 ? '' : 's')
                                + (serverParsed !== parsedCount ? ' (' + serverParsed + ' after normalisation)' : '') + '.');
                            if (added.length) {
                                lines.push('✓ ' + added.length + ' serial' + (added.length === 1 ? '' : 's') + ' added');
                            }
                            if (alreadySelected.length) {
                                lines.push('Already selected: ' + alreadySelected.join(', '));
                            }
                            if (unavailable.length) {
                                lines.push('Unavailable: ' + unavailable.join(', '));
                            }
                            if (notFound.length) {
                                lines.push('Not found for this product: ' + notFound.join(', '));
                            }
                            if (wrongBranch.length) {
                                lines.push('Not available at this branch: ' + wrongBranch.join(', '));
                            }

                            showSerialFeedback(added.length ? 'success' : 'error', lines);
                            loadSerials(serialFilter ? serialFilter.value.trim() : '');
                        })
                        .catch(function () {
                            showSerialFeedback('error', ['Could not validate serials. Try again.']);
                        })
                        .finally(function () {
                            serialProcessing = false;
                        });
                }

                function submitSerialEntry(rawValue) {
                    const tokens = parseSerialList(rawValue);
                    if (!tokens.length) {
                        return Promise.resolve();
                    }

                    if (serialEntry) {
                        serialEntry.value = '';
                    }

                    return processSerialTokens(tokens);
                }

                function showProductResults(products) {
                    productResults.innerHTML = '';
                    if (!products.length) {
                        productResults.classList.add('d-none');
                        return;
                    }
                    products.forEach(function (product) {
                        const choices = product.variants && product.variants.length ? product.variants.map(function (variant) {
                            return { product: product, variant: variant, label: product.sku + ' / ' + variant.sku + ' — ' + product.name + ' (' + variant.name + ')', available: variant.available_qty };
                        }) : [{ product: product, variant: null, label: product.sku + ' — ' + product.name, available: product.available_qty }];
                        choices.forEach(function (choice) {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'list-group-item list-group-item-action d-flex justify-content-between';
                            button.innerHTML = '<span>' + choice.label + (choice.product.is_serialized ? ' · serial' : '') + '</span><span class="text-muted">' + choice.available + ' available</span>';
                            button.addEventListener('click', function () {
                                if (choice.product.is_serialized) {
                                    pendingProduct = choice;
                                    serialCard.hidden = false;
                                    serialHeading.textContent = 'Serials for ' + choice.label;
                                    if (serialEntry) {
                                        serialEntry.value = '';
                                    }
                                    if (serialFilter) {
                                        serialFilter.value = '';
                                    }
                                    showSerialFeedback('success', []);
                                    renderPendingSerials();
                                    if (serialEntry) {
                                        serialEntry.focus();
                                    }
                                    loadSerials('');
                                    productResults.classList.add('d-none');
                                } else {
                                    addQuantityItem(choice.product, choice.variant);
                                }
                            });
                            productResults.appendChild(button);
                        });
                    });
                    productResults.classList.remove('d-none');
                }

                function loadProducts(query) {
                    const url = productSearchUrl + '?branch_id=' + encodeURIComponent(branchId) + '&q=' + encodeURIComponent(query);
                    fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(function (response) {
                            if (!response.ok) {
                                throw new Error('product-search-failed');
                            }
                            return response.json();
                        })
                        .then(function (data) { showProductResults(data.products || []); })
                        .catch(function () {
                            productResults.innerHTML = '<div class="list-group-item text-danger">Could not search products. Try again.</div>';
                            productResults.classList.remove('d-none');
                        });
                }

                function loadSerials(query) {
                    if (!pendingProduct) {
                        return;
                    }
                    const params = new URLSearchParams({
                        branch_id: String(branchId),
                        q: query,
                        product_id: String(pendingProduct.product.id),
                    });
                    if (pendingProduct.variant) {
                        params.set('variant_id', String(pendingProduct.variant.id));
                    }
                    fetch(serialSearchUrl + '?' + params.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(function (response) {
                            if (!response.ok) {
                                throw new Error('serial-search-failed');
                            }
                            return response.json();
                        })
                        .then(function (data) {
                            serialResults.innerHTML = '';
                            (data.serials || []).forEach(function (serial) {
                                const button = document.createElement('button');
                                button.type = 'button';
                                button.className = 'list-group-item list-group-item-action';
                                button.textContent = serial.serial_number;
                                button.addEventListener('click', function () {
                                    processSerialTokens([serial.serial_number]);
                                });
                                serialResults.appendChild(button);
                            });
                            if (!(data.serials || []).length) {
                                serialResults.innerHTML = '<div class="list-group-item text-muted">No available serials at this branch.</div>';
                            }
                        })
                        .catch(function () {
                            serialResults.innerHTML = '<div class="list-group-item text-danger">Could not search serials. Try again.</div>';
                        });
                }

                productInput.addEventListener('input', function () {
                    clearTimeout(searchTimer);
                    const query = productInput.value.trim();
                    if (!query) {
                        productResults.classList.add('d-none');
                        return;
                    }
                    searchTimer = setTimeout(function () { loadProducts(query); }, 200);
                });

                const serialSubmit = document.getElementById('pos-serial-submit');

                if (serialEntry) {
                    serialEntry.addEventListener('keydown', function (event) {
                        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
                            event.preventDefault();
                            submitSerialEntry(serialEntry.value);
                        }
                    });

                    serialEntry.addEventListener('paste', function (event) {
                        const pasted = (event.clipboardData || window.clipboardData).getData('text');
                        if (!pasted || !parseSerialList(pasted).length) {
                            return;
                        }

                        event.preventDefault();
                        const existing = serialEntry.value.trim();
                        serialEntry.value = existing ? existing + '\n' + pasted : pasted;
                    });
                }

                if (serialSubmit) {
                    serialSubmit.addEventListener('click', function () {
                        if (serialEntry) {
                            submitSerialEntry(serialEntry.value);
                        }
                    });
                }

                if (serialFilter) {
                    serialFilter.addEventListener('input', function () {
                        clearTimeout(serialFilterTimer);
                        serialFilterTimer = setTimeout(function () {
                            loadSerials(serialFilter.value.trim());
                        }, 200);
                    });
                }

                cartBody.addEventListener('click', function (event) {
                    const button = event.target.closest('.pos-remove');
                    if (!button) {
                        return;
                    }
                    cart.splice(parseInt(button.getAttribute('data-index'), 10), 1);
                    renderCart();
                });

                cartBody.addEventListener('change', function (event) {
                    const field = event.target;
                    if (!field.classList || !field.classList.contains('pos-addon-select')) {
                        return;
                    }
                    const index = parseInt(field.getAttribute('data-index'), 10);
                    const addonKey = field.getAttribute('data-addon-key');
                    if (Number.isNaN(index) || !cart[index] || !addonKey) {
                        return;
                    }
                    cart[index].addons = normalizeCartAddons(cart[index].addons);
                    cart[index].addons[addonKey] = field.value || '';
                    renderCart();
                });

                cartBody.addEventListener('input', function (event) {
                    const field = event.target;
                    const index = parseInt(field.getAttribute('data-index'), 10);
                    if (Number.isNaN(index) || !cart[index]) {
                        return;
                    }
                    if (field.classList.contains('pos-qty')) {
                        cart[index].qty = Math.max(1, parseInt(field.value, 10) || 1);
                        refreshCartRowInPlace(index, field);
                        renderTotals();
                        syncFields();

                        return;
                    }
                    if (field.classList.contains('pos-price')) {
                        cart[index].unit_price = parseCartDecimalInput(field.value);
                        refreshCartRowInPlace(index, field);
                        renderTotals();
                        syncFields();

                        return;
                    }
                    if (field.classList.contains('pos-line-discount')) {
                        cart[index].discount = parseCartDecimalInput(field.value);
                        refreshCartRowInPlace(index, field);
                        renderTotals();
                        syncFields();

                        return;
                    }
                    if (field.classList.contains('pos-line-total')) {
                        const target = parseCartDecimalInput(field.value);
                        cart[index].unit_price = unitPriceFromInclusiveLine(
                            target,
                            cart[index].qty,
                            cart[index].discount,
                            cart[index].gst_percentage,
                        );
                        refreshCartRowInPlace(index, field);
                        renderTotals();
                        syncFields();

                        return;
                    }
                    renderTotals();
                    syncFields();
                });

                cartBody.addEventListener('blur', function (event) {
                    const field = event.target;
                    if (!field.classList
                        || (!field.classList.contains('pos-price')
                            && !field.classList.contains('pos-line-discount')
                            && !field.classList.contains('pos-line-total'))) {
                        return;
                    }

                    formatCartMoneyFieldOnBlur(field);
                }, true);

                headerDiscount.addEventListener('input', renderTotals);
                shippingAmount.addEventListener('input', renderTotals);

                if (completeButton) {
                    completeButton.addEventListener('click', function (event) {
                        if (submitting || form.dataset.submitting === '1') {
                            event.preventDefault();
                            event.stopImmediatePropagation();
                        }
                    }, true);
                }

                if (unpaidConfirmSubmit && unpaidConfirmModalEl) {
                    unpaidConfirmSubmit.addEventListener('click', function () {
                        unpaidSubmitConfirmed = true;
                        const modal = window.bootstrap?.Modal.getInstance(unpaidConfirmModalEl);
                        if (modal) {
                            modal.hide();
                        }
                        if (typeof form.requestSubmit === 'function') {
                            form.requestSubmit();
                        } else {
                            form.submit();
                        }
                    });
                }

                form.addEventListener('submit', function (event) {
                    syncFields();
                    if (!cart.length) {
                        event.preventDefault();
                        alert('Add at least one item to the cart.');
                        return;
                    }
                    if (isPaymentPending() && !unpaidSubmitConfirmed) {
                        event.preventDefault();
                        submitting = false;
                        form.dataset.submitting = '0';
                        if (completeButton) {
                            completeButton.disabled = false;
                            completeButton.removeAttribute('aria-busy');
                            completeButton.textContent = 'Complete sale';
                        }
                        const modal = window.bootstrap?.Modal.getOrCreateInstance(unpaidConfirmModalEl);
                        if (modal) {
                            modal.show();
                        }
                        return;
                    }
                    if (submitting || form.dataset.submitting === '1') {
                        event.preventDefault();
                        return;
                    }
                    submitting = true;
                    form.dataset.submitting = '1';
                    if (completeButton) {
                        completeButton.disabled = true;
                        completeButton.setAttribute('aria-busy', 'true');
                        completeButton.textContent = 'Completing…';
                    }
                });

                if (Array.isArray(oldLines) && oldLines.length) {
                    oldLines.forEach(function (line) {
                        if (!line.product_id) {
                            return;
                        }
                        const serials = parseSerialList((line.serials || '').toString());
                        cart.push({
                            product_id: parseInt(line.product_id, 10),
                            variant_id: line.variant_id ? parseInt(line.variant_id, 10) : null,
                            sku: '',
                            name: 'Line',
                            variant_name: '',
                            is_serialized: serials.length > 0,
                            rd_service_available: true,
                            amc_available: true,
                            gst_percentage: parseFloat(line.gst_percentage || '18') || 18,
                            unit_price: parseFloat(line.unit_price || '0') || 0,
                            qty: parseInt(line.qty, 10) || 1,
                            discount: parseFloat(line.discount || '0') || 0,
                            serials: serials,
                            addons: normalizeCartAddons(line.addons),
                        });
                    });
                }
                renderCart();
            })();
        </script>
    @endif
@endpush
