@once
    @push('styles')
        <style>
            .pos-sale-detail-page .pos-sale-title { font-size: 1.15rem; font-weight: 650; letter-spacing: -0.01em; }
            .pos-sale-detail-page .pos-sale-pill { font-size: 0.72rem; font-weight: 600; letter-spacing: 0.01em; }
            .pos-sale-detail-page .card-body { padding: 0.75rem 0.9rem; }
            .pos-sale-detail-page .pos-section-title { font-size: 0.78rem; font-weight: 650; letter-spacing: 0.03em; text-transform: uppercase; color: #64748b; }
            .pos-sale-detail-page .pos-money { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
            .pos-sale-detail-page .table { --bs-table-bg: transparent; }
            .pos-sale-detail-page .table > :not(caption) > * > * { padding: 0.42rem 0.65rem; }
            .pos-sale-detail-page .table thead th { font-size: 0.72rem; font-weight: 650; letter-spacing: 0.03em; text-transform: uppercase; color: #64748b; white-space: nowrap; }
            .pos-sale-detail-page .pos-serial-grid { display: flex; flex-wrap: wrap; gap: 0.35rem; }
            .pos-sale-detail-page .pos-serial-grid--bounded { max-height: 220px; overflow-y: auto; padding: 0.15rem 0.1rem 0.15rem 0; }
            .pos-sale-detail-page .pos-serial-chip { font-size: 0.78rem; line-height: 1.2; }
            .pos-sale-detail-page .pos-serial-chip .btn { width: 1.45rem; height: 1.45rem; padding: 0; display: inline-flex; align-items: center; justify-content: center; }
            .pos-sale-detail-page .pos-einvoice-strip { border-radius: 0.5rem; padding: 0.45rem 0.65rem; font-size: 0.8125rem; }
            .pos-sale-detail-page .pos-einvoice-strip--success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
            .pos-sale-detail-page .pos-einvoice-strip--warning { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
            .pos-sale-detail-page .pos-einvoice-strip--danger { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
            .pos-sale-detail-page .pos-einvoice-strip--info { background: #f8fafc; border: 1px solid rgba(15, 23, 42, 0.08); color: #334155; }
            .pos-sale-detail-page .pos-ship-strip { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; }
            .pos-sale-detail-page .pos-cancel-card { border-left: 3px solid #dc3545 !important; }
            .pos-sale-detail-page .pos-icon-btn { width: 1.85rem; height: 1.85rem; padding: 0; display: inline-flex; align-items: center; justify-content: center; }
            @media (max-width: 767.98px) {
                .pos-sale-detail-page .pos-sale-products thead { display: none; }
                .pos-sale-detail-page .pos-sale-products,
                .pos-sale-detail-page .pos-sale-products tbody,
                .pos-sale-detail-page .pos-sale-products tr,
                .pos-sale-detail-page .pos-sale-products td { display: block; width: 100%; }
                .pos-sale-detail-page .pos-sale-products tr { padding: 0.65rem 0.75rem 0.8rem; border-bottom: 1px solid rgba(15, 23, 42, 0.08); }
                .pos-sale-detail-page .pos-sale-products td { padding: 0.18rem 0; text-align: left !important; }
                .pos-sale-detail-page .pos-sale-products td.pos-money { text-align: left !important; }
            }
        </style>
    @endpush
@endonce
