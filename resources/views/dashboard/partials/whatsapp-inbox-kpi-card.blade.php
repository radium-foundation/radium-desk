@props([
    'widget' => null,
])

@if(is_array($widget))
    <a href="{{ $widget['url'] }}"
       @class([
           'dashboard-kpi-item',
           'dashboard-u-surface-card',
           'dashboard-u-transition',
           'dashboard-u-hover-lift',
           'dashboard-u-focus-ring',
           'dashboard-whatsapp-inbox-kpi',
           'dashboard-whatsapp-inbox-kpi--'.$widget['severity'],
           'text-decoration-none',
       ])
       data-whatsapp-inbox-kpi
       aria-label="WhatsApp: {{ number_format($widget['needs_attention']) }} needs reply">
        <div class="dashboard-kpi-icon text-success">
            <i class="bi bi-whatsapp" aria-hidden="true"></i>
        </div>
        <div class="dashboard-kpi-content">
            <div class="dashboard-kpi-label dashboard-whatsapp-inbox-kpi__title">{{ $widget['title'] }}</div>
            <div class="dashboard-kpi-value dashboard-kpi-value--with-status dashboard-whatsapp-inbox-kpi__value">
                <span>{{ number_format($widget['needs_attention']) }}</span>
                @include('dashboard.partials.dashboard-kpi-delay-pill', ['widget' => $widget])
            </div>
        </div>

        <div class="dashboard-kpi-hover-popover dashboard-kpi-hover-popover--align-end dashboard-whatsapp-inbox-kpi__hover" role="tooltip" aria-hidden="true">
            <div class="dashboard-kpi-hover-popover__heading dashboard-whatsapp-inbox-kpi__hover-title">Needs Reply</div>
            <div class="dashboard-whatsapp-inbox-kpi__hover-list">
                @foreach($widget['hover']['needs_reply'] as $row)
                    <div class="dashboard-kpi-hover-popover__row dashboard-whatsapp-inbox-kpi__hover-row">
                        <span class="dashboard-whatsapp-inbox-kpi__hover-label">{{ $row['label'] }}</span>
                        <span class="dashboard-whatsapp-inbox-kpi__hover-count">{{ number_format($row['count']) }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </a>
@endif