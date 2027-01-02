@if(filled($widget['delay_level'] ?? null) && filled($widget['oldest_label'] ?? null))
    <span @class([
        'dashboard-kpi-delay-pill',
        'dashboard-kpi-delay-pill--'.$widget['delay_level'],
    ])
          title="Oldest pending: {{ $widget['oldest_label'] }}"
          aria-label="Oldest pending: {{ $widget['oldest_label'] }}">
        <span class="dashboard-kpi-delay-pill__dot" aria-hidden="true"></span>
        <span class="dashboard-kpi-delay-pill__label">{{ $widget['oldest_label'] }}</span>
    </span>
@endif