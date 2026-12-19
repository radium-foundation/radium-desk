<div id="refundReviewDrawer"
     class="refund-review-drawer"
     data-refund-review-drawer
     aria-hidden="true"
     role="dialog"
     aria-modal="true"
     aria-labelledby="refundReviewDrawerTitle">
    <div class="refund-review-drawer-backdrop" data-refund-drawer-backdrop aria-hidden="true"></div>
    <aside class="refund-review-drawer-panel" data-refund-drawer-panel>
        <header class="refund-review-drawer-header">
            <div class="refund-review-drawer-heading">
                <h2 class="refund-review-drawer-title mb-0" id="refundReviewDrawerTitle">Refund</h2>
                <a href="#"
                   class="refund-review-drawer-fullpage dashboard-u-focus-ring"
                   data-refund-drawer-fullpage
                   hidden>
                    Open full page
                </a>
            </div>
            <button type="button"
                    class="btn btn-sm btn-link refund-review-drawer-close dashboard-u-focus-ring"
                    data-refund-drawer-close
                    aria-label="Close refund drawer">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </header>
        <div class="refund-review-drawer-body" data-refund-drawer-body>
            <div class="refund-review-drawer-loading text-muted small" data-refund-drawer-loading hidden>
                Loading refund…
            </div>
            <div class="alert alert-danger d-none" data-refund-drawer-error role="alert"></div>
            <div data-refund-drawer-content></div>
        </div>
    </aside>
</div>
