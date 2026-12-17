<form method="POST"
      action="{{ route('inventory.hardware-fulfilments.invoice.store', $fulfilment) }}"
      data-hardware-action-form
      id="hardware-action-invoice-form">
    @csrf
    <x-c360.section-card title="Invoice summary" class="mb-2">
        @if($buyerGstinInvalid ?? false)
            <div class="alert alert-danger py-2 px-3 small mb-3" role="alert">
                B2B issuance requires a valid 15-character GSTIN. Fix the GSTIN, or clear it to treat this order as B2C.
            </div>
        @endif
        <dl class="row small mb-0">
            <dt class="col-4">Order</dt>
            <dd class="col-8">{{ $row->sourceId }}</dd>
            <dt class="col-4">Product</dt>
            <dd class="col-8">{{ $row->productDisplay() }}</dd>
            <dt class="col-4">Serial</dt>
            <dd class="col-8">
                @include('inventory.hardware-fulfilments.fragments.serial-summary', [
                    'serials' => $row->allocatedSerials(),
                    'expected' => $row->expectedSerialQuantity,
                    'compact' => $row->serialDisplay(),
                    'id' => 'hardware-invoice-serial-summary',
                ])
            </dd>
            <dt class="col-4">Payment</dt>
            <dd class="col-8">{{ $row->payment }}</dd>
            <dt class="col-4">Buyer GSTIN</dt>
            <dd class="col-8">
                @if($buyerGstinInvalid ?? false)
                    <span class="font-monospace">{{ $buyerGstin }}</span>
                    <span class="badge text-bg-danger ms-1">Invalid GSTIN</span>
                @elseif(filled($buyerGstin ?? null))
                    <span class="font-monospace">{{ $buyerGstin }}</span>
                    <span class="badge text-bg-light text-dark border ms-1">B2B</span>
                @else
                    B2C (No GSTIN)
                @endif
            </dd>
        </dl>
    </x-c360.section-card>
    <x-c360.modal-footer>
        <button type="button" class="btn c360-dialog-btn-ghost" data-bs-dismiss="modal">Cancel</button>
        @if(($buyerGstinInvalid ?? false) && filled($correctCustomerDetailsUrl ?? null))
            <button type="button"
                    class="btn c360-dialog-btn-primary"
                    data-hardware-open-workspace-modal="{{ $correctCustomerDetailsUrl }}">
                Correct Customer GSTIN
            </button>
        @endif
        <button type="submit"
                class="btn c360-dialog-btn-primary"
                data-hardware-action-submit
                @disabled($buyerGstinInvalid ?? false)>
            Issue Invoice
        </button>
    </x-c360.modal-footer>
</form>
