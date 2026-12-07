@php
    use App\Enums\HardwareWorkspaceScope;
    use App\Support\HardwareFulfilment\HardwareWorkspaceActionDisplay;
    use App\Support\HardwareFulfilment\HardwareWorkspaceCustomerDisplay;

    $incidentId = $incidentId ?? null;
    $operableFulfilmentIds = $operableFulfilmentIds ?? [];
    $canOperateHardware = (bool) ($canOperateHardware ?? false);
    $showBulkSelection = (bool) ($showBulkSelection ?? $canOperateHardware);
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
    $customerFull = HardwareWorkspaceCustomerDisplay::normalizeFullName($row->customer);
    $customerFirst = HardwareWorkspaceCustomerDisplay::firstNameTitleCase($row->customer);
    $actionLabel = HardwareWorkspaceActionDisplay::compactLabel($row->nextAction);
    $actionAccessible = $row->nextAction !== $actionLabel
        ? $row->nextAction
        : $actionLabel;
    $workspaceSerials = $row->allocatedSerials();
    $workspaceSerialGrid = $row->workspaceSerialGridDisplay();
    $workspaceSerialSingleDisplay = count($workspaceSerials) === 1
        ? $workspaceSerialGrid
        : null;
    $isReviewFilter = (bool) ($isReviewFilter ?? false);
    $reviewClaims = $reviewClaims ?? [];
    $canAdministerReview = (bool) ($canAdministerReview ?? false);
    $reviewAssignees = $reviewAssignees ?? [];
    $reviewClaim = $isReviewFilter && $row->fulfilmentId
        ? ($reviewClaims[$row->fulfilmentId] ?? null)
        : null;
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
    @if($showBulkSelection)
        <td class="dashboard-select-cell">
            <input type="checkbox"
                   class="form-check-input"
                   data-hardware-select
                   value="{{ $row->fulfilmentId ?? $row->sourceId }}"
                   @if($row->fulfilmentId) data-hardware-fulfilment-id="{{ $row->fulfilmentId }}" @endif
                   @if($row->supportOrderId) data-hardware-support-order-id="{{ $row->supportOrderId }}" @endif
                   aria-label="Select {{ $row->sourceId }}">
        </td>
    @endif
    <td class="case-order-cell">
        <div class="fw-semibold">{{ $row->sourceId }}</div>
    </td>
    <td class="dashboard-hardware-customer-cell">
        <span class="dashboard-hardware-customer"
              title="{{ $customerFull !== '' ? $customerFull : $row->customer }}"
              aria-label="Customer {{ $customerFull !== '' ? $customerFull : $row->customer }}">{{ $customerFirst }}</span>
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
            'serials' => $workspaceSerials,
            'expected' => $row->expectedSerialQuantity,
            'compact' => $workspaceSerialGrid,
            'singleDisplay' => $workspaceSerialSingleDisplay,
            'id' => 'hardware-workspace-serial-'.$row->sourceId,
            'wrapperClass' => 'dashboard-hardware-serial-compact',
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
            $statusTitle = $operatorStatus;
            if ($isShippedScope && $row->awbStatus !== 'Not assigned' && $row->awbStatus !== 'None') {
                $statusTitle .= ' · AWB '.$row->awbStatus;
            }
            if ($row->source === 'RIN' && $operatorStatus === 'Blocked') {
                $statusTitle .= ' · RIN mapping required';
            }
        @endphp
        <span @class([
            'dashboard-hardware-status-pill',
            'dashboard-hardware-status-pill--'.$statusTone,
        ])
              title="{{ $statusTitle }}"
              aria-label="{{ $statusTitle }}">{{ $operatorStatus }}</span>
    </td>
    <td class="dashboard-hardware-action-cell">
        @if($isReviewFilter && $row->fulfilmentId)
            <div class="d-flex flex-wrap gap-1 align-items-center">
                @if(is_array($reviewClaim) && ($reviewClaim['status'] ?? '') === 'claimed')
                    <span class="dashboard-hardware-status-pill dashboard-hardware-status-pill--neutral"
                          data-hardware-review-owner
                          title="Claimed by {{ $reviewClaim['name'] }}">Claimed by {{ $reviewClaim['name'] }}</span>
                    <span class="btn btn-sm btn-outline-primary dashboard-btn-compact dashboard-hardware-action-btn"
                          data-hardware-view
                          title="View customer"
                          aria-label="View {{ $row->sourceId }}">View</span>
                    @if($canAdministerReview)
                        <form method="POST" action="{{ route('dashboard.hardware.review.release', $row->fulfilmentId) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-sm btn-outline-secondary dashboard-btn-compact" data-hardware-review-release>Release</button>
                        </form>
                        <form method="POST" action="{{ route('dashboard.hardware.review.reassign', $row->fulfilmentId) }}" class="d-inline-flex gap-1 align-items-center">
                            @csrf
                            <select name="assignee_id" class="form-select form-select-sm" aria-label="Reassign {{ $row->sourceId }}" required>
                                <option value="">Agent</option>
                                @foreach($reviewAssignees as $assignee)
                                    <option value="{{ $assignee['id'] }}">{{ $assignee['name'] }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-outline-secondary dashboard-btn-compact" data-hardware-review-reassign>Reassign</button>
                        </form>
                    @endif
                @else
                    <form method="POST" action="{{ route('dashboard.hardware.review.claim', $row->fulfilmentId) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-primary dashboard-btn-compact" data-hardware-review-claim>Claim</button>
                    </form>
                @endif
                @if($canAdministerReview)
                    <form method="POST" action="{{ route('dashboard.hardware.review.dismiss', $row->fulfilmentId) }}" class="d-inline-flex gap-1 align-items-center">
                        @csrf
                        <select name="outcome" class="form-select form-select-sm" aria-label="Review outcome for {{ $row->sourceId }}" required>
                            <option value="review_taken">5★ Review Taken</option>
                            <option value="declined">Customer Declined</option>
                            <option value="unreachable">Unreachable</option>
                            <option value="other">Other</option>
                        </select>
                        <input type="text" name="notes" class="form-control form-control-sm" placeholder="Note" maxlength="1000" aria-label="Optional review note for {{ $row->sourceId }}">
                        <button type="submit" class="btn btn-sm btn-outline-danger dashboard-btn-compact" data-hardware-review-dismiss>Review Done</button>
                    </form>
                @endif
            </div>
        @elseif(! $canOperateHardware)
            <span class="btn btn-sm btn-outline-primary dashboard-btn-compact dashboard-hardware-action-btn"
                  data-hardware-view
                  title="View customer"
                  aria-label="View {{ $row->sourceId }}">View</span>
        @elseif($canMutate && $actionDialogUrl)
            <button type="button"
                    class="btn btn-sm btn-primary dashboard-btn-compact dashboard-hardware-action-btn"
                    data-hardware-action-dialog="{{ $actionDialogUrl }}"
                    data-hardware-fulfilment-link
                    title="{{ $actionAccessible }}"
                    aria-label="{{ $actionAccessible }}">
                {{ $actionLabel }}
            </button>
        @else
            <span class="btn btn-sm btn-outline-primary dashboard-btn-compact dashboard-hardware-action-btn"
                  title="{{ $actionAccessible }}"
                  aria-label="{{ $actionAccessible }}">{{ $actionLabel }}</span>
        @endif
    </td>
</tr>
