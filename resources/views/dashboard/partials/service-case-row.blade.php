@php
    use App\Enums\SerialValidationSeverity;
    use App\Services\SerialValidation\SerialPlaceholderService;
    use App\Services\SerialValidation\SerialValidationService;
    use App\Support\Dashboard\ScheduledAppointmentRowBadgePresenter;

    $order = $serviceCase->order;
    $isCompleted = $order?->isTransactionLocked() ?? false;
    $searchParts = array_filter([
        $order?->order_id,
        $serviceCase->display_reference,
        $order?->customer_name,
        $order?->customer_email,
        $order?->customer_phone,
        $order?->serial_number,
        $order?->displayDeviceModelName(),
    ], fn ($value) => filled($value));
    $searchText = strtolower(implode(' ', $searchParts));
    $isScheduledWorkspace = (bool) ($isScheduledWorkspace ?? false);
    $scheduledAppointmentPresentation = $isScheduledWorkspace
        ? app(ScheduledAppointmentRowBadgePresenter::class)->present($serviceCase)
        : null;
    $serialValidation = null;

    if ($order !== null
        && filled($order->serial_number)
        && ! app(SerialPlaceholderService::class)->isPlaceholder((string) $order->serial_number)) {
        $serialValidation = app(SerialValidationService::class)->validateForOrder((string) $order->serial_number, $order);
    }

    $compactAgentLayout = $compactAgentLayout ?? false;
    $hardwareFulfilmentUrl = $hardwareFulfilmentUrl
        ?? \App\Support\HardwareFulfilment\HardwareFulfilmentNavigation::urlFor(auth()->user(), $order);
@endphp

<tr id="service-case-row-{{ $serviceCase->id }}"
    data-incident-id="{{ $serviceCase->id }}"
    data-order-id="{{ $order?->id }}"
    data-customer-360-label="{{ $serviceCase->display_reference }}"
    data-search-text="{{ e($searchText) }}"
    @class([
        'dashboard-case-row--clickable' => true,
        'dashboard-case-row--completed' => $isCompleted,
        'dashboard-case-row--pending' => $order && ! $isCompleted,
    ])>
    @if($canSelectRows ?? false)
        <td class="dashboard-select-cell">
            @if($order && ! $isCompleted && ! $order->isInquiryOrder())
                <input type="checkbox"
                       class="form-check-input service-case-select"
                       value="{{ $serviceCase->id }}"
                       data-order-id="{{ $order->id }}"
                       aria-label="Select {{ $serviceCase->display_reference }}">
            @endif
        </td>
    @endif
    <td class="case-order-cell case-meta-cell">
        @php
            $hasRealOrder = $order !== null && ! $order->isInquiryOrder();
            $customerFullName = trim((string) ($order?->customer_name ?? ''));
            $customerFirstName = '';

            if ($customerFullName !== '') {
                $customerNameParts = preg_split('/\s+/u', $customerFullName, 2) ?: [];
                $customerFirstName = trim((string) ($customerNameParts[0] ?? ''));
            }

            $commercialBadgeLabel = $commercialState['dashboard_badge_label'] ?? null;
            $commercialBadgeHeadline = $commercialState['headline'] ?? null;
            $commercialBadgeTooltip = filled($commercialBadgeHeadline)
                ? (string) $commercialBadgeHeadline
                : (string) ($commercialBadgeLabel ?? '');
            $commercialBadgeIcon = match ($commercialState['state'] ?? null) {
                'refund_completed' => 'bi-arrow-counterclockwise',
                'refund_initiated' => 'bi-hourglass-split',
                'service_restored' => 'bi-arrow-repeat',
                default => 'bi-info-circle',
            };
        @endphp
        <div class="case-order-cell__stack">
            <div class="case-order-cell__primary">
                @if($hasRealOrder)
                    <x-order-identifier
                        :order="$order"
                        :incident="$serviceCase"
                        :href="route('orders.show', $order)"
                        data-bs-toggle="tooltip"
                        data-bs-placement="top"
                        data-bs-title="{{ $order->order_id }}"
                    />
                    <a href="{{ route('incidents.show', $serviceCase) }}"
                       class="case-reference-link visually-hidden">
                        {{ $serviceCase->display_reference }}
                    </a>
                @else
                    <a href="{{ route('incidents.show', $serviceCase) }}"
                       class="case-reference-link case-order-cell__reference text-decoration-none">
                        {{ $serviceCase->display_reference }}
                    </a>
                @endif
                @if($serviceCase->high_priority)
                    @include('dashboard.partials.high-priority-badge')
                @endif
                @if(filled($commercialBadgeLabel))
                    <span class="dashboard-commercial-badge dashboard-commercial-badge--icon dashboard-commercial-badge--{{ $commercialState['state'] }}"
                          role="img"
                          aria-label="{{ $commercialBadgeLabel }}"
                          data-bs-toggle="tooltip"
                          data-bs-placement="top"
                          title="{{ $commercialBadgeTooltip }}"
                          data-bs-title="{{ $commercialBadgeTooltip }}">
                        <i class="bi {{ $commercialBadgeIcon }}" aria-hidden="true"></i>
                    </span>
                @endif
            </div>
            @if($customerFirstName !== '')
                <span class="case-order-cell__customer"
                      title="{{ $customerFullName }}"
                      data-bs-toggle="tooltip"
                      data-bs-placement="top"
                      data-bs-title="{{ $customerFullName }}">{{ $customerFirstName }}</span>
            @endif
            @if(filled($hardwareFulfilmentUrl))
                <a href="{{ $hardwareFulfilmentUrl }}"
                   class="dashboard-hardware-fulfilment-link"
                   data-hardware-fulfilment-link
                   title="Open fulfilment and shipment workflow">
                    Fulfilment / Shipment
                </a>
            @endif
        </div>
    </td>
    @include('dashboard.partials.serial-number-cell', ['serviceCase' => $serviceCase])
    <td @class(['status-sla-cell', 'appointment-status-cell' => $isScheduledWorkspace])>
        @include('dashboard.partials.status-sla-cell', [
            'serviceCase' => $serviceCase,
            'order' => $order,
            'isScheduledWorkspace' => $isScheduledWorkspace,
            'scheduledAppointmentPresentation' => $scheduledAppointmentPresentation,
            'commercialState' => $commercialState ?? null,
        ])
    </td>
    @include('dashboard.partials.transaction-id-cell', [
        'serviceCase' => $serviceCase,
        'canManageTransactions' => $canManageTransactions ?? false,
        'commercialState' => $commercialState ?? null,
        'requiresLegacyVerification' => $requiresLegacyVerification
            ?? ($order !== null && app(\App\Services\CustomerVerificationService::class)->requiresLegacyVerification($order)),
        'legacyVerificationUrl' => $legacyVerificationUrl
            ?? ($order !== null ? route('orders.legacy-verification.store', $order) : null),
        'legacyVerificationMode' => $legacyVerificationMode
            ?? ($order !== null
                ? app(\App\Services\CustomerVerificationService::class)->legacyVerificationMode($order)
                : 'customer'),
    ])
    <td class="source-cell d-none d-md-table-cell">
        @include('dashboard.partials.source-icon', ['source' => $serviceCase->source])
    </td>
    <td class="case-meta-cell dashboard-people-cell d-none d-md-table-cell">
        <div class="dashboard-people-avatars">
            @if($serviceCase->assignee)
                <x-dashboard-user-avatar :user="$serviceCase->assignee" aria-prefix="Assigned To" />
            @endif
            @if($serviceCase->creator)
                <x-dashboard-user-avatar :user="$serviceCase->creator" aria-prefix="Logged by" />
            @endif
            @if(! $serviceCase->assignee && ! $serviceCase->creator)
                —
            @endif
        </div>
    </td>
    <td class="case-meta-cell dashboard-timeline-cell-wrap d-none d-lg-table-cell">
        @include('dashboard.partials.timeline-cell', ['serviceCase' => $serviceCase])
    </td>
    @include('dashboard.partials.device-model-cell', ['serviceCase' => $serviceCase])
</tr>
