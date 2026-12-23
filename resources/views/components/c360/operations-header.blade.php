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
    'whatsappUnrepliedCount' => 0,
    'emailUnrepliedCount' => 0,
    'totalOrdersCount' => 0,
    'customerOrders' => [],
    'customerOrdersOverflow' => 0,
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

    $waUnrepliedCount = max(0, (int) $whatsappUnrepliedCount);
    $emailUnrepliedCount = max(0, (int) $emailUnrepliedCount);
    $totalOrdersCount = max(0, (int) $totalOrdersCount);
    $customerOrders = is_array($customerOrders ?? null) ? array_values($customerOrders) : [];
    $customerOrdersOverflow = max(0, (int) ($customerOrdersOverflow ?? 0));
    $formatSupCount = static fn (int $count): string => $count > 99 ? '99+' : (string) $count;

    $attentionLabel = match (true) {
        is_array($overdueChip) && filled($overdueChip['label'] ?? null) => (string) $overdueChip['label'],
        $healthStatus === 'Critical' => 'Critical',
        $healthStatus === 'Needs Attention' => 'Needs Attention',
        $healthStatus === 'Healthy' => 'Healthy',
        default => null,
    };
    $attentionIsCritical = is_array($overdueChip) && filled($overdueChip['label'] ?? null)
        || $healthStatus === 'Critical'
        || $highUrgency;
    $attentionIcon = match (true) {
        $attentionIsCritical => 'bi-exclamation-triangle-fill',
        $healthStatus === 'Needs Attention' => 'bi-exclamation-circle-fill',
        $healthStatus === 'Healthy' => 'bi-check-circle-fill',
        default => null,
    };
    $attentionTone = match (true) {
        $attentionIsCritical => 'critical',
        $healthStatus === 'Needs Attention' => 'attention',
        $healthStatus === 'Healthy' => 'healthy',
        default => null,
    };

    if ($caseIsClosed) {
        $attentionLabel = null;
        $attentionIcon = null;
        $attentionTone = null;
    }

    $whatsappTooltip = $waUnrepliedCount > 0
        ? 'WhatsApp ('.$waUnrepliedCount.' unreplied)'
        : 'WhatsApp';
    $emailTooltip = $emailUnrepliedCount > 0
        ? 'Email ('.$emailUnrepliedCount.' unreplied)'
        : 'Email';
    $ordersTooltip = 'Total Orders ('.$totalOrdersCount.')';
    $showOrdersShortcut = $totalOrdersCount >= 2;
    $showHighPriorityFlag = (bool) $incident->high_priority
        && (! $caseIsClosed || $waUnrepliedCount > 0 || $emailUnrepliedCount > 0);

    $serial = $device['serial_number'] ?? ($order?->serial_number);
    $orderId = ($order !== null && $order->isInquiryOrder())
        ? null
        : $order?->order_id;

    $directWhatsappInboxUrl = filled($whatsappCloudInboxUrl)
        ? $whatsappCloudInboxUrl
        : ((bool) config('whatsapp_cloud.enabled') ? ($whatsappChannel['whatsapp_inbox_url'] ?? null) : null);
    if ($phone !== '' && ! filled($directWhatsappInboxUrl) && (bool) config('whatsapp_cloud.enabled')) {
        $directWhatsappInboxUrl = app(\App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher::class)->inboxUrlForPhone($phone);
    }

    $headerPrimaryLabel = filled($orderId)
        ? $orderId
        : '#'.$incident->display_reference;
@endphp

<header {{ $attributes->merge(['class' => 'c360-stitch-header']) }}
        data-customer-360-section="operations-header"
        data-c360-stitch-header
        aria-label="Service case overview">
    <div class="c360-stitch-header-row">
        <span class="c360-ops-header-sc font-monospace">{{ $headerPrimaryLabel }}</span>
        @if(is_array($statusAction))
            <button type="button"
                    @class(['c360-stitch-status-control', 'c360-stitch-status-control--closed' => $caseIsClosed, 'c360-stitch-status-control--icon-only'])
                    data-c360-stitch-status-control
                    data-workspace-trigger="{{ $statusAction['trigger'] }}"
                    data-workspace-incident-id="{{ $incident->id }}"
                    data-workspace-context="customer"
                    data-workspace-action-type="{{ $statusAction['workspaceActionType'] }}"
                    title="Status: {{ $statusControlLabel }}"
                    aria-label="{{ $statusAction['label'] }}">
                <span class="c360-stitch-status-switch" aria-hidden="true"></span>
            </button>
        @else
            <span @class(['c360-stitch-status-control', 'c360-stitch-status-control--closed' => $caseIsClosed, 'c360-stitch-status-control--icon-only'])
                  data-c360-stitch-status-control
                  title="Status: {{ $statusControlLabel }}"
                  aria-label="Status: {{ $statusControlLabel }}">
                <span class="c360-stitch-status-switch" aria-hidden="true"></span>
            </span>
        @endif
        @if(filled($attentionLabel) && filled($attentionIcon))
            <span class="c360-stitch-attention-icon c360-stitch-attention-icon--{{ $attentionTone }}"
                  title="{{ $attentionLabel }}"
                  aria-label="{{ $attentionLabel }}">
                <i class="bi {{ $attentionIcon }}" aria-hidden="true"></i>
            </span>
        @endif
        @if($showHighPriorityFlag)
            <span class="c360-stitch-priority-flag"
                  title="Priority: High"
                  aria-label="Priority: High">
                <i class="bi bi-flag-fill" aria-hidden="true"></i>
            </span>
        @endif
        <span class="c360-header-divider" aria-hidden="true"></span>
        <div class="c360-header-shortcuts" role="group" aria-label="Customer shortcuts">
            @if(filled($directWhatsappInboxUrl))
                <a href="{{ $directWhatsappInboxUrl }}"
                   class="c360-header-shortcut c360-header-shortcut--whatsapp"
                   target="_blank"
                   rel="noopener"
                   title="{{ $whatsappTooltip }}"
                   aria-label="{{ $whatsappTooltip }}">
                    <i class="bi bi-whatsapp" aria-hidden="true"></i>
                    @if($waUnrepliedCount > 0)
                        <span class="c360-icon-sup-badge">{{ $formatSupCount($waUnrepliedCount) }}</span>
                    @endif
                </a>
            @elseif($phone !== '' && ! (bool) config('whatsapp_cloud.enabled'))
                <button type="button"
                        class="c360-header-shortcut c360-header-shortcut--whatsapp"
                        data-c360-whatsapp-open
                        data-c360-whatsapp-customer="{{ $whatsappChannel['customer_label'] ?? '' }}"
                        data-c360-whatsapp-owner="{{ $whatsappChannel['owner_label'] ?? '' }}"
                        data-c360-whatsapp-last-in="{{ $whatsappChannel['last_inbound_label'] ?? '—' }}"
                        data-c360-whatsapp-last-out="{{ $whatsappChannel['last_outbound_label'] ?? '—' }}"
                        data-c360-whatsapp-wa-url="{{ $whatsappChannel['wa_me_url'] ?? '' }}"
                        data-c360-whatsapp-inbox-url="{{ $whatsappChannel['whatsapp_inbox_url'] ?? '' }}"
                        data-c360-whatsapp-interakt-url="{{ $whatsappChannel['interakt_url'] ?? '' }}"
                        title="{{ $whatsappTooltip }}"
                        aria-label="{{ $whatsappTooltip }}">
                    <i class="bi bi-whatsapp" aria-hidden="true"></i>
                    @if($waUnrepliedCount > 0)
                        <span class="c360-icon-sup-badge">{{ $formatSupCount($waUnrepliedCount) }}</span>
                    @endif
                </button>
            @else
                <span class="c360-header-shortcut c360-header-shortcut--whatsapp c360-header-shortcut--disabled"
                      title="{{ $whatsappTooltip }}"
                      aria-label="{{ $whatsappTooltip }}">
                    <i class="bi bi-whatsapp" aria-hidden="true"></i>
                </span>
            @endif
            @if($email !== '')
                <button type="button"
                        class="c360-header-shortcut c360-header-shortcut--email"
                        data-c360-email-open
                        data-c360-email-incident-id="{{ $incident->id }}"
                        data-c360-email-thread-url="{{ $emailChannel['thread_url'] ?? '' }}"
                        data-c360-email-read-url="{{ $emailChannel['read_url'] ?? '' }}"
                        data-c360-email-customer="{{ $customerName }}"
                        data-c360-email-order-id="{{ $orderId }}"
                        data-c360-email-case="{{ $incident->display_reference }}"
                        data-c360-email-serial="{{ $serial }}"
                        data-c360-email-address="{{ $email }}"
                        title="{{ $emailTooltip }}"
                        aria-label="{{ $emailTooltip }}">
                    <i class="bi bi-envelope" aria-hidden="true"></i>
                    @if($emailUnrepliedCount > 0)
                        <span class="c360-icon-sup-badge">{{ $formatSupCount($emailUnrepliedCount) }}</span>
                    @endif
                </button>
            @else
                <span class="c360-header-shortcut c360-header-shortcut--email c360-header-shortcut--disabled"
                      title="{{ $emailTooltip }}"
                      aria-label="{{ $emailTooltip }}">
                    <i class="bi bi-envelope" aria-hidden="true"></i>
                </span>
            @endif
            @if($showOrdersShortcut)
                <div class="c360-orders-popover-wrap" data-c360-orders-popover-wrap>
                    <button type="button"
                            class="c360-header-shortcut c360-header-shortcut--orders"
                            data-c360-orders-toggle
                            aria-haspopup="menu"
                            aria-expanded="false"
                            aria-controls="c360-orders-popover-{{ $incident->id }}"
                            title="{{ $ordersTooltip }}"
                            aria-label="{{ $ordersTooltip }}">
                        <i class="bi bi-bag-check" aria-hidden="true"></i>
                        <span class="c360-icon-sup-badge c360-icon-sup-badge--info">{{ $formatSupCount($totalOrdersCount) }}</span>
                    </button>
                    <div class="c360-orders-popover"
                         id="c360-orders-popover-{{ $incident->id }}"
                         role="menu"
                         aria-label="Customer orders">
                        <div class="c360-orders-popover-list">
                            @forelse($customerOrders as $customerOrder)
                                @php
                                    $orderCode = (string) ($customerOrder['order_id'] ?? '');
                                    $caseRef = filled($customerOrder['case_ref'] ?? null) ? (string) $customerOrder['case_ref'] : null;
                                    $switchIncidentId = $customerOrder['incident_id'] ?? null;
                                    $isCurrentOrder = (bool) ($customerOrder['is_current'] ?? false);
                                    $productLabel = (string) ($customerOrder['product_label'] ?? '');
                                    $orderDateLabel = (string) ($customerOrder['order_date_label'] ?? '');
                                    $statusLabel = (string) ($customerOrder['status_label'] ?? '');
                                @endphp
                                @if($isCurrentOrder)
                                    <div class="c360-orders-popover-item is-current" role="menuitem" aria-current="true" aria-disabled="true">
                                        @include('components.c360.partials.orders-popover-row', [
                                            'orderCode' => $orderCode,
                                            'caseRef' => $caseRef,
                                            'productLabel' => $productLabel,
                                            'orderDateLabel' => $orderDateLabel,
                                            'statusLabel' => $statusLabel,
                                            'isCurrentOrder' => true,
                                            'showNoCase' => false,
                                        ])
                                    </div>
                                @elseif(filled($switchIncidentId))
                                    <button type="button"
                                            class="c360-orders-popover-item c360-orders-popover-switch"
                                            role="menuitem"
                                            data-c360-switch-incident
                                            data-incident-id="{{ $switchIncidentId }}"
                                            data-reference-label="{{ $caseRef ?: $orderCode }}">
                                        @include('components.c360.partials.orders-popover-row', [
                                            'orderCode' => $orderCode,
                                            'caseRef' => $caseRef,
                                            'productLabel' => $productLabel,
                                            'orderDateLabel' => $orderDateLabel,
                                            'statusLabel' => $statusLabel,
                                            'isCurrentOrder' => false,
                                            'showNoCase' => false,
                                        ])
                                    </button>
                                @else
                                    <a class="c360-orders-popover-item"
                                       role="menuitem"
                                       href="{{ route('orders.index', ['order_id' => $orderCode]) }}"
                                       target="_blank"
                                       rel="noopener">
                                        @include('components.c360.partials.orders-popover-row', [
                                            'orderCode' => $orderCode,
                                            'caseRef' => $caseRef,
                                            'productLabel' => $productLabel,
                                            'orderDateLabel' => $orderDateLabel,
                                            'statusLabel' => $statusLabel,
                                            'isCurrentOrder' => false,
                                            'showNoCase' => true,
                                        ])
                                    </a>
                                @endif
                            @empty
                                <p class="c360-orders-popover-empty">No orders to show</p>
                            @endforelse
                        </div>
                        @if($customerOrdersOverflow > 0)
                            <p class="c360-orders-popover-more">+{{ $customerOrdersOverflow }} more</p>
                        @endif
                        <button type="button"
                                class="c360-orders-popover-timeline"
                                role="menuitem"
                                data-c360-snapshot-action="open-timeline"
                                data-timeline-filter="all">
                            Open Full Timeline →
                        </button>
                    </div>
                </div>
            @endif
        </div>
        <div class="c360-stitch-header-row-end">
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