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
    $activeCaseLabel = $openCases === 1 ? '1 Active Case' : $openCases.' Active Cases';
@endphp

<header {{ $attributes->merge(['class' => 'c360-ops-header c360-ops-header--v2']) }}
        data-customer-360-section="operations-header"
        aria-label="Service case overview">
    <div class="c360-ops-header-row c360-ops-header-primary">
        <div class="c360-ops-header-primary-main">
            @if(filled($customerName))
                <span class="c360-ops-header-name" title="{{ $customerName }}">{{ $customerName }}</span>
            @endif
            <span class="c360-ops-header-sc font-monospace">#{{ $incident->display_reference }}</span>
            @if(filled($statusPill))
                <span class="c360-v2-status-pill">{{ $statusPill }}</span>
            @endif
            @if($incident->high_priority)
                <x-c360.chip value="High" variant="danger" icon="bi-flag-fill" />
            @endif
        </div>
        <div class="c360-ops-header-row-actions">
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
    </div>

    <div class="c360-ops-header-row c360-ops-header-contact" role="list" aria-label="Contact shortcuts">
        <span class="c360-ops-header-contact-item" role="listitem">
            @if($phone !== '')
                <x-customer-360-inline-copy :value="$phone" label="Customer Phone" copy-key="phone" />
            @else
                <span class="text-muted small">No phone</span>
            @endif
        </span>
        <span class="c360-ops-header-contact-item" role="listitem">
            @if($email !== '')
                <x-customer-360-inline-copy :value="$email" label="Customer Email" copy-key="email" />
            @else
                <span class="text-muted small">No email</span>
            @endif
        </span>
        <span class="c360-ops-header-contact-item" role="listitem">
            <button type="button"
                    class="btn btn-link btn-sm p-0 c360-v2-active-cases"
                    data-c360-snapshot-action="open-timeline"
                    data-timeline-filter="support">
                {{ $activeCaseLabel }} →
            </button>
        </span>
    </div>

    <div class="c360-ops-header-row c360-ops-header-tabs">
        <nav class="customer-360-tabs" aria-label="Customer 360 sections">
            <ul class="nav nav-pills customer-360-tab-list c360-v2-tabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link active" role="tab" aria-selected="true" aria-controls="customer-360-tab-overview" data-customer-360-tab="overview">Overview</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link" role="tab" aria-selected="false" aria-controls="customer-360-tab-timeline" data-customer-360-tab="timeline">Timeline</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button"
                            @class(['nav-link', 'disabled' => $walletTabDisabled])
                            role="tab"
                            aria-selected="false"
                            aria-controls="customer-360-tab-wallet-ledger"
                            data-customer-360-tab="wallet-ledger"
                            @if($walletTabDisabled) disabled aria-disabled="true" title="Wallet ledger is not available for your role." @endif>
                        Wallet
                    </button>
                </li>
            </ul>
        </nav>
        <div class="c360-v2-header-comms">
            <button type="button"
                    class="c360-v2-icon-btn"
                    data-c360-whatsapp-open
                    data-c360-whatsapp-customer="{{ $whatsappChannel['customer_label'] ?? '' }}"
                    data-c360-whatsapp-owner="{{ $whatsappChannel['owner_label'] ?? '' }}"
                    data-c360-whatsapp-last-in="{{ $whatsappChannel['last_inbound_label'] ?? '—' }}"
                    data-c360-whatsapp-last-out="{{ $whatsappChannel['last_outbound_label'] ?? '—' }}"
                    data-c360-whatsapp-wa-url="{{ $whatsappChannel['wa_me_url'] ?? '' }}"
                    data-c360-whatsapp-interakt-url="{{ $whatsappChannel['interakt_url'] ?? '' }}"
                    aria-label="WhatsApp">
                <i class="bi bi-whatsapp" aria-hidden="true"></i>
            </button>
            <button type="button"
                    class="c360-v2-icon-btn"
                    data-c360-email-open
                    data-c360-email-incident-id="{{ $incident->id }}"
                    data-c360-email-thread-url="{{ $emailChannel['thread_url'] ?? '' }}"
                    data-c360-email-read-url="{{ $emailChannel['read_url'] ?? '' }}"
                    aria-label="Email">
                <i class="bi bi-envelope" aria-hidden="true"></i>
            </button>
            <span class="c360-ops-header-meta-item c360-ops-header-meta-item--agent" role="status">
                <span class="c360-ops-header-meta-label">Agent</span>
                <span class="c360-ops-header-meta-value">{{ $assignedAgent ?? 'Unassigned' }}</span>
            </span>
        </div>
    </div>
</header>
