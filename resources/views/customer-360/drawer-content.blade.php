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
            :isProductOrder="$isProductOrder"
            :overflowMenuGroups="$overflowMenuGroups ?? []"
            :emailUnreadCount="$emailUnreadCount ?? 0"
            :whatsappUnrepliedCount="$whatsappUnrepliedCount ?? 0"
            :emailUnrepliedCount="$emailUnrepliedCount ?? 0"
            :totalOrdersCount="$totalOrdersCount ?? 0"
            :customerOrders="$customerOrdersList ?? []"
            :customerOrdersOverflow="$customerOrdersOverflow ?? 0"
            :communicationSection="$communicationSection ?? []"
            :canViewWalletLedger="$canViewWalletLedger"
            :walletTabDisabled="$walletTabDisabled"
            :whatsappCloudInboxUrl="$whatsappCloudInboxUrl ?? null"
        />
    @endif

    @php
        $mintFailed = is_array($statutoryMintOutbox ?? null) && filled($statutoryMintOutbox['failure_reason'] ?? null);
        $showCommercial = is_array($commercialState ?? null) && (bool) ($commercialState['show_banner'] ?? false);
        $showAppointments = ($supportAppointments ?? collect())->isNotEmpty();
        $showAlert = is_array($waitingStateCard ?? null) || $mintFailed || $showCommercial || $showAppointments;
    @endphp

    <div class="c360-stitch-scroll" data-c360-stitch-scroll>
        @if($showAlert)
            <section class="c360-stitch-card" data-c360-stitch-card="issue" data-customer-360-section="reported-issue">
                <h3 class="c360-stitch-card-title">Reported issue</h3>
                @include('customer-360.partials.waiting-state-card', ['waitingStateCard' => $waitingStateCard ?? null])
                @if($mintFailed)
                    <p class="c360-v2-alert-note" role="status">Statutory invoice mint failed. {{ $statutoryMintOutbox['failure_reason'] }}</p>
                @endif
                <x-c360.commercial-state
                    :commercial-state="$commercialState ?? null"
                    :incident="$incident"
                />
                @if($showAppointments)
                    <hr class="c360-stitch-divider">
                    <h4 class="c360-stitch-subtitle">Scheduled support</h4>
                    @foreach($supportAppointments as $appointment)
                        <dl class="c360-stitch-kv">
                            <div><dt>Booked</dt><dd>{{ \App\Support\AppDateFormatter::datetime($appointment->created_at) }}</dd></div>
                            <div><dt>Date</dt><dd>{{ \App\Support\AppDateFormatter::date($appointment->preferred_date) }}</dd></div>
                            <div><dt>Time Slot</dt><dd>{{ $appointment->preferred_time_slot->label() }}</dd></div>
                            @if(filled($appointment->additional_notes))
                                <div><dt>Notes</dt><dd>{{ $appointment->additional_notes }}</dd></div>
                            @endif
                        </dl>
                    @endforeach
                @endif
            </section>
        @endif

        @unless($isProductOrder)
            <section class="c360-stitch-card" data-c360-stitch-card="product">
                <h3 class="c360-stitch-card-title">Product & service</h3>
                @include('customer-360.partials.device-section', [
                    'device' => $device,
                    'order' => $order,
                    'activeServices' => $activeServicesList,
                ])
            </section>
        @endunless

        <section class="c360-stitch-card" data-c360-stitch-card="payment" data-customer-360-section="payment">
            <h3 class="c360-stitch-card-title">Payment & invoice</h3>
            @if($order && filled($referenceNumber))
                <div class="c360-ref-no-row mb-2"
                     data-c360-ref-no-block
                     @if($order->isTransactionLocked())
                         data-c360-ref-no-correct-url="{{ route('orders.transaction.correct', $order) }}"
                     @endif>
                    <div class="d-flex align-items-center flex-wrap gap-1">
                        <span class="c360-snapshot-field-label me-1">Ref. No.</span>
                        <span class="font-monospace" data-c360-ref-no-value>{{ $referenceNumber }}</span>
                        @if($order->isTransactionLocked() && auth()->user()?->can('correctTransaction', $order))
                            <button type="button"
                                    class="c360-device-card-sync-btn"
                                    data-c360-ref-no-edit
                                    title="Correct Ref. No."
                                    aria-label="Correct Ref. No.">
                                <i class="bi bi-pencil" aria-hidden="true"></i>
                            </button>
                        @endif
                        <span class="badge text-bg-secondary d-none c360-ref-no-corrected-badge"
                              data-c360-ref-no-corrected-badge
                              tabindex="0"></span>
                    </div>
                    <div class="d-none mt-2 c360-ref-no-correction-form"
                         data-c360-ref-no-form
                         hidden>
                        <div class="d-flex flex-column gap-2" style="max-width: 20rem;">
                            <label class="form-label small mb-0" for="c360-ref-no-input-{{ $order->id }}">New Ref. No.</label>
                            <input id="c360-ref-no-input-{{ $order->id }}"
                                   type="text"
                                   class="form-control form-control-sm font-monospace"
                                   data-c360-ref-no-input
                                   value="{{ $order->transaction_id }}"
                                   maxlength="120"
                                   autocomplete="off">
                            <input type="text"
                                   class="form-control form-control-sm"
                                   data-c360-ref-no-note
                                   placeholder="Optional note (e.g. Already whitelisted)"
                                   maxlength="500"
                                   autocomplete="off">
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-primary" data-c360-ref-no-save>Save</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-c360-ref-no-cancel>Cancel</button>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
            @include('customer-360.partials.payment-invoice-refund', [
                'healthCard' => $healthCard,
                'incident' => $incident,
            ])
            @include('customer-360.partials.historical-invoice', [
                'historicalInvoice' => $historicalInvoice ?? null,
            ])
            @include('customer-360.partials.statutory-invoice')
            @if($canViewWalletLedger)
                <details class="c360-stitch-details" data-c360-stitch-wallet>
                    <summary class="c360-stitch-wallet-summary" data-c360-stitch-wallet-summary title="Radium Money" aria-label="Radium Money">
                        <x-icons.radium-money class="c360-radium-money-icon" />
                        <span>Radium Money</span>
                    </summary>
                    @include('customer-360.partials.wallet-tab-placeholder', [
                        'walletTabUrl' => $walletTabUrl ?? null,
                    ])
                </details>
            @endif
        </section>

        @include('customer-360.partials.customer-order-history', [
            'customerOrderHistory' => $customerOrderHistory ?? null,
        ])

        @if($isHardwareOrder)
            <section class="c360-stitch-card" data-c360-stitch-card="shipment" data-customer-360-section="shipment">
                <h3 class="c360-stitch-card-title">Shipment details</h3>
                @include('customer-360.partials.hardware-fulfilment', [
                    'hardwareFulfilment' => $hardwareFulfilment ?? null,
                ])
                @if(is_array($shipmentJourney ?? null))
                    @include('customer-360.partials.shipment-journey', [
                        'journey' => $shipmentJourney,
                    ])
                @endif
            </section>
        @endif

        <section class="c360-stitch-card" data-c360-stitch-card="conversations" data-customer-360-section="conversations">
            <h3 class="c360-stitch-card-title">Recent conversations</h3>
            @include('customer-360.partials.conversation-feed', [
                'conversationFeed' => $conversationFeed ?? ['entries' => [], 'preview_limit' => 4],
                'healthCard' => $healthCard,
            ])
            @php
                $stitchChannels = is_array($communicationSection['channels'] ?? null) ? $communicationSection['channels'] : [];
                $stitchEmail = collect($stitchChannels)->firstWhere('key', 'email') ?? [];
                $stitchWhatsapp = collect($stitchChannels)->firstWhere('key', 'whatsapp') ?? [];
            @endphp
            @php
                $stitchWaInboxUrl = $stitchWhatsapp['whatsapp_inbox_url'] ?? '';
                $stitchWaDirectInbox = config('whatsapp_cloud.enabled') && filled($stitchWaInboxUrl);
            @endphp
            <div class="c360-stitch-actions">
                @if($stitchWaDirectInbox)
                    <a href="{{ $stitchWaInboxUrl }}"
                       class="c360-v2-icon-btn"
                       title="WhatsApp"
                       aria-label="WhatsApp">
                        <i class="bi bi-whatsapp" aria-hidden="true"></i>
                    </a>
                @else
                    <button type="button"
                            class="c360-v2-icon-btn"
                            data-c360-whatsapp-open
                            data-c360-whatsapp-customer="{{ $stitchWhatsapp['customer_label'] ?? '' }}"
                            data-c360-whatsapp-owner="{{ $stitchWhatsapp['owner_label'] ?? '' }}"
                            data-c360-whatsapp-last-in="{{ $stitchWhatsapp['last_inbound_label'] ?? '—' }}"
                            data-c360-whatsapp-last-out="{{ $stitchWhatsapp['last_outbound_label'] ?? '—' }}"
                            data-c360-whatsapp-wa-url="{{ $stitchWhatsapp['wa_me_url'] ?? '' }}"
                            data-c360-whatsapp-inbox-url="{{ $stitchWhatsapp['whatsapp_inbox_url'] ?? '' }}"
                            data-c360-whatsapp-interakt-url="{{ $stitchWhatsapp['interakt_url'] ?? '' }}"
                            title="{{ config('whatsapp_cloud.enabled') ? 'WhatsApp' : 'WhatsApp / Interakt' }}"
                            aria-label="{{ config('whatsapp_cloud.enabled') ? 'WhatsApp' : 'WhatsApp / Interakt' }}">
                        <i class="bi bi-whatsapp" aria-hidden="true"></i>
                    </button>
                @endif
                <button type="button"
                        class="c360-v2-icon-btn"
                        data-c360-email-open
                        data-c360-email-incident-id="{{ $incident->id }}"
                        data-c360-email-thread-url="{{ $stitchEmail['thread_url'] ?? '' }}"
                        data-c360-email-read-url="{{ $stitchEmail['read_url'] ?? '' }}"
                        data-c360-email-customer="{{ $customerName }}"
                        data-c360-email-order-id="{{ $orderId }}"
                        data-c360-email-case="{{ $incident->display_reference }}"
                        data-c360-email-serial="{{ $serial }}"
                        data-c360-email-address="{{ $email }}"
                        title="Email thread &amp; compose"
                        aria-label="Email thread &amp; compose">
                    <i class="bi bi-envelope" aria-hidden="true"></i>
                </button>
            </div>
        </section>

        <section class="c360-stitch-card c360-timeline-compact" data-c360-stitch-card="activity" data-customer-360-section="activity">
            <details class="c360-timeline-collapse" open data-c360-timeline-collapse>
                <summary class="c360-stitch-card-title c360-timeline-collapse__summary">
                    <span>Timeline</span>
                    <span class="c360-stitch-count" data-c360-stitch-event-count>0 events</span>
                    <span class="c360-timeline-chevron" aria-hidden="true">▾</span>
                </summary>
                <div class="c360-timeline-collapse__body">
                    @include('customer-360.partials.timeline-tab-placeholder', [
                        'timelineTabUrl' => $timelineTabUrl ?? null,
                    ])
                </div>
            </details>
        </section>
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
@include('customer-360.partials.whatsapp-channel-panel')