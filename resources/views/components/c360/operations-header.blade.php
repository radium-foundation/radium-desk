@props([
    'incident',
    'order',
    'device' => [],
    'healthCard' => [],
    'summary' => [],
    'isWaitingForCustomer' => false,
    'waitingStateCard' => null,
    'isHardwareOrder' => false,
    'overflowMenuGroups' => [],
    'emailUnreadCount' => 0,
])

@php
    use App\Enums\IncidentStatus;
    use App\Support\Customer360\Customer360AgentLanguagePresenter;
    use App\Support\Customer360\Customer360AgentNamePresenter;
    use App\Support\Customer360\ScheduledSupportAppointmentContext;

    $isHardwareOrder = (bool) $isHardwareOrder;
    $openCases = (int) ($summary['open_cases'] ?? 0);
    $repeatContact = is_array($healthCard['repeat_contact'] ?? null) ? $healthCard['repeat_contact'] : [];
    $highUrgency = (bool) ($repeatContact['high_urgency'] ?? false);
    $contactsToday = (int) ($repeatContact['total_today'] ?? 0);

    $healthStatus = match (true) {
        $highUrgency => ['status' => 'critical', 'label' => 'Critical'],
        $contactsToday > 0 => ['status' => 'attention', 'label' => 'Needs Attention'],
        ! $isHardwareOrder && $openCases > 0 => ['status' => 'attention', 'label' => 'Needs Attention'],
        $isHardwareOrder => null,
        default => ['status' => 'healthy', 'label' => 'Healthy'],
    };

    $statusLabel = ($isWaitingForCustomer || is_array($waitingStateCard))
        ? 'Waiting customer'
        : $incident->status->label();

    $statusVariant = ($isWaitingForCustomer || is_array($waitingStateCard))
        ? 'waiting'
        : match ($incident->status->value) {
            'open' => 'warning',
            'in_progress' => 'info',
            'awaiting_product_details' => 'primary',
            'resolved' => 'success',
            'closed' => 'neutral',
            default => 'neutral',
        };

    $showStatusChip = ! (
        $isHardwareOrder
        && ! ($isWaitingForCustomer || is_array($waitingStateCard))
        && $incident->status === IncidentStatus::AwaitingProductDetails
    );

    $supportAppointment = app(ScheduledSupportAppointmentContext::class)->forIncident($incident);
    $overdueChip = Customer360AgentLanguagePresenter::overdueAttentionChip(
        $incident,
        $supportAppointment,
        is_array($waitingStateCard) ? $waitingStateCard : null,
        $isHardwareOrder,
    );

    $product = $order !== null && filled($order->product_name ?? null)
        ? $order->product_name
        : ($device['product_name'] ?? $device['model_short'] ?? $device['model_canonical'] ?? null);

    $serial = $device['serial_number'] ?? ($order->serial_number ?? null);
    $servicePlan = $device['service_plan'] ?? null;
    if ($servicePlan === null && $order !== null && is_array($order->service_history ?? null) && ($order->service_history[0] ?? null) !== null) {
        $servicePlanCandidate = $order->service_history[0];
        $servicePlan = is_scalar($servicePlanCandidate) ? trim((string) $servicePlanCandidate) : null;
        $servicePlan = $servicePlan !== '' ? $servicePlan : null;
    }
    $customerName = filled($healthCard['name'] ?? null)
        ? $healthCard['name']
        : ($order->customer_name ?? null);
    $assignedAgent = Customer360AgentNamePresenter::displayFirstName(
        $incident->assignee?->name,
        $incident->assignee?->first_name,
    );
    $agentInitial = filled($assignedAgent)
        ? mb_strtoupper(mb_substr($assignedAgent, 0, 1))
        : null;
@endphp

<header {{ $attributes->merge(['class' => 'c360-ops-header']) }}
        data-customer-360-section="operations-header"
        aria-label="Service case overview">
    <div class="c360-ops-header-primary">
        <div class="c360-ops-header-primary-main">
            <span class="c360-ops-header-sc font-monospace">{{ $incident->display_reference }}</span>
            @if($showStatusChip)
                <x-c360.chip :value="$statusLabel" :variant="$statusVariant" class="c360-chip--status" />
            @endif
            @if($incident->high_priority)
                <x-c360.chip value="High" variant="danger" icon="bi-flag-fill" />
            @endif
            @if(is_array($overdueChip))
                <x-c360.chip :value="$overdueChip['label']" :variant="$overdueChip['variant']" />
            @endif
            @if(is_array($healthStatus))
                <x-c360.chip :value="$healthStatus['label']" :variant="$healthStatus['status']" class="c360-chip--health" />
            @endif
        </div>
        <x-c360.quick-action-toolbar
            :incident="$incident"
            :overflowMenuGroups="$overflowMenuGroups ?? []"
            :emailUnreadCount="$emailUnreadCount ?? 0"
        />
    </div>

    <div class="c360-ops-header-meta" role="list" aria-label="Case identifiers">
        @if(filled($product))
            <span class="c360-ops-header-meta-item" role="listitem">
                <span class="c360-ops-header-meta-label">Product</span>
                <span class="c360-ops-header-meta-value" title="{{ $product }}">{{ $product }}</span>
            </span>
        @endif
        @if($order !== null && filled($order->order_id ?? null))
            <span class="c360-ops-header-meta-item" role="listitem">
                <span class="c360-ops-header-meta-label">Order</span>
                <span class="c360-ops-header-meta-value" title="{{ $order->order_id }}">
                    <x-order-identifier
                        :order="$order"
                        :incident="$incident"
                        :href="route('orders.show', $order)"
                        class="font-monospace"
                    />
                </span>
            </span>
        @endif
        @if(filled($serial))
            <span class="c360-ops-header-meta-item" role="listitem">
                <span class="c360-ops-header-meta-label">Serial</span>
                <span class="c360-ops-header-meta-value font-monospace" title="{{ $serial }}">{{ $serial }}</span>
            </span>
        @endif
        @if(filled($servicePlan))
            <span class="c360-ops-header-meta-item" role="listitem">
                <span class="c360-ops-header-meta-label">Service Plan</span>
                <span class="c360-ops-header-meta-value" title="{{ $servicePlan }}">{{ $servicePlan }}</span>
            </span>
        @endif
        @if(filled($customerName))
            <span class="c360-ops-header-meta-item c360-ops-header-meta-item--name" role="listitem">
                <span class="c360-ops-header-meta-label">Customer</span>
                <span class="c360-ops-header-meta-value" title="{{ $customerName }}">{{ $customerName }}</span>
            </span>
        @endif
        <span class="c360-ops-header-meta-item c360-ops-header-meta-item--agent" role="listitem">
            <span class="c360-ops-header-meta-label">Agent</span>
            <span class="c360-ops-header-agent">
                <span @class([
                    'c360-ops-agent-avatar',
                    'c360-ops-agent-avatar--fallback' => $agentInitial === null,
                ]) data-c360-agent-avatar>
                    <img class="c360-ops-agent-avatar-image" alt="" hidden>
                    @if($agentInitial !== null)
                        <span class="c360-ops-agent-avatar-initials" aria-hidden="true">{{ $agentInitial }}</span>
                    @else
                        <i class="bi bi-person c360-ops-agent-avatar-fallback-icon" aria-hidden="true"></i>
                    @endif
                </span>
                <span class="c360-ops-header-meta-value">{{ $assignedAgent ?? 'Unassigned' }}</span>
            </span>
        </span>
    </div>
</header>
