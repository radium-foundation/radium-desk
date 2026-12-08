export const HARDWARE_PER_PAGE_OPTIONS = [25, 50, 100];
export const HARDWARE_PER_PAGE_STORAGE_KEY = 'desk.hardware.hw_per_page';

export const parsePositiveInt = (value, fallback) => {
    const parsed = Number.parseInt(String(value ?? ''), 10);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
};

export const resolveHardwarePerPage = (value, fallback = 25) => {
    const parsed = Number.parseInt(String(value ?? ''), 10);
    if (HARDWARE_PER_PAGE_OPTIONS.includes(parsed)) {
        return parsed;
    }

    return fallback;
};

export const readHardwarePerPagePreference = (workspace) => {
    const params = new URLSearchParams(window?.location?.search ?? '');
    if (params.has('hw_per_page')) {
        const fromUrl = resolveHardwarePerPage(params.get('hw_per_page'), 0);
        if (fromUrl !== 0) {
            return fromUrl;
        }
    }

    try {
        const stored = resolveHardwarePerPage(window.localStorage?.getItem(HARDWARE_PER_PAGE_STORAGE_KEY), 0);
        if (stored !== 0) {
            return stored;
        }
    } catch {
        // Private browsing can throw on localStorage reads.
    }

    return resolveHardwarePerPage(workspace?.dataset?.hardwarePerPage, 25);
};

export const buildHardwareRowsUrl = (workspace, {
    page,
    chunkOffset,
    chunkLimit,
    skipCounts = false,
    origin = 'https://desk.example',
} = {}) => {
    const url = new URL(workspace.dataset.hardwareRowsUrl, origin);
    const params = new URLSearchParams(window?.location?.search ?? '');

    const scope = workspace.dataset.hardwareScope || 'active';
    const filter = workspace.dataset.hardwareFilter || 'needs_action';
    const pageNum = page ?? workspace.dataset.hardwarePage ?? '1';
    const search = workspace.dataset.hardwareSearch
        || params.get('q')
        || '';

    url.searchParams.set('hw_scope', scope);
    url.searchParams.set('hw_filter', filter);
    url.searchParams.set('hw_page', String(pageNum));
    url.searchParams.set('hw_per_page', String(resolveHardwarePerPage(workspace.dataset.hardwarePerPage, 25)));

    if (workspace.dataset.hardwareProgressive === '1') {
        url.searchParams.set('hw_progressive', '1');
    }

    if (search !== '') {
        url.searchParams.set('q', search);
    }

    if (chunkLimit !== undefined && chunkLimit !== null) {
        url.searchParams.set('hw_chunk_limit', String(chunkLimit));
        url.searchParams.set('hw_chunk_offset', String(chunkOffset ?? 0));
    }

    if (skipCounts) {
        url.searchParams.set('hw_skip_counts', '1');
    }

    return url;
};

export const shouldAcceptRowsResponse = (requestGeneration, currentGeneration) => requestGeneration === currentGeneration;

export const hardwareLastPage = (total, perPage = 25) => {
    const size = Number.isFinite(perPage) && perPage > 0 ? perPage : 25;
    if (total <= 0) {
        return 1;
    }

    return Math.max(1, Math.ceil(total / size));
};
