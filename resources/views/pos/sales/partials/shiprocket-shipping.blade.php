@php
    $shipment = $sale->shiprocketShipment;
    $structured = \App\Support\StatutoryInvoice\StatutoryBillingStructured::fromStored($sale->billing_address_structured);
    $defaultAddress = $structured['line1'] ?? $sale->billing_address ?? '';
    $defaultCity = $structured['city'] ?? '';
    $defaultState = $structured['state'] ?? $sale->place_of_supply_state ?? '';
    $defaultPin = $structured['pincode'] ?? '';
@endphp

@if($sale->status === \App\Enums\InventorySaleStatus::Completed)
    <div class="card border-0 shadow-sm mb-3" id="pos-sale-shiprocket">
        <div class="card-body py-2">
            @if($shipment && filled($shipment->awb))
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div class="d-flex flex-wrap align-items-center gap-2 small">
                        <span class="pos-section-title mb-0"><i class="bi bi-truck me-1" aria-hidden="true"></i>Shipping / Shiprocket</span>
                        <span>{{ $shipment->courier_name ?: '—' }}</span>
                        <span class="font-monospace">{{ $shipment->awb }}</span>
                        <span class="badge text-bg-light border pos-sale-pill">{{ $shipment->provider_track_status ?: $shipment->status->value }}</span>
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        @if(filled($shipment->label_url))
                            <a href="{{ $shipment->label_url }}" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" title="Download label">
                                <i class="bi bi-download me-1" aria-hidden="true"></i>Download label
                            </a>
                        @endif
                        <form method="POST" action="{{ route('pos.sales.shiprocket.refresh-tracking', $sale) }}" class="d-inline" data-once-submit>
                            @csrf
                            <button type="submit" class="btn btn-sm btn-outline-secondary" title="Refresh tracking">
                                <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Refresh tracking
                            </button>
                        </form>
                        @if(filled($shipment->tracking_url))
                            <a href="{{ $shipment->tracking_url }}" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" title="Track shipment">
                                <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Track shipment
                            </a>
                        @endif
                    </div>
                </div>
            @else
                <div class="pos-ship-strip">
                    <div>
                        <span class="pos-section-title mb-0"><i class="bi bi-truck me-1" aria-hidden="true"></i>Shipping / Shiprocket</span>
                        <span class="small text-muted ms-1">Dispatch this counter sale via Shiprocket when the customer needs courier delivery.</span>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#pos-shiprocket-modal">
                        <i class="bi bi-send me-1" aria-hidden="true"></i>Ship via Shiprocket
                    </button>
                </div>
            @endif
        </div>
    </div>

    <div class="modal fade" id="pos-shiprocket-modal" tabindex="-1" aria-labelledby="pos-shiprocket-modal-label" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <form method="POST" action="{{ route('pos.sales.shiprocket.dispatch', $sale) }}" class="modal-content" data-once-submit>
                @csrf
                <div class="modal-header">
                    <h2 class="modal-title h5" id="pos-shiprocket-modal-label">Ship {{ $sale->sale_no }} via Shiprocket</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label" for="shipping_name">Recipient name</label>
                            <input type="text" name="shipping_name" id="shipping_name" class="form-control" value="{{ old('shipping_name', $sale->displayBuyerName()) }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="shipping_phone">Phone</label>
                            <input type="text" name="shipping_phone" id="shipping_phone" class="form-control" value="{{ old('shipping_phone', $sale->customer?->phone) }}">
                            @error('shipping_phone')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="shipping_email">Email</label>
                            <input type="email" name="shipping_email" id="shipping_email" class="form-control" value="{{ old('shipping_email', $sale->customer?->email) }}">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="shipping_address">Shipping address</label>
                            <textarea name="shipping_address" id="shipping_address" class="form-control" rows="2">{{ old('shipping_address', $defaultAddress) }}</textarea>
                            @error('shipping_address')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="shipping_city">City</label>
                            <input type="text" name="shipping_city" id="shipping_city" class="form-control" value="{{ old('shipping_city', $defaultCity) }}">
                            @error('shipping_city')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="shipping_state">State</label>
                            <input type="text" name="shipping_state" id="shipping_state" class="form-control" value="{{ old('shipping_state', $defaultState) }}">
                            @error('shipping_state')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="shipping_pincode">PIN</label>
                            <input type="text" name="shipping_pincode" id="shipping_pincode" class="form-control" value="{{ old('shipping_pincode', $defaultPin) }}" maxlength="6">
                            @error('shipping_pincode')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12"><hr class="my-2"></div>
                        <div class="col-md-3">
                            <label class="form-label" for="weight">Weight (kg)</label>
                            <input type="number" step="0.01" min="0.1" name="weight" id="weight" class="form-control" value="{{ old('weight', '0.5') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="length">Length (cm)</label>
                            <input type="number" step="0.1" min="1" name="length" id="length" class="form-control" value="{{ old('length', '20') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="breadth">Breadth (cm)</label>
                            <input type="number" step="0.1" min="1" name="breadth" id="breadth" class="form-control" value="{{ old('breadth', '15') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="height">Height (cm)</label>
                            <input type="number" step="0.1" min="1" name="height" id="height" class="form-control" value="{{ old('height', '10') }}">
                        </div>
                    </div>
                    @error('shipping')<div class="alert alert-danger small mt-3 mb-0">{{ $message }}</div>@enderror
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Shiprocket shipment</button>
                </div>
            </form>
        </div>
    </div>
@endif
