@php
    $fulfilmentId = (int) ($fulfilmentId ?? 0);
    $serialRequirements = collect($serialRequirements ?? []);
    $firstLine = $serialRequirements->first();
    $itemId = (int) ($firstLine['commerce_order_item_id'] ?? 0);
    $replacementModalId = 'post-rto-replacement-'.$fulfilmentId;
    $noReshipModalId = 'post-rto-no-reship-'.$fulfilmentId;
@endphp

<div class="hf-alloc-card mb-3" id="hardware-post-rto-actions">
    <p class="hf-show-kicker">Post-RTO resolution</p>
    <p class="text-muted small mb-3">
        Original shipment is RTO and the returned serial is already back in stock.
        Choose how to close this fulfilment out of <strong>Needs Action / Awaiting Serial</strong>.
    </p>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#{{ $replacementModalId }}">
            Allocate Replacement Serial &amp; Close
        </button>
        <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#{{ $noReshipModalId }}">
            Close RTO — No Reship
        </button>
    </div>
</div>

<div class="modal fade" id="{{ $replacementModalId }}" tabindex="-1" aria-labelledby="{{ $replacementModalId }}-label" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="POST" action="{{ route('inventory.hardware-fulfilments.post-rto.replacement-close', $fulfilmentId) }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="{{ $replacementModalId }}-label">Allocate Replacement Serial &amp; Close</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">
                    Deduct one available serial for this SKU at the fulfilment branch. Original GST invoice serial history is preserved.
                </p>
                @if($itemId > 0)
                    <input type="hidden" name="commerce_order_item_id" value="{{ $itemId }}">
                    <div class="mb-3" data-post-rto-picker data-item-id="{{ $itemId }}" data-search-url="{{ route('inventory.hardware-fulfilments.serials.search', $fulfilmentId) }}">
                        <label class="form-label" for="post-rto-serial-search-{{ $fulfilmentId }}">Replacement serial</label>
                        <input
                            id="post-rto-serial-search-{{ $fulfilmentId }}"
                            type="search"
                            class="form-control js-post-rto-serial-query mb-2"
                            placeholder="Search available serials"
                            autocomplete="off"
                        >
                        <div class="list-group js-post-rto-serial-results mb-2" role="listbox" aria-label="Available serials"></div>
                        <input
                            type="text"
                            name="replacement_serial"
                            class="form-control"
                            required
                            placeholder="Selected serial number"
                            value="{{ old('replacement_serial') }}"
                        >
                    </div>
                @else
                    <div class="mb-3">
                        <label class="form-label" for="post-rto-serial-{{ $fulfilmentId }}">Replacement serial</label>
                        <input
                            id="post-rto-serial-{{ $fulfilmentId }}"
                            type="text"
                            name="replacement_serial"
                            class="form-control"
                            required
                            value="{{ old('replacement_serial') }}"
                        >
                    </div>
                @endif
                <div class="mb-3">
                    <label class="form-label" for="post-rto-replacement-note-{{ $fulfilmentId }}">Note (optional)</label>
                    <textarea id="post-rto-replacement-note-{{ $fulfilmentId }}" name="note" class="form-control" rows="2" placeholder="e.g. 2nd replacement AWB sent manually">{{ old('note') }}</textarea>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" value="1" id="post-rto-confirm-replacement-{{ $fulfilmentId }}" name="confirm_replacement" required>
                    <label class="form-check-label" for="post-rto-confirm-replacement-{{ $fulfilmentId }}">
                        I confirm this replacement serial was shipped outside Desk and should be deducted from branch stock.
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Allocate &amp; Close</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="{{ $noReshipModalId }}" tabindex="-1" aria-labelledby="{{ $noReshipModalId }}-label" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('inventory.hardware-fulfilments.post-rto.no-reship-close', $fulfilmentId) }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="{{ $noReshipModalId }}-label">Close RTO — No Reship</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning small py-2" role="alert">
                    Closes this RTO order out of Needs Action without changing stock. Use only when no replacement hardware will be shipped.
                </div>
                <div class="mb-3">
                    <label class="form-label" for="post-rto-close-reason-{{ $fulfilmentId }}">Reason</label>
                    <textarea id="post-rto-close-reason-{{ $fulfilmentId }}" name="close_reason" class="form-control" rows="2" required placeholder="Refunded / No reship">{{ old('close_reason') }}</textarea>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" value="1" id="post-rto-confirm-no-reship-{{ $fulfilmentId }}" name="confirm_no_reship" required>
                    <label class="form-check-label" for="post-rto-confirm-no-reship-{{ $fulfilmentId }}">
                        I confirm no replacement hardware will be shipped for this order.
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-outline-secondary">Close without reship</button>
            </div>
        </form>
    </div>
</div>