@php
    $steps = is_array($journey['steps'] ?? null) ? $journey['steps'] : [];
@endphp

@if($steps !== [])
    <section class="c360-stitch-card c360-shipment-journey-card"
             data-c360-shipment-journey
             data-customer-360-section="shipment-journey"
             aria-labelledby="c360-shipment-journey-title">
        <h3 class="c360-stitch-card-title" id="c360-shipment-journey-title">Shipment Journey</h3>
        <ol class="c360-shipment-journey">
            @foreach($steps as $step)
                <li class="c360-shipment-journey__step c360-shipment-journey__step--{{ $step['state'] ?? 'upcoming' }}"
                    data-c360-shipment-step="{{ $step['key'] ?? '' }}"
                    data-c360-shipment-state="{{ $step['state'] ?? 'upcoming' }}">
                    <span class="c360-shipment-journey__label">{{ $step['label'] ?? '' }}</span>
                    <span class="c360-shipment-journey__detail">
                        {{ $step['detail'] ?? '' }}
                        @if(($step['key'] ?? '') === 'shipped' && filled($step['tracking_url'] ?? null))
                            <a class="c360-shipment-journey__track"
                               href="{{ $step['tracking_url'] }}"
                               target="_blank"
                               rel="noopener noreferrer">Track</a>
                        @endif
                    </span>
                </li>
            @endforeach
        </ol>
    </section>
@endif
