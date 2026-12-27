@once
    @push('styles')
        <style>
            .commerce-list-page .commerce-list-title { font-size: 1.15rem; font-weight: 650; letter-spacing: -0.01em; }
            .commerce-list-page .commerce-filter-bar { background: #fff; border: 1px solid rgba(15, 23, 42, 0.08); border-radius: 0.65rem; padding: 0.55rem 0.7rem; }
            .commerce-list-page .commerce-filter-bar .form-control,
            .commerce-list-page .commerce-filter-bar .form-select { width: auto; min-width: 8.5rem; max-width: 16rem; flex: 1 1 8.5rem; }
            .commerce-list-page .table { --bs-table-bg: transparent; }
            .commerce-list-page .table > :not(caption) > * > * { padding: 0.42rem 0.65rem; }
            .commerce-list-page .table thead th { font-size: 0.72rem; font-weight: 650; letter-spacing: 0.03em; text-transform: uppercase; color: #64748b; white-space: nowrap; }
            .commerce-list-page .commerce-count-badge { min-width: 1.4rem; font-variant-numeric: tabular-nums; }
            .commerce-list-page .commerce-icon-btn { width: 1.85rem; height: 1.85rem; padding: 0; display: inline-flex; align-items: center; justify-content: center; }
            .commerce-list-page .commerce-summary-strip { border: 1px solid rgba(15, 23, 42, 0.08); border-radius: 0.55rem; background: #f8fafc; padding: 0.4rem 0.7rem; font-size: 0.8125rem; }
            .commerce-list-page .commerce-summary-strip--amber { background: #fffbeb; border-color: #fde68a; color: #92400e; }
            .commerce-list-page .commerce-chip-label { font-size: 0.68rem; font-weight: 650; letter-spacing: 0.04em; text-transform: uppercase; color: #94a3b8; min-width: 4.4rem; }
            .commerce-list-page .hardware-ops-next { white-space: nowrap; line-height: 1.2; padding: 0.18rem 0.5rem; }
            .commerce-list-page .upi-request-card .card-body { padding: 0.75rem 0.9rem; }
            .commerce-list-page .upi-request-meta { font-size: 0.78rem; }
        </style>
    @endpush
@endonce
