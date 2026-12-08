<div class="app-version-footer px-3 py-2">
    <button
        type="button"
        class="app-version-footer__button btn btn-link p-0 text-decoration-none"
        data-bs-toggle="modal"
        data-bs-target="#whatsNewModal"
        data-short-version="{{ $shortVersionLabel }}"
        title="What's New"
    >
        <span class="app-version-footer__content">
            <span class="app-version-footer__collapsed-line">
                <span class="app-version-footer__status-dot" aria-hidden="true"></span>
                <span class="app-version-footer__short" aria-hidden="true">{{ $shortVersionLabel }}</span>
            </span>
            <span class="app-version-footer__expanded-block">
                <span class="app-version-footer__title-row">
                    <span class="app-version-footer__status-dot" aria-hidden="true"></span>
                    <span class="app-version-footer__name">{{ $applicationLabel }}</span>
                </span>
            </span>
        </span>
    </button>
</div>
