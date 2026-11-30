@php
    use App\Enums\HardwareWorkspaceScope;

    $incidentId = $incidentId ?? null;
    $operableFulfilmentIds = $operableFulfilmentIds ?? [];
    $canOperateHardware = (bool) ($canOperateHardware ?? false);
    $isShippedScope = (bool) ($isShippedScope ?? false);
    $searchText = strtolower(trim(implode(' ', array_filter([
        $row->sourceId,
        $row->customer,
        $row->product,
        $row->serialStatus,
        collect($row->productDetails())->pluck('label')->implode(' '),
    ]))));
    $canMutate = ! $isShippedScope
        && $row->mutatingAction
        && (
            ($row->fulfilmentId && isset($operableFulfilmentIds[$row->fulfilmentId]))
            || ($row->nextAction === 'Open Fulfilment' && $canOperateHardware && $row->supportOrderId)
        );
    $actionDialogUrl = $row->fulfilmentId && isset($operableFulfilmentIds[$row->fulfilmentId])
        ? route('inventory.hardware-fulfilments.action-dialog', $row->fulfilmentId)
        : $row->awaitingActionDialogUrl();
@endphp
<tr @class([
        'dashboard-case-row--clickable',
        'dashboard-hardware-row',
    ])
    @if($incidentId) data-incident-id="{{ $incidentId }}" @endif
    data-search-text="{{ $searchText }}"
    data-hardware-order="{{ $row->sourceId }}"
    @if($row->supportOrderId) data-hardware-support-order-id="{{ $row->supportOrderId }}" @endif
    @if($row->fulfilmentId) data-hardware-fulfilment-id="{{ $row->fulfilmentId }}" @endif
    data-hardware-queue="{{ $row->dashboardQueue()->value }}"
    data-hardware-next-action="{{ $row->nextAction }}">
    <td class="dashboard-select-cell">
        <input type="checkbox"
               class="form-check-input"
               data-hardware-select
               value="{{ $row->fulfilmentId ?? $row->sourceId }}"
               @if($row->fulfilmentId) data-hardware-fulfilment-id="{{ $row->fulfilmentId }}" @endif
               @if($row->supportOrderId) data-hardware-support-order-id="{{ $row->supportOrderId }}" @endif
               aria-label="Select {{ $row->sourceId }}">
    </td>
    <td class="case-order-cell">
        <div class="fw-semibold">{{ $row->sourceId }}</div>
    </td>
    <td class="dashboard-hardware-customer-cell">
        <span class="dashboard-hardware-customer">{{ $row->customer }}</span>
        @if($row->isB2bCustomer)
            <sup class="dashboard-hardware-b2b"
                 title="B2B customer"
                 aria-label="B2B customer">B</sup>
        @endif
    </td>
    <td class="d-none d-lg-table-cell dashboard-hardware-datetime-cell dashboard-timeline-cell-wrap">
        <time class="dashboard-timeline-cell dashboard-u-datetime-compact"
              datetime="{{ $row->orderDateIst }}"
              title="{{ $row->compactTimelineTitle() }}">{{ $row->compactTimelineDisplay() }}</time>
    </td>
    <td class="d-none d-md-table-cell dashboard-hardware-product-cell">
        @include('dashboard.partials.hardware-product-cell', ['row' => $row])
    </td>
    <td class="case-serial-cell">
        @include('inventory.hardware-fulfilments.fragments.serial-summary', [
            'serials' => $row->allocatedSerials(),
            'expected' => $row->expectedSerialQuantity,
            'compact' => $row->serialDisplay(),
            'id' => 'hardware-workspace-serial-'.$row->sourceId,
        ])
    </td>
    <td class="dashboard-hardware-status-cell">
        @php
            $operatorStatus = $row->operatorStatus();
            $statusTone = match (true) {
                in_array($operatorStatus, ['Blocked', 'Owner HOLD / recovery authorization required', 'Split-tender recovery required'], true) => 'danger',
                in_array($operatorStatus, ['Awaiting Serial', 'AWB Pending', 'Product mapping required', 'Awaiting handoff'], true) => 'warning',
                in_array($operatorStatus, ['Completed', 'Delivered', 'Ready for Shipment', 'Ready for Pickup'], true) => 'success',
                default => 'neutral',
            };
        @endphp
        <span @class([
            'dashboard-hardware-status-pill',
            'dashboard-hardware-status-pill--'.$statusTone,
        ])>{{ $operatorStatus }}</span>
        @if($isShippedScope && $row->awbStatus !== 'Not assigned' && $row->awbStatus !== 'None')
            <div class="dashboard-hardware-shipment-meta text-muted small">AWB {{ $row->awbStatus }}</div>
        @endif
        @if($row->source === 'RIN' && $row->operatorStatus() === 'Blocked')
            <div class="text-muted small">RIN mapping required</div>
        @endif
    </td>
    <td class="dashboard-hardware-action-cell">
        @if($canMutate && $actionDialogUrl)
            <button type="button"
                    class="btn btn-sm btn-primary dashboard-btn-compact dashboard-hardware-action-btn"
                    data-hardware-action-dialog="{{ $actionDialogUrl }}"
                    data-hardware-fulfilment-link>
                {{ $row->nextAction }}
            </button>
        @else
            <span class="btn btn-sm btn-outline-primary dashboard-btn-compact dashboard-hardware-action-btn">{{ $row->nextAction }}</span>
        @endif
    </td>
</tr>
