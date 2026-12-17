@props(['serviceCase'])

@php
    use App\Enums\SerialValidationSeverity;
    use App\Services\SerialValidation\SerialPlaceholderService;
    use App\Services\SerialValidation\SerialValidationService;
    use App\Support\Oem\OemWarrantyCheckVendor;
    use App\Support\Oem\OemWarrantyCheckVendorResolver;

    $order = $serviceCase->order;
    $isInquiry = $order?->isInquiryOrder() ?? false;
    $isLocked = $order?->isSerialLocked() ?? false;
    $canAssign = $order && ! $isInquiry && auth()->user()?->can('assignSerial', $order);
    $oemWarrantyVendor = null;

    if ($order !== null && $isLocked && filled($order->serial_number)) {
        $serialValidation = app(SerialPlaceholderService::class)->isPlaceholder((string) $order->serial_number)
            ? null
            : app(SerialValidationService::class)->validateForOrder((string) $order->serial_number, $order);

        if ($serialValidation?->severity === SerialValidationSeverity::Pass) {
            $oemWarrantyVendor = app(OemWarrantyCheckVendorResolver::class)->resolveForOrder($order);
        }
    }
@endphp

<td class="serial-number-cell case-serial-cell case-meta-cell"
    @if($canAssign && ! $isLocked)
        data-inline-serial="true"
        data-order-id="{{ $order->id }}"
        data-incident-id="{{ $serviceCase->id }}"
        data-store-url="{{ route('orders.serial.store', $order) }}"
    @endif>
    @if($isInquiry)
        —
    @elseif($isLocked && $order?->serial_number)
        <div class="d-flex align-items-center serial-number-ready">
            <x-copyable-identifier
                :value="$order->serial_number"
                class="serial-display-value dashboard-u-serial-value"
                data-bs-toggle="tooltip"
                data-bs-placement="top"
                data-bs-title="{{ $order->serial_number }}"
            />
            @include('orders.partials.serial-validation-badge', ['order' => $order, 'compact' => true])
            @include('dashboard.partials.oem-warranty-check-trigger', [
                'vendor' => $oemWarrantyVendor,
                'incidentId' => $serviceCase->id,
                'serial' => $oemWarrantyVendor === OemWarrantyCheckVendor::Startek
                    ? (string) $order->serial_number
                    : null,
                'orderNumber' => $oemWarrantyVendor === OemWarrantyCheckVendor::Startek
                    ? (string) $order->order_id
                    : null,
            ])
        </div>
    @elseif($canAssign)
        <button type="button"
                class="serial-cell-trigger transaction-cell-trigger dashboard-u-transaction-add dashboard-u-transition dashboard-u-focus-ring"
                aria-label="Enter serial number"
                data-bs-toggle="tooltip"
                data-bs-placement="top"
                data-bs-title="Enter serial number">
            <i class="bi bi-plus-lg" aria-hidden="true"></i>
        </button>
        <div class="transaction-inline-editor d-none">
            <div class="input-group input-group-sm">
                <input type="text"
                       class="form-control transaction-inline-input serial-inline-input"
                       placeholder="Serial Number"
                       maxlength="100"
                       aria-label="Serial Number">
                <button type="button" class="btn btn-outline-success serial-inline-save" aria-label="Save">
                    <i class="bi bi-check-lg"></i>
                </button>
            </div>
            <div class="invalid-feedback small transaction-inline-error serial-inline-error"></div>
        </div>
    @else
        —
    @endif
</td>
