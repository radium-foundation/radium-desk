@php
    $refreshMs = max(5000, (int) config('dashboard.hardware_counts_ttl_seconds', 240) * 1000);
@endphp

<div class="dashboard-kpi-item dashboard-u-surface-card dashboard-u-transition dashboard-u-hover-lift admin-hardware-stuck-kpi admin-hardware-stuck-kpi--deferred"
     role="group"
     aria-label="Hardware orders today"
     aria-busy="false"
     data-hardware-stuck-summary
     data-hardware-stuck-url="{{ route('dashboard.hardware.stuck-summary') }}"
     data-hardware-stuck-refresh-ms="{{ $refreshMs }}">
    <div class="admin-hardware-stuck-kpi__nav">
        <div class="dashboard-kpi-icon text-danger">
            <i class="bi bi-cpu" aria-hidden="true"></i>
        </div>
        <div class="dashboard-kpi-content">
            <div class="dashboard-kpi-label">Hardware Orders<span class="visually-hidden"> today</span></div>
            <div class="dashboard-kpi-value">
                <span class="admin-hardware-stuck-kpi__loading text-secondary" data-hardware-stuck-loading>
                    —
                </span>
            </div>
            <p class="dashboard-kpi-updated small text-secondary mb-0 text-truncate" data-hardware-stuck-status>
                Loading counts…
            </p>
        </div>
    </div>
    <p class="admin-hardware-stuck-kpi__error small text-danger mb-0 d-none" data-hardware-stuck-error hidden>
        Unable to load hardware order counts. This does not block other dashboard metrics.
    </p>
</div>