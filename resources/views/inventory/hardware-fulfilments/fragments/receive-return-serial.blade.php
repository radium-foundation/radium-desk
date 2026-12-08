@php
    $serialRows = collect($serials ?? [])->filter(function ($row): bool {
        $status = $row->status ?? null;
        $statusValue = $status instanceof \App\Enums\HardwareFulfilmentSerialStatus ? $status->value : (string) $status;

        return $statusValue === \App\Enums\HardwareFulfilmentSerialStatus::Allocated->value
            && ($row->inventory_serial_id ?? null) !== null;
    })->values();
    $modalId = 'receive-return-serial-'.$fulfilmentId;
    $dispositions = \App\Enums\HardwareReturnSerialDisposition::cases();
@endphp

@if($serialRows->isNotEmpty())
    @if($compact ?? false)
        <details class="mt-2" id="{{ $modalId }}-panel">
            <summary class="btn btn-sm btn-outline-secondary">Receive return</summary>
            <div class="border rounded p-3 mt-2 bg-light-subtle">
                <h3 class="h6 mb-2">Receive Return / Release Serial</h3>
                @include('inventory.hardware-fulfilments.fragments.receive-return-serial-form', [
                    'fulfilmentId' => $fulfilmentId,
                    'serialRows' => $serialRows,
                    'dispositions' => $dispositions,
                    'formId' => $modalId.'-form',
                ])
            </div>
        </details>
    @else
        <div class="hf-alloc-card mb-3" id="hardware-receive-return">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <p class="text-muted small text-uppercase fw-semibold mb-1">Warehouse</p>
                    <p class="small mb-0">This unit is not with the customer. Receive the return and release the serial.</p>
                </div>
                <button type="button"
                        class="btn btn-outline-primary"
                        data-bs-toggle="modal"
                        data-bs-target="#{{ $modalId }}">
                    Receive Return / Release Serial
                </button>
            </div>
        </div>

        <div class="modal fade" id="{{ $modalId }}" tabindex="-1" aria-labelledby="{{ $modalId }}-label" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="{{ $modalId }}-label">Receive Return / Release Serial</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    @include('inventory.hardware-fulfilments.fragments.receive-return-serial-form', [
                        'fulfilmentId' => $fulfilmentId,
                        'serialRows' => $serialRows,
                        'dispositions' => $dispositions,
                        'formId' => $modalId.'-form',
                        'inModal' => true,
                    ])
                </div>
            </div>
        </div>
    @endif
@endif
