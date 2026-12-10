@props([
    'incident',
    'order',
    'device' => [],
    'healthCard' => [],
    'summary' => [],
    'isWaitingForCustomer' => false,
    'waitingStateCard' => null,
    'isHardwareOrder' => false,
    'isProductOrder' => false,
    'overflowMenuGroups' => [],
    'emailUnreadCount' => 0,
    'communicationSection' => [],
    'canViewWalletLedger' => false,
    'walletTabDisabled' => true,
    'whatsappCloudInboxUrl' => null,
])

@php
    use App\Enums\IncidentStatus;
    use App\Support\Customer360\Customer360AgentLanguagePresenter;
    use App\Support\Customer360\Customer360AgentNamePresenter;
    use App\Support\Customer360\ScheduledSupportAppointmentContext;

    $isHardwareOrder = (bool) $isHardwareOrder;
    $isProductOrder = (bool) $isProductOrder;
    $openCases = (int) ($summary['open_cases'] ?? $healthCard['active_service_cases'] ?? 0);
    $repeatContact = is_array($healthCard['repeat_contact'] ?? null) ? $healthCard['repeat_contact'] : [];
    $highUrgency = (bool) ($repeatContact['high_urgency'] ?? false);
    $contactsToday = (int) ($repeatContact['total_today'] ?? 0);

    $healthStatus = match (true) {
        $highUrgency => 'Critical',
        $contactsToday > 0 => 'Needs Attention',
        ! $isHardwareOrder && $openCases > 0 => 'Needs Attention',
        $isHardwareOrder => null,
        default => 'Healthy',
    };

    $statusLabel = ($isWaitingForCustomer || is_array($waitingStateCard))
        ? 'Waiting customer'
        : $incident->status->label();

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

    $statusDetail = is_array($overdueChip) ? ($overdueChip['label'] ?? null) : $healthStatus;
    $statusPill = $showStatusChip
        ? trim($statusLabel.(filled($statusDetail) ? ' · '.$statusDetail : ''))
        : (filled($statusDetail) ? $statusDetail : null);

    $customerName = filled($healthCard['name'] ?? null)
        ? $healthCard['name']
        : ($order->customer_name ?? null);
    $assignedAgent = Customer360AgentNamePresenter::displayFirstName(
        $incident->assignee?->name,
        $incident->assignee?->first_name,
    );
    $phone = trim((string) ($healthCard['phone'] ?? $order?->customer_phone ?? ''));
    $email = trim((string) ($healthCard['email'] ?? $order?->customer_email ?? ''));
    $channels = is_array($communicationSection['channels'] ?? null) ? $communicationSection['channels'] : [];
    $emailChannel = collect($channels)->firstWhere('key', 'email') ?? [];
    $whatsappChannel = collect($channels)->firstWhere('key', 'whatsapp') ?? [];
    $openCasesRaw = $summary['open_cases'] ?? ($healthCard['active_service_cases'] ?? null);
    $openCases = is_numeric($openCasesRaw) ? (int) $openCasesRaw : null;
    $showActiveCases = $openCases !== null && $openCases >= 2;
    $activeCaseLabel = $showActiveCases ? $openCases.' Active Cases' : null;
    $statusAction = null;
    foreach ($overflowMenuGroups as $group) {
        foreach ($group['items'] ?? [] as $item) {
            $actionType = $item['workspaceActionType'] ?? null;
            if (in_array($actionType, ['close', 'reopen'], true)) {
                $statusAction = $item;
                break 2;
            }
        }
    }
    $caseIsClosed = in_array($incident->status, [IncidentStatus::Resolved, IncidentStatus::Closed], true);
    $statusControlLabel = $caseIsClosed ? 'Closed' : 'Open';
@endphp

<header {{ $attributes->merge(['class' => 'c360-stitch-header']) }}
        data-customer-360-section="operations-header"
        data-c360-stitch-header
        aria-label="Service case overview">
    <div class="c360-stitch-header-row">
        <span class="c360-ops-header-sc font-monospace">#{{ $incident->display_reference }}</span>
        @if(is_array($statusAction))
            <button type="button"
                    @class(['c360-stitch-status-control', 'c360-stitch-status-control--closed' => $caseIsClosed])
                    data-c360-stitch-status-control
                    data-workspace-trigger="{{ $statusAction['trigger'] }}"
                    data-workspace-incident-id="{{ $incident->id }}"
                    data-workspace-context="customer"
                    data-workspace-action-type="{{ $statusAction['workspaceActionType'] }}"
                    aria-label="{{ $statusAction['label'] }}">
                {{ $statusControlLabel }}
                <span class="c360-stitch-status-switch" aria-hidden="true"></span>
            </button>
        @else
            <span @class(['c360-stitch-status-control', 'c360-stitch-status-control--closed' => $caseIsClosed]) data-c360-stitch-status-control>
                {{ $statusControlLabel }}
                <span class="c360-stitch-status-switch" aria-hidden="true"></span>
            </span>
        @endif
        @if(is_array($overdueChip) && filled($overdueChip['label'] ?? null))
            <span class="c360-v2-status-pill c360-stitch-attention">{{ $overdueChip['label'] }}</span>
        @elseif(filled($healthStatus))
            <span class="c360-v2-status-pill c360-stitch-attention">{{ $healthStatus }}</span>
        @endif
        @if($incident->high_priority)
            <x-c360.chip value="High" variant="danger" icon="bi-flag-fill" />
        @endif
        <x-c360.quick-action-toolbar
            :incident="$incident"
            :overflowMenuGroups="$overflowMenuGroups ?? []"
            :emailUnreadCount="$emailUnreadCount ?? 0"
        />
        <button type="button"
                class="c360-v2-close"
                data-customer-360-close
                data-c360-v2-close
                aria-label="Close Customer 360 drawer">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
    </div>
    <div class="c360-stitch-name-row">
        @if(filled($customerName))
            <span class="c360-ops-header-name" title="{{ $customerName }}">{{ $customerName }}</span>
        @endif
        @if($showActiveCases)
            <button type="button"
                    class="btn btn-link btn-sm p-0 c360-stitch-active-cases"
                    data-c360-snapshot-action="open-timeline"
                    data-timeline-filter="support">
                {{ $activeCaseLabel }} →
            </button>
        @endif
    </div>
    <div class="c360-stitch-contact-row" aria-label="Customer identity">
        <span class="c360-stitch-contact-cluster">
            @if(filled($whatsappCloudInboxUrl))
                <a href="{{ $whatsappCloudInboxUrl }}"
                   class="badge rounded-pill text-bg-success text-decoration-none"
                   target="_blank"
                   rel="noopener">
                    <i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp Chat
                </a>
            @endif
            @if($phone !== '')
                <x-customer-360-inline-copy :value="$phone" label="Customer Phone" copy-key="phone" />
            @else
                <span class="c360-stitch-muted">No phone</span>
            @endif
            @if($email !== '')
                <x-customer-360-inline-copy :value="$email" label="Customer Email" copy-key="email" />
            @else
                <span class="c360-stitch-muted">No email</span>
            @endif
        </span>
        <span class="c360-stitch-owner c360-ops-header-meta-item c360-ops-header-meta-item--agent">
            <i class="bi bi-person" aria-hidden="true"></i>
            <span class="c360-ops-header-meta-value">{{ $assignedAgent ?? 'Unassigned' }}</span>
        </span>
    </div>
</header>
