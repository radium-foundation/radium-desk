export const KPI_SNAPSHOT_PREFIX = 'desk.kpi-snapshot.';
export const HARDWARE_TAB_SNAPSHOT_PREFIX = 'desk.hardware-tab-counts.';

const userIdFrom = (root) => root.querySelector?.('#dashboard-page')?.dataset.userId
    || root.dataset?.userId
    || '';

export const persistKpiDomSnapshot = (root = document, storage = sessionStorage) => {
    const page = root.querySelector?.('#dashboard-page') ?? root;
    const userId = userIdFrom(page);
    if (!userId || !storage) {
        return null;
    }

    const snapshot = {};
    page.querySelectorAll('[data-kpi-snapshot-key]').forEach((el) => {
        if (el.getAttribute('data-kpi-pending') === '1') {
            return;
        }
        const key = el.getAttribute('data-kpi-snapshot-key');
        const numeric = Number(String(el.textContent ?? '').replace(/[^\d.-]/g, ''));
        if (key && Number.isFinite(numeric)) {
            snapshot[key] = numeric;
        }
    });

    if (Object.keys(snapshot).length === 0) {
        return null;
    }

    storage.setItem(KPI_SNAPSHOT_PREFIX + userId, JSON.stringify(snapshot));

    return snapshot;
};

export const hydrateKpiDomSnapshot = (root = document, storage = sessionStorage) => {
    const page = root.querySelector?.('#dashboard-page') ?? root;
    const userId = userIdFrom(page);
    if (!userId || !storage) {
        return false;
    }

    const raw = storage.getItem(KPI_SNAPSHOT_PREFIX + userId);
    if (!raw) {
        return false;
    }

    let snapshot;
    try {
        snapshot = JSON.parse(raw);
    } catch {
        return false;
    }

    let painted = false;
    page.querySelectorAll('[data-kpi-pending="1"][data-kpi-snapshot-key]').forEach((el) => {
        const key = el.getAttribute('data-kpi-snapshot-key');
        if (snapshot[key] === undefined || snapshot[key] === null) {
            return;
        }
        el.textContent = Number(snapshot[key]).toLocaleString('en-IN');
        el.removeAttribute('data-kpi-pending');
        el.closest('[aria-busy="true"]')?.removeAttribute('aria-busy');
        painted = true;
    });

    return painted;
};

export const persistHardwareTabCounts = (root = document, storage = sessionStorage) => {
    const page = root.querySelector?.('#dashboard-page') ?? root;
    const userId = userIdFrom(page);
    if (!userId || !storage) {
        return null;
    }

    const snapshot = {};
    page.querySelectorAll('[data-hardware-count-key]').forEach((el) => {
        if (el.getAttribute('data-hardware-count-pending') === '1') {
            return;
        }
        const key = el.getAttribute('data-hardware-count-key');
        const numeric = Number(String(el.textContent ?? '').replace(/[^\d.-]/g, ''));
        if (key && Number.isFinite(numeric)) {
            snapshot[key] = numeric;
        }
    });

    if (Object.keys(snapshot).length === 0) {
        return null;
    }

    storage.setItem(HARDWARE_TAB_SNAPSHOT_PREFIX + userId, JSON.stringify(snapshot));

    return snapshot;
};

export const hydrateHardwareTabCounts = (root = document, storage = sessionStorage) => {
    const page = root.querySelector?.('#dashboard-page') ?? root;
    const userId = userIdFrom(page);
    if (!userId || !storage) {
        return false;
    }

    const raw = storage.getItem(HARDWARE_TAB_SNAPSHOT_PREFIX + userId);
    if (!raw) {
        return false;
    }

    let snapshot;
    try {
        snapshot = JSON.parse(raw);
    } catch {
        return false;
    }

    let painted = false;
    page.querySelectorAll('[data-hardware-count-pending="1"][data-hardware-count-key]').forEach((el) => {
        const key = el.getAttribute('data-hardware-count-key');
        if (snapshot[key] === undefined || snapshot[key] === null) {
            return;
        }
        el.textContent = `(${Number(snapshot[key]).toLocaleString('en-IN')})`;
        el.removeAttribute('data-hardware-count-pending');
        painted = true;
    });

    return painted;
};
