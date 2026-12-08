@php
    $canDownloadDocuments = (bool) ($canDownloadDocuments ?? false);
    $canPreshipCancel = (bool) ($canPreshipCancel ?? false);
@endphp

<div class="dropdown dashboard-hardware-actions" data-hardware-selection-bar>
    <button type="button"
            class="dashboard-hardware-actions__toggle"
            data-hardware-actions-toggle
            data-bs-toggle="dropdown"
            data-bs-auto-close="true"
            aria-expanded="false"
            aria-haspopup="menu"
            disabled>
        <span data-hardware-actions-label>Actions</span>
        <span class="dashboard-hardware-actions__caret" aria-hidden="true">▾</span>
    </button>
    <ul class="dropdown-menu dashboard-hardware-actions__menu" data-hardware-actions-menu>
        <li>
            <div class="dashboard-hardware-actions__meta" data-hardware-selection-summary>
                <span data-hardware-selection-count>0 selected</span><span data-hardware-selection-joiner hidden> · </span><span data-hardware-selection-eligible></span>
            </div>
        </li>
        @if($canDownloadDocuments)
            <li>
                <button type="button"
                        class="dropdown-item dashboard-hardware-actions__item dashboard-hardware-actions__item--primary"
                        data-hardware-download-package
                        disabled
                        title="ZIP of existing labels, manifests, and reconciliation.csv">
                    Download package
                </button>
            </li>
            <li>
                <button type="button"
                        class="dropdown-item dashboard-hardware-actions__item"
                        data-hardware-download-labels
                        disabled
                        title="Download existing label PDFs only (does not generate new labels)">
                    Download labels
                </button>
            </li>
            <li>
                <button type="button"
                        class="dropdown-item dashboard-hardware-actions__item"
                        data-hardware-download-manifests
                        disabled
                        title="Download existing manifest PDFs only (does not generate manifests)">
                    Download manifests
                </button>
            </li>
            <li>
                <button type="button"
                        class="dropdown-item dashboard-hardware-actions__item"
                        data-hardware-print-consolidated-manifest
                        disabled
                        title="Download single consolidated Shiprocket manifest PDF for selected manifested orders">
                    Print manifest (1-page)
                </button>
            </li>
        @endif
        <li>
            <button type="button"
                    class="dropdown-item dashboard-hardware-actions__item"
                    data-hardware-open-selected
                    disabled>
                Open selected
            </button>
        </li>
        @if($canPreshipCancel)
            <li><hr class="dropdown-divider"></li>
            <li>
                <button type="button"
                        class="dropdown-item dashboard-hardware-actions__item dashboard-hardware-actions__item--danger"
                        data-hardware-cancel-order
                        disabled
                        title="Select exactly one eligible order to cancel">
                    Cancel order
                </button>
            </li>
        @endif
        <li><hr class="dropdown-divider"></li>
        <li>
            <button type="button"
                    class="dropdown-item dashboard-hardware-actions__item"
                    data-hardware-clear-selected>
                Clear selection
            </button>
        </li>
    </ul>
</div>
