@php
    $modalId = 'cancel-before-pickup-'.$fulfilment->id;
@endphp

<button type="button"
        class="btn btn-outline-danger btn-sm"
        data-bs-toggle="modal"
        data-bs-target="#{{ $modalId }}">
    Cancel Before Pickup
</button>

<div class="modal fade" id="{{ $modalId }}" tabindex="-1" aria-labelledby="{{ $modalId }}-label" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="{{ route('inventory.hardware-fulfilments.cancel-before-pickup.store', $fulfilment) }}">
                @csrf
                <div class="modal-header">
                    <h2 class="modal-title h5" id="{{ $modalId }}-label">Cancel Before Pickup</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted">Cancels the Shiprocket order (if present), marks the shipment cancelled, and returns allocated serial(s) to branch stock. GST invoices and refunds are not changed automatically.</p>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" name="parcel_held_confirmed" id="{{ $modalId }}-confirm" required @checked(old('parcel_held_confirmed'))>
                        <label class="form-check-label" for="{{ $modalId }}-confirm">
                            I confirm the physical parcel has <strong>not</strong> been handed over to the courier.
                        </label>
                    </div>
                    <label for="{{ $modalId }}-reason" class="form-label">Reason <span class="text-danger">*</span></label>
                    <textarea class="form-control"
                              name="reason"
                              id="{{ $modalId }}-reason"
                              rows="3"
                              maxlength="500"
                              required>{{ old('reason') }}</textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-danger">Cancel Shipment &amp; Restock Serial</button>
                </div>
            </form>
        </div>
    </div>
</div>