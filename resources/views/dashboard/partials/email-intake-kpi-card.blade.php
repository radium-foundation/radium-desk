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
           'dashboard-email-intake-kpi',
           'dashboard-email-intake-kpi--'.$widget['severity'],
           'text-decoration-none',
       ])
       data-email-intake-kpi
       aria-label="Email Intake: {{ number_format($widget['needs_attention']) }} needs attention">
        <div class="dashboard-kpi-icon text-info">
            <i class="bi bi-envelope" aria-hidden="true"></i>
        </div>
        <div class="dashboard-kpi-content">
            <div class="dashboard-kpi-label dashboard-email-intake-kpi__title">{{ $widget['title'] }}</div>
            <div class="dashboard-kpi-value dashboard-kpi-value--with-status dashboard-email-intake-kpi__value">
                <span>{{ number_format($widget['needs_attention']) }}</span>
                @include('dashboard.partials.dashboard-kpi-delay-pill', ['widget' => $widget])
            </div>
        </div>

        <div class="dashboard-kpi-hover-popover dashboard-kpi-hover-popover--align-end dashboard-email-intake-kpi__hover" role="tooltip" aria-hidden="true">
            <div class="dashboard-kpi-hover-popover__heading dashboard-email-intake-kpi__hover-title">Needs Attention</div>
            <div class="dashboard-email-intake-kpi__hover-list">
                @foreach($widget['hover']['needs_attention'] as $row)
                    <div class="dashboard-kpi-hover-popover__row dashboard-email-intake-kpi__hover-row">
                        <span class="dashboard-email-intake-kpi__hover-label">{{ $row['label'] }}</span>
                        <span class="dashboard-email-intake-kpi__hover-count">{{ number_format($row['count']) }}</span>
                    </div>
                @endforeach
            </div>
            <div class="dashboard-email-intake-kpi__hover-divider" aria-hidden="true"></div>
            <div class="dashboard-email-intake-kpi__hover-list">
                @foreach($widget['hover']['ignored'] as $row)
                    <div class="dashboard-kpi-hover-popover__row dashboard-email-intake-kpi__hover-row">
                        <span class="dashboard-email-intake-kpi__hover-label">{{ $row['label'] }}</span>
                        <span class="dashboard-email-intake-kpi__hover-count">{{ number_format($row['count']) }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </a>
@endif