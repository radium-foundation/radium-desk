@php
    $searchParts = array_filter([
        $refund->reference_no,
        $refund->order?->order_id,
        $refund->incident?->display_reference,
        $refund->requester?->name,
    ], fn ($value) => filled($value));
    $searchText = strtolower(implode(' ', $searchParts));
    $drawerUrl = route('refunds.show', ['refund' => $refund, 'drawer' => 1]);
    $showUrl = route('refunds.show', $refund);
@endphp

<tr id="refund-workspace-row-{{ $refund->id }}"
    data-refund-id="{{ $refund->id }}"
    data-refund-drawer-url="{{ $drawerUrl }}"
    data-refund-show-url="{{ $showUrl }}"
    data-search-text="{{ e($searchText) }}"
    class="dashboard-case-row--clickable"
    data-refund-drawer-open>
    <td class="case-reference-cell">
        <a href="{{ $showUrl }}"
           class="case-reference-link text-decoration-none"
           data-refund-drawer-open>
            {{ $refund->reference_no }}
        </a>
    </td>
    <td class="case-order-cell case-meta-cell">
        @if($refund->order)
            <a href="{{ route('orders.show', $refund->order) }}" class="text-decoration-none">
                {{ $refund->order->order_id }}
            </a>
        @else
            —
        @endif
    </td>
    <td class="case-meta-cell d-none d-md-table-cell">
        @if($refund->incident)
            <a href="{{ route('incidents.show', $refund->incident) }}" class="text-decoration-none">
                {{ $refund->incident->display_reference }}
            </a>
        @else
            —
        @endif
    </td>
    <td class="case-meta-cell text-nowrap">{{ number_format((float) $refund->amount, 2) }}</td>
    <td class="status-cell">
        @include('refunds.partials.status-badge', ['status' => $refund->status])
    </td>
    <td class="dashboard-people-cell d-none d-md-table-cell">
        {{ $refund->requester?->name ?? '—' }}
    </td>
    <td class="dashboard-date-cell d-none d-lg-table-cell text-nowrap">
        {{ display_app_datetime_24($refund->created_at) }}
    </td>
    <td class="text-end">
        <div class="btn-group btn-group-sm">
            <a href="{{ $showUrl }}"
               class="btn btn-outline-primary dashboard-btn-compact dashboard-refund-row-action dashboard-u-focus-ring"
               title="View"
               data-refund-drawer-open
               data-refund-drawer-url="{{ $drawerUrl }}"
               data-refund-show-url="{{ $showUrl }}">
                <i class="bi bi-eye" aria-hidden="true"></i>
            </a>
        </div>
    </td>
</tr>
