<div class="app-version-footer px-3 py-2">
    <button
        type="button"
        class="app-version-footer__button btn btn-link p-0 text-decoration-none"
        data-bs-toggle="modal"
        data-bs-target="#whatsNewModal"
        data-short-version="{{ $shortVersionLabel }}"
        title="{{ $footerTitle }}"
    >
        <span class="app-version-footer__content">
            <span class="app-version-footer__collapsed-line">
                <span class="app-version-footer__short" aria-hidden="true">{{ $shortVersionLabel }}</span>
            </span>
            <span class="app-version-footer__expanded-block">
                <span class="app-version-footer__title-row">
                    <span class="app-version-footer__name">{{ $applicationLabel }}</span>
                    <span class="app-version-footer__version-tag">{{ $shortVersionLabel }}</span>
                </span>
                @if(filled($buildLabel ?? null))
                    <span class="app-version-footer__build-row">
                        <span class="app-version-footer__build">{{ $buildLabel }}</span>
                    </span>
                @endif
            </span>
        </span>
    </button>
</div>
