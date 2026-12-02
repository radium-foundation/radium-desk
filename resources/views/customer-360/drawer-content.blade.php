@php
    $phone = trim((string) ($customer['mobile'] ?? $healthCard['phone'] ?? ''));
    $email = trim((string) ($customer['email'] ?? $healthCard['email'] ?? ''));
    $serial = $device['serial_number'] ?? ($order?->serial_number);
    $customerName = filled($healthCard['name'] ?? null)
        ? $healthCard['name']
        : ($order?->customer_name);
    $referenceNumber = $order?->transaction_id ?? $incident->display_reference;
    $orderId = ($order !== null && $order->isInquiryOrder())
        ? null
        : $order?->order_id;

    $isProductOrder = (bool) ($isProductOrder ?? ($order?->isProductOrder() ?? false));
    $isHardwareOrder = (bool) ($isHardwareOrder ?? $isProductOrder);
    $activeServicesList = $activeServices ?? [];
    $showActiveServices = ! $isProductOrder
        && $activeServicesList !== []
        && ! collect($activeServicesList)->every(
            static fn (array $service): bool => ($service['status'] ?? '') === 'Not Available',
        );

    $searchPaletteActions = array_values($paletteActions ?? []);

    $searchIndex = [
        'incidentId' => $incident->id,
        'sc' => $incident->display_reference,
        'reference' => $referenceNumber,
        'orderId' => $orderId,
        'phone' => $phone !== '' ? $phone : null,
        'email' => $email !== '' ? $email : null,
        'serial' => filled($serial) ? $serial : null,
        'customerName' => filled($customerName) ? $customerName : null,
        'historicalInvoice' => is_array($historicalInvoice ?? null) ? ($historicalInvoice['invoice_number'] ?? null) : null,
        'statutoryInvoices' => array_values(array_filter(array_map(
            static fn (mixed $invoice): ?string => is_array($invoice) ? ($invoice['invoice_number'] ?? null) : null,
            is_array($statutoryInvoices ?? null) ? $statutoryInvoices : [],
        ))),
        'actions' => $searchPaletteActions,
    ];

    $canViewWalletLedger = ! empty($canViewWalletLedger);
    $walletTabDisabled = ! $canViewWalletLedger;
@endphp

<div class="customer-360-drawer-content c360-cockpit"
     data-customer-360-content
     data-c360-search-index="{{ json_encode($searchIndex, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
    @if(($conversationWorkspace['active'] ?? false))
        @include('customer-360.partials.conversation-workspace', [
            'conversationWorkspace' => $conversationWorkspace,
        ])
    @else
        <x-c360.operations-header
            :incident="$incident"
            :order="$order"
            :device="$device"
            :healthCard="$healthCard"
            :summary="$summary ?? []"
            :isWaitingForCustomer="$isWaitingForCustomer ?? false"
            :waitingStateCard="$waitingStateCard ?? null"
            :isHardwareOrder="$isHardwareOrder"
            :overflowMenuGroups="$overflowMenuGroups ?? []"
            :emailUnreadCount="$emailUnreadCount ?? 0"
        />

        <x-c360.commercial-state
            :commercial-state="$commercialState ?? null"
            :incident="$incident"
        />
    @endif

    <nav class="customer-360-tabs" aria-label="Customer 360 sections">
        <ul class="nav nav-pills customer-360-tab-list" role="tablist">
            <li class="nav-item" role="presentation">
                <button type="button"
                        class="nav-link active"
                        role="tab"
                        aria-selected="true"
                        aria-controls="customer-360-tab-overview"
                        data-customer-360-tab="overview">
                    <i class="bi bi-grid" aria-hidden="true"></i>
                    <span>Overview</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button type="button"
                        class="nav-link"
                        role="tab"
                        aria-selected="false"
                        aria-controls="customer-360-tab-timeline"
                        data-customer-360-tab="timeline">
                    <i class="bi bi-clock-history" aria-hidden="true"></i>
                    <span>Timeline</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button type="button"
                        @class([
                            'nav-link',
                            'disabled' => $walletTabDisabled,
                        ])
                        role="tab"
                        aria-selected="false"
                        aria-controls="customer-360-tab-wallet-ledger"
                        data-customer-360-tab="wallet-ledger"
                        @if($walletTabDisabled)
                            disabled
                            aria-disabled="true"
                            title="Wallet ledger is not available for your role."
                        @endif>
                    <i class="bi bi-wallet2" aria-hidden="true"></i>
                    <span>Wallet</span>
                </button>
            </li>
        </ul>
    </nav>

    <div id="customer-360-tab-overview"
         class="customer-360-tab-pane"
         role="tabpanel"
         data-customer-360-tab-pane="overview">
        @if($isProductOrder)
            @include('customer-360.partials.hardware-fulfilment', [
                'hardwareFulfilment' => $hardwareFulfilment ?? null,
            ])
        @endif
        @unless($isHardwareOrder)
            @include('customer-360.partials.health-card', [
                'healthCard' => $healthCard,
                'activeServices' => $activeServicesList,
                'summary' => $summary ?? [],
            ])
        @endunless
        @include('customer-360.partials.historical-invoice', [
            'historicalInvoice' => $historicalInvoice ?? null,
        ])
        @include('customer-360.partials.statutory-invoice')
        @include('customer-360.partials.waiting-state-card', ['waitingStateCard' => $waitingStateCard ?? null])
        @if(($supportAppointments ?? collect())->isNotEmpty())
            @include('customer-360.partials.support-appointments', [
                'supportAppointments' => $supportAppointments,
                'incident' => $incident,
                'profilePhone' => $healthCard['phone'] ?? null,
            ])
        @endif
        @unless($isProductOrder)
            @include('customer-360.partials.device-section', [
                'device' => $device,
                'order' => $order,
                'sync_history' => $sync_history ?? [],
                'activeServices' => $activeServicesList,
            ])
        @endunless
        @if(! $isProductOrder)
            @include('customer-360.partials.hardware-fulfilment', [
                'hardwareFulfilment' => $hardwareFulfilment ?? null,
            ])
        @endif
        @if($showActiveServices)
            @include('customer-360.partials.active-services', ['activeServices' => $activeServicesList])
        @endif
    </div>

    <div id="customer-360-tab-timeline"
         class="customer-360-tab-pane d-none"
         role="tabpanel"
         data-customer-360-tab-pane="timeline">
        @include('customer-360.partials.timeline-tab-placeholder', [
            'timelineTabUrl' => $timelineTabUrl ?? null,
        ])
    </div>

    <div id="customer-360-tab-wallet-ledger"
         class="customer-360-tab-pane d-none"
         role="tabpanel"
         data-customer-360-tab-pane="wallet-ledger">
        @if($canViewWalletLedger)
            @include('customer-360.partials.wallet-tab-placeholder', [
                'walletTabUrl' => $walletTabUrl ?? null,
            ])
        @else
            <p class="text-muted small mb-0" role="status">Wallet ledger is not available for your role.</p>
        @endif
    </div>
</div>

<dialog class="c360-hardware-tracking-email-confirm"
        data-c360-hardware-tracking-email-confirm
        aria-labelledby="c360-hardware-tracking-email-confirm-title">
    <form method="dialog" class="c360-hardware-tracking-email-confirm__form">
        <h2 class="h6 mb-2" id="c360-hardware-tracking-email-confirm-title">Email tracking update to customer?</h2>
        <p class="small text-muted mb-3" data-c360-hardware-tracking-email-confirm-detail>
            This will send the live package tracking update to the customer email on file.
        </p>
        <div class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="submit" class="btn btn-sm btn-outline-secondary" value="cancel">Cancel</button>
            <button type="button"
                    class="btn btn-sm btn-primary"
                    data-c360-hardware-tracking-email-confirm-send
                    value="confirm">
                Send email
            </button>
        </div>
    </form>
</dialog>

<dialog class="c360-invoice-email-confirm"
        data-c360-invoice-email-confirm
        aria-labelledby="c360-invoice-email-confirm-title">
    <form method="dialog" class="c360-invoice-email-confirm__form">
        <h2 class="h6 mb-2" id="c360-invoice-email-confirm-title">Email invoice to customer?</h2>
        <p class="small text-muted mb-3" data-c360-invoice-email-confirm-detail>
            This will send the statutory invoice PDF to the customer email on file.
        </p>
        <div class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="submit" class="btn btn-sm btn-outline-secondary" value="cancel">Cancel</button>
            <button type="button"
                    class="btn btn-sm btn-primary"
                    data-c360-invoice-email-confirm-send
                    value="confirm">
                Send email
            </button>
        </div>
    </form>
</dialog>

<dialog class="c360-hardware-tracking-email-confirm"
        data-c360-hardware-tracking-whatsapp-confirm
        aria-labelledby="c360-hardware-tracking-whatsapp-confirm-title">
    <form method="dialog" class="c360-hardware-tracking-email-confirm__form">
        <h2 class="h6 mb-2" id="c360-hardware-tracking-whatsapp-confirm-title">Send tracking update on WhatsApp?</h2>
        <p class="small text-muted mb-3" data-c360-hardware-tracking-whatsapp-confirm-detail>
            This will send the live package tracking update to the customer WhatsApp number on file.
        </p>
        <div class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="submit" class="btn btn-sm btn-outline-secondary" value="cancel">Cancel</button>
            <button type="button"
                    class="btn btn-sm btn-primary"
                    data-c360-hardware-tracking-whatsapp-confirm-send
                    value="confirm">
                Send WhatsApp
            </button>
        </div>
    </form>
</dialog>

<dialog class="c360-invoice-email-confirm"
        data-c360-invoice-whatsapp-confirm
        aria-labelledby="c360-invoice-whatsapp-confirm-title">
    <form method="dialog" class="c360-invoice-email-confirm__form">
        <h2 class="h6 mb-2" id="c360-invoice-whatsapp-confirm-title">Send invoice on WhatsApp?</h2>
        <p class="small text-muted mb-3" data-c360-invoice-whatsapp-confirm-detail>
            This will send the statutory invoice PDF to the customer WhatsApp number on file.
        </p>
        <div class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="submit" class="btn btn-sm btn-outline-secondary" value="cancel">Cancel</button>
            <button type="button"
                    class="btn btn-sm btn-primary"
                    data-c360-invoice-whatsapp-confirm-send
                    value="confirm">
                Send WhatsApp
            </button>
        </div>
    </form>
</dialog>

@include('customer-360.partials.incoming-email-modal')
@include('customer-360.partials.service-case-email-modal')
@include('customer-360.partials.whatsapp-channel-panel')