@extends('layouts.app')

@section('title', $sale->sale_no)

@section('content')
    @include('pos.sales.partials.sale-detail-polish-styles')

    <div class="pos-sale-detail-page">
    @include('pos.partials.workspace-nav', ['active' => 'sales'])

    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
        <div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <h1 class="pos-sale-title mb-0">{{ $sale->sale_no }}</h1>
                <span class="badge text-bg-light border pos-sale-pill">{{ $sale->status->label() }}</span>
                <span class="badge text-bg-light border pos-sale-pill">Finance {{ $sale->finance_handoff_status->label() }}</span>
                @if($sale->statutoryInvoice)
                    <span class="badge text-bg-light border pos-sale-pill">GST invoice {{ $sale->statutoryInvoice->invoice_number }}</span>
                @endif
            </div>
            <p class="small text-muted mb-0 mt-1">
                Internal receipt {{ $sale->invoice_number }}
                @if($sale->statutoryInvoice)
                    · GST invoice {{ $sale->statutoryInvoice->invoice_number }}
                @else
                    · No statutory GST invoice
                @endif
            </p>
        </div>
        <a href="{{ route('pos.sales.invoice', $sale) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-receipt me-1" aria-hidden="true"></i> Invoice
        </a>
    </div>

    @include('pos.sales.partials.statutory-invoice', ['statutoryPresentation' => $statutoryPresentation ?? null])

    @if(($canCorrectPlaceOfSupply ?? false) && ! $sale->statutoryInvoice)
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <h2 class="h6 text-muted">Place of supply correction (Finance)</h2>
                <p class="small text-muted mb-3">Correct the sale snapshot before statutory GST invoice issuance. This does not change tax amounts or Finance journals.</p>
                @if($pendingPlaceOfSupplyTaxReview ?? false)
                    <div class="alert alert-warning small">A prior correction changed interstate vs intrastate tax treatment. Complete Finance tax review before issuing.</div>
                    <form method="POST" action="{{ route('pos.sales.acknowledge-place-of-supply-tax-review', $sale) }}" class="mb-3" data-once-submit>
                        @csrf
                        <div class="mb-2">
                            <label class="form-label" for="tax_review_reason">Tax review acknowledgement reason</label>
                            <textarea name="reason" id="tax_review_reason" class="form-control" rows="2" required maxlength="500">{{ old('reason') }}</textarea>
                            @error('reason')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <button type="submit" class="btn btn-sm btn-warning">Acknowledge Finance tax review</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('pos.sales.correct-place-of-supply', $sale) }}" data-once-submit>
                    @csrf
                    <div class="row g-2">
                        <div class="col-md-4">
                            <label class="form-label" for="correction_place_of_supply_state">New place of supply</label>
                            <select name="place_of_supply_state" id="correction_place_of_supply_state" class="form-select" required>
                                <option value="">Select state</option>
                                @foreach($placeOfSupplyStates as $state)
                                    <option value="{{ $state }}" @selected(old('place_of_supply_state') === $state)>{{ $state }}</option>
                                @endforeach
                            </select>
                            @error('place_of_supply_state')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="correction_reason">Reason (required)</label>
                            <input type="text" name="reason" id="correction_reason" class="form-control" value="{{ old('reason') }}" required maxlength="500">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-sm btn-outline-primary mt-3">Save place of supply correction</button>
                </form>
                @error('sale')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
            </div>
        </div>
    @endif

    <div class="row g-3 mb-3">
        <div class="col-md-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <h2 class="pos-section-title mb-2"><i class="bi bi-person me-1" aria-hidden="true"></i>Buyer for this sale</h2>
                    <div>{{ $sale->displayBuyerName() }}</div>
                    <div>{{ $sale->customer?->phone }}</div>
                    <div>{{ $sale->customer?->email ?: '—' }}</div>
                    <div class="mt-3 small">
                        <div class="text-muted text-uppercase fw-semibold">Sale billing snapshot</div>
                        <div>GSTIN {{ $sale->buyer_gstin ?: 'B2C / not captured' }}</div>
                        <div>Place of supply {{ $sale->place_of_supply_state ?: 'not captured' }}</div>
                        <div>{{ $sale->billing_address ?: 'No billing address captured' }}</div>
                    </div>
                    @if($sale->customer && $sale->displayBuyerName() !== $sale->customer->name)
                        <div class="mt-3 small border-top pt-2">
                            <div class="text-muted text-uppercase fw-semibold">Customer master (current contact record)</div>
                            <div>{{ $sale->customer->name }}</div>
                            <div>{{ $sale->customer->gstin ? 'GSTIN '.$sale->customer->gstin : 'No GSTIN on master' }}</div>
                        </div>
                    @endif
                    <div class="mt-2 small text-muted">{{ $sale->branch?->displayName() }}
                        @if(\App\Support\Inventory\PosSalePaymentState::displaysAsPaymentPending($sale))
                            · Payment pending
                            @if($sale->payment_method)
                                · Expected {{ $sale->payment_method }}
                            @endif
                        @else
                            · {{ $sale->payment_method }}
                        @endif
                    </div>
                    @if((float) ($sale->wallet_amount ?? 0) > 0)
                        <div class="small mt-2">
                            Radium Money ₹{{ number_format((float) $sale->wallet_amount, 2) }}
                            @php($walletRemaining = round((float) $sale->total - (float) $sale->wallet_amount, 2))
                            @if($walletRemaining > 0.001)
                                · Remaining ₹{{ number_format($walletRemaining, 2) }}
                                @if($sale->payment_method)
                                    via {{ $sale->payment_method }}
                                @endif
                            @else
                                · Paid in full from wallet
                            @endif
                        </div>
                    @endif
                    @if($sale->upiIntent)
                        <div class="small mt-2">
                            UPI {{ $sale->upiIntent->public_ref }}
                            · {{ $sale->upiIntent->receivingAccountLabel() }}
                            @if($sale->payment_reference)
                                · UTR {{ $sale->payment_reference }}
                            @endif
                        </div>
                    @elseif($sale->payment_reference && ! \App\Support\Inventory\PosSalePaymentState::displaysAsPaymentPending($sale))
                        <div class="small text-muted">Ref {{ $sale->payment_reference }}</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <h2 class="pos-section-title mb-2"><i class="bi bi-calculator me-1" aria-hidden="true"></i>Totals</h2>
                    <div class="d-flex justify-content-between gap-3"><span>Subtotal</span><span class="pos-money">₹{{ number_format((float) $sale->subtotal, 2) }}</span></div>
                    <div class="d-flex justify-content-between gap-3"><span>Discount</span><span class="pos-money">₹{{ number_format((float) $sale->discount, 2) }}</span></div>
                    <div class="d-flex justify-content-between gap-3"><span>Tax</span><span class="pos-money">₹{{ number_format((float) $sale->tax, 2) }}</span></div>
                    <div class="d-flex justify-content-between gap-3 fw-semibold"><span>Total</span><span class="pos-money">₹{{ number_format((float) $sale->total, 2) }}</span></div>
                </div>
            </div>
        </div>
    </div>

    @include('pos.sales.partials.shiprocket-shipping')

    <div class="card border-0 shadow-sm mb-3">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle pos-sale-products">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Qty</th>
                        <th class="text-end">Price</th>
                        <th class="text-end">Tax</th>
                        <th class="text-end">Total</th>
                        <th>Serials</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($sale->lines as $line)
                        @php($serialCount = $line->serials->count())
                        <tr>
                            <td>{{ $line->catalogLabel() }}</td>
                            <td>{{ $line->qty }}</td>
                            <td class="pos-money">₹{{ number_format((float) $line->unit_price, 2) }}</td>
                            <td class="pos-money">₹{{ number_format((float) $line->tax, 2) }}</td>
                            <td class="pos-money">₹{{ number_format((float) $line->line_total, 2) }}</td>
                            <td>
                                @if($serialCount > 10)
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                        <span class="badge text-bg-light border pos-sale-pill">{{ $serialCount }} serials</span>
                                        <input type="search"
                                               class="form-control form-control-sm"
                                               style="max-width: 12rem;"
                                               placeholder="Filter serials..."
                                               aria-label="Filter serials"
                                               data-pos-serial-filter="line-{{ $line->id }}">
                                    </div>
                                @endif
                                <div class="pos-serial-grid {{ $serialCount > 10 ? 'pos-serial-grid--bounded' : '' }}" data-pos-serial-grid="line-{{ $line->id }}">
                                    @foreach($line->serials as $assignment)
                                        <div class="pos-serial-chip d-inline-flex align-items-center gap-1 border rounded px-2 py-1 bg-light-subtle"
                                             data-serial-number="{{ $assignment->serial?->serial_number }}">
                                            <a class="font-monospace" href="{{ route('inventory.serials.show', $assignment->serial) }}">{{ $assignment->serial?->serial_number }}</a>
                                            @if(($canSwapSerial ?? false) && $sale->status === \App\Enums\InventorySaleStatus::Completed && $assignment->serial?->status === \App\Enums\InventorySerialStatus::Sold)
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-outline-primary"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#swap-serial-modal"
                                                    data-sale-serial-id="{{ $assignment->id }}"
                                                    data-serial-number="{{ $assignment->serial?->serial_number }}"
                                                    data-product="{{ $line->catalogLabel() }}"
                                                    data-branch="{{ $sale->branch?->displayName() }}"
                                                    title="Swap Serial"
                                                    aria-label="Swap Serial {{ $assignment->serial?->serial_number }}"
                                                ><i class="bi bi-arrow-left-right" aria-hidden="true"></i><span class="visually-hidden">Swap Serial</span></button>
                                            @endif
                                        </div>
                                        @foreach(($serialSwaps ?? collect())->where('replacement_inventory_serial_id', $assignment->serial_id) as $swap)
                                            <div class="d-flex flex-wrap align-items-center gap-2 small text-muted w-100">
                                                <span class="badge text-bg-light border">Swapped from {{ $swap->originalSerial?->serial_number }} → {{ $swap->replacementSerial?->serial_number }} by {{ $swap->performedBy?->name ?: 'Admin' }} · {{ $swap->executed_at?->timezone(config('app.timezone'))->format('d M Y, H:i') }}</span>
                                                <a href="{{ route('pos.sales.serial-exchanges.pdf', [$sale, $swap]) }}" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener">
                                                    <i class="bi bi-file-earmark-pdf text-danger me-1" aria-hidden="true"></i>Replacement Slip (PDF)
                                                </a>
                                            </div>
                                        @endforeach
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if($canCancel && $sale->status === \App\Enums\InventorySaleStatus::Completed)
        <div class="card border-0 shadow-sm pos-cancel-card">
            <div class="card-body">
                <h2 class="pos-section-title mb-1"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Cancel / return</h2>
                <p class="text-muted small mb-2">Restores serials and quantity to the selling branch and posts a reversing finance journal when the sale was posted. Invoice number is kept. This is not a GST credit note.</p>
                @if($sale->upiIntent || strcasecmp((string) $sale->payment_method, 'UPI') === 0)
                    <div class="alert alert-warning py-2 small mb-2">
                        Cancelling or returning this UPI sale reverses Desk stock and the finance journal only. It does <strong>not</strong> refund the customer through UPI or the bank. Refund any bank credit separately.
                    </div>
                @endif
                <div class="row g-2">
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('pos.sales.cancel', $sale) }}" class="d-flex flex-wrap gap-2" data-once-submit>
                            @csrf
                            <input type="text" name="reason" id="cancel-reason" class="form-control form-control-sm" required placeholder="Cancel reason" aria-label="Cancel reason">
                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Cancel sale</button>
                        </form>
                    </div>
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('pos.sales.return', $sale) }}" class="d-flex flex-wrap gap-2" data-once-submit>
                            @csrf
                            <input type="text" name="reason" id="return-reason" class="form-control form-control-sm" required placeholder="Return reason" aria-label="Return reason">
                            <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-return-left me-1" aria-hidden="true"></i>Return sale</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($canSwapSerial ?? false)
        <div class="modal fade" id="swap-serial-modal" tabindex="-1" aria-labelledby="swap-serial-modal-label" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" action="{{ route('pos.sales.swap-serials.store', $sale) }}" class="modal-content" id="swap-serial-form" data-once-submit>
                    @csrf
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="swap-serial-modal-label">Swap Serial</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted">1-for-1 same SKU swap. The GST invoice and finance journal stay as they are.</p>
                        <input type="hidden" name="inventory_sale_serial_id" id="swap-sale-serial-id" value="{{ old('inventory_sale_serial_id') }}">
                        <input type="hidden" name="idempotency_key" id="swap-idempotency-key" value="{{ old('idempotency_key') }}">
                        <input type="hidden" name="replacement_serial_number" id="swap-replacement-serial" value="{{ old('replacement_serial_number') }}" required>
                        <div class="mb-3">
                            <div class="text-muted text-uppercase small fw-semibold">Returned serial</div>
                            <div class="fw-semibold" id="swap-returned-serial">{{ old('inventory_sale_serial_id') ? 'Selected serial' : '—' }}</div>
                            <div class="small text-muted" id="swap-returned-product"></div>
                            <div class="small text-muted" id="swap-returned-branch"></div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="swap-replacement-search">Replacement serial</label>
                            <input type="text" class="form-control" id="swap-replacement-search" autocomplete="off" placeholder="Search available serials" value="{{ old('replacement_serial_number') }}">
                            <div class="list-group mt-2 d-none" id="swap-replacement-results"></div>
                            <div class="form-text">Same branch, product, and variant. Available and unreserved only.</div>
                            @error('replacement_serial_number')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <fieldset class="mb-3">
                            <legend class="form-label fs-6">Returned unit condition</legend>
                            @foreach(\App\Enums\PosSerialSwapReturnedCondition::cases() as $condition)
                                <div class="form-check">
                                    <input
                                        class="form-check-input"
                                        type="radio"
                                        name="returned_unit_condition"
                                        id="swap-condition-{{ $condition->value }}"
                                        value="{{ $condition->value }}"
                                        @checked(old('returned_unit_condition') === $condition->value)
                                        required
                                    >
                                    <label class="form-check-label" for="swap-condition-{{ $condition->value }}">{{ $condition->label() }}</label>
                                </div>
                            @endforeach
                            @error('returned_unit_condition')<div class="text-danger small">{{ $message }}</div>@enderror
                        </fieldset>
                        <div>
                            <label class="form-label" for="swap-reason">Reason / note</label>
                            <textarea name="reason" id="swap-reason" class="form-control" rows="3" required maxlength="2000">{{ old('reason') }}</textarea>
                            @error('reason')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="swap-serial-submit">Swap Serial</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
    </div>
@endsection

@push('scripts')
    <script>
        document.querySelectorAll('form[data-once-submit]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }
                form.dataset.submitting = '1';
                form.querySelectorAll('button[type="submit"], button:not([type])').forEach(function (button) {
                    button.disabled = true;
                    button.setAttribute('aria-busy', 'true');
                });
            });
        });
    </script>
    @if($canSwapSerial ?? false)
        <script>
            (function () {
                const modal = document.getElementById('swap-serial-modal');
                const form = document.getElementById('swap-serial-form');
                if (!modal || !form) {
                    return;
                }

                const searchUrl = @json(route('pos.sales.swap-serials.search', $sale));
                const saleSerialId = document.getElementById('swap-sale-serial-id');
                const idempotencyKey = document.getElementById('swap-idempotency-key');
                const replacement = document.getElementById('swap-replacement-serial');
                const search = document.getElementById('swap-replacement-search');
                const results = document.getElementById('swap-replacement-results');
                const returnedSerial = document.getElementById('swap-returned-serial');
                const returnedProduct = document.getElementById('swap-returned-product');
                const returnedBranch = document.getElementById('swap-returned-branch');
                const submit = document.getElementById('swap-serial-submit');
                let timer = null;

                function newKey() {
                    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                        return window.crypto.randomUUID();
                    }

                    return 'swap-' + Date.now().toString(36) + '-' + Math.random().toString(16).slice(2);
                }

                function resetSubmitLock() {
                    form.dataset.submitting = '0';
                    if (submit) {
                        submit.disabled = false;
                        submit.removeAttribute('aria-busy');
                    }
                }

                function renderResults(serials) {
                    results.innerHTML = '';
                    if (!serials.length) {
                        results.classList.remove('d-none');
                        const empty = document.createElement('div');
                        empty.className = 'list-group-item small text-muted';
                        empty.textContent = 'No matching available serials.';
                        results.appendChild(empty);
                        return;
                    }

                    results.classList.remove('d-none');
                    serials.forEach(function (serial) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'list-group-item list-group-item-action';
                        button.textContent = serial.serial_number;
                        button.addEventListener('click', function () {
                            replacement.value = serial.serial_number;
                            search.value = serial.serial_number;
                            results.classList.add('d-none');
                        });
                        results.appendChild(button);
                    });
                }

                async function runSearch() {
                    const params = new URLSearchParams();
                    params.set('sale_serial_id', saleSerialId.value);
                    params.set('q', search.value.trim());
                    const response = await fetch(searchUrl + '?' + params.toString(), {
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                    if (!response.ok) {
                        renderResults([]);
                        return;
                    }
                    const body = await response.json();
                    renderResults(body.serials || []);
                }

                modal.addEventListener('show.bs.modal', function (event) {
                    const button = event.relatedTarget;
                    if (!button) {
                        return;
                    }
                    saleSerialId.value = button.getAttribute('data-sale-serial-id') || '';
                    returnedSerial.textContent = button.getAttribute('data-serial-number') || '—';
                    returnedProduct.textContent = button.getAttribute('data-product') || '';
                    returnedBranch.textContent = button.getAttribute('data-branch') || '';
                    replacement.value = '';
                    search.value = '';
                    results.innerHTML = '';
                    results.classList.add('d-none');
                    idempotencyKey.value = newKey();
                    resetSubmitLock();
                    runSearch();
                });

                search.addEventListener('input', function () {
                    replacement.value = '';
                    window.clearTimeout(timer);
                    timer = window.setTimeout(runSearch, 200);
                });

                form.addEventListener('submit', function (event) {
                    if (!replacement.value) {
                        event.preventDefault();
                        event.stopPropagation();
                        form.dataset.submitting = '0';
                        if (submit) {
                            submit.disabled = false;
                            submit.removeAttribute('aria-busy');
                        }
                    }
                }, true);

                @if($errors->any() && old('inventory_sale_serial_id'))
                    const reopenButton = document.querySelector('[data-sale-serial-id="{{ (int) old('inventory_sale_serial_id') }}"]');
                    if (reopenButton && window.bootstrap) {
                        returnedSerial.textContent = reopenButton.getAttribute('data-serial-number') || 'Selected serial';
                        returnedProduct.textContent = reopenButton.getAttribute('data-product') || '';
                        returnedBranch.textContent = reopenButton.getAttribute('data-branch') || '';
                        window.bootstrap.Modal.getOrCreateInstance(modal).show();
                    }
                @endif
            })();
        </script>
    @endif
    <script>
        document.querySelectorAll('[data-pos-serial-filter]').forEach(function (input) {
            input.addEventListener('input', function () {
                const grid = document.querySelector('[data-pos-serial-grid="' + input.getAttribute('data-pos-serial-filter') + '"]');
                if (!grid) {
                    return;
                }
                const query = input.value.trim().toLowerCase();
                grid.querySelectorAll('.pos-serial-chip[data-serial-number]').forEach(function (chip) {
                    const serial = (chip.getAttribute('data-serial-number') || '').toLowerCase();
                    chip.classList.toggle('d-none', query !== '' && serial.indexOf(query) === -1);
                });
            });
        });

        document.querySelectorAll('[data-copy-irn]').forEach(function (button) {
            button.addEventListener('click', function () {
                const irn = button.getAttribute('data-copy-irn') || '';
                if (!irn || !navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
                    return;
                }
                navigator.clipboard.writeText(irn);
            });
        });
    </script>
@endpush
