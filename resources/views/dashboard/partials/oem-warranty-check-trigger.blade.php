@props(['vendor' => null, 'incidentId' => null, 'serial' => null, 'orderNumber' => null])

@php
    use App\Support\Oem\OemWarrantyCheckVendor;

    $vendorEnum = $vendor instanceof OemWarrantyCheckVendor ? $vendor : null;
@endphp

@if($vendorEnum)
    <button type="button"
            class="serial-validation-indicator oem-warranty-check-trigger"
            @if($vendorEnum === OemWarrantyCheckVendor::Startek)
                data-startek-oem-check
                @if(filled($serial))
                    data-serial="{{ $serial }}"
                @endif
                @if(filled($orderNumber))
                    data-order-number="{{ $orderNumber }}"
                @endif
            @else
                data-oem-warranty-check
            @endif
            data-oem-vendor="{{ $vendorEnum->value }}"
            @if($incidentId)
                data-incident-id="{{ $incidentId }}"
            @endif
            data-bs-toggle="tooltip"
            data-bs-placement="top"
            data-bs-title="Check OEM warranty / renewal"
            aria-label="Check OEM warranty / renewal on {{ match ($vendorEnum) {
                OemWarrantyCheckVendor::Mantra => 'Mantra',
                OemWarrantyCheckVendor::Morpho => 'Morpho',
                OemWarrantyCheckVendor::Startek => 'Startek (ACPL)',
            } }}">
        <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
    </button>
@endif