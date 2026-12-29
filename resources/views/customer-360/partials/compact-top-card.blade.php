@php
    use App\Enums\CommercialState;
    use App\Support\Customer360\Customer360CompactStatusBarPresenter;

    $statusBar = app(Customer360CompactStatusBarPresenter::class)->present(
        $incident,
        is_array($commercialState ?? null) ? $commercialState : null,
        $waitingStateCard ?? null,
        (bool) ($isWaitingForCustomer ?? false),
    );

    $showStatusBar = (bool) ($statusBar['visible'] ?? false);

    $mintFailed = is_array($statutoryMintOutbox ?? null) && filled($statutoryMintOutbox['failure_reason'] ?? null);
    $commercialStateArray = is_array($commercialState ?? null) ? $commercialState : null;
    $commercialStateValue = $commercialStateArray['state'] ?? null;
    $showCommercialPanel = is_array($commercialStateArray)
        && (bool) ($commercialStateArray['show_banner'] ?? false)
        && $commercialStateValue !== CommercialState::CaseClosed->value;
    $showAppointments = ($supportAppointments ?? collect())->isNotEmpty();
    $showWaitingDetails = is_array($waitingStateCard ?? null);
    $isHardwareOrder = (bool) ($isHardwareOrder ?? false);
@endphp

<section class="c360-stitch-card c360-compact-top-card"
         data-c360-stitch-card="context"
         data-customer-360-section="compact-context">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        @include('dashboard.partials.aw-unlock-action', [
            'incident' => $incident,
            'order' => $order,
        ])
    </div>
    @if($showStatusBar)
        <div class="c360-compact-status-bar c360-compact-status-bar--{{ $statusBar['variant'] }}"
             data-customer-360-section="reported-issue">
            <span class="c360-compact-status-bar__text">{{ $statusBar['line'] }}</span>
        </div>
    @endif

    @if($showWaitingDetails)
        @include('customer-360.partials.waiting-state-card', ['waitingStateCard' => $waitingStateCard ?? null])
    @endif

    @if($mintFailed)
        <p class="c360-v2-alert-note" role="status">Statutory invoice mint failed. {{ $statutoryMintOutbox['failure_reason'] }}</p>
    @endif

    @if($showCommercialPanel)
        <x-c360.commercial-state
            :commercial-state="$commercialStateArray"
            :incident="$incident"
        />
    @endif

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

    @unless($isProductOrder ?? false)
        @include('customer-360.partials.device-section', [
            'device' => $device,
            'order' => $order,
            'activeServices' => $activeServices ?? [],
            'compact' => true,
        ])
    @endunless

    @if($isHardwareOrder)
        <div class="c360-compact-hardware-block" data-customer-360-section="shipment" data-c360-stitch-card="shipment">
            <h4 class="c360-stitch-subtitle">Shipment details</h4>
            @include('customer-360.partials.hardware-fulfilment', [
                'hardwareFulfilment' => $hardwareFulfilment ?? null,
            ])
            @if(is_array($shipmentJourney ?? null))
                @include('customer-360.partials.shipment-journey', [
                    'journey' => $shipmentJourney,
                ])
            @endif
        </div>
    @endif

    @include('customer-360.partials.other-orders-strip', [
        'customerOrderHistory' => $customerOrderHistory ?? null,
    ])
</section>