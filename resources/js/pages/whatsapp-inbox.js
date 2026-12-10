import { initCustomer360Drawer } from '../customer-360-drawer';
import { initTooltips } from '../tooltips';
import { showAppToast } from '../core/toast';

const FOUR_HOURS_MS = 4 * 60 * 60 * 1000;
const TICK_MS = 60 * 1000;

const updateWindowCountdown = (pill) => {
    if (!pill) {
        return;
    }

    const expiresRaw = pill.getAttribute('data-wa-window-expires-at');
    if (!expiresRaw) {
        pill.textContent = 'Expired';
        pill.classList.remove('is-ok', 'is-warning');
        pill.classList.add('is-expired');

        return;
    }

    const expiresAt = Date.parse(expiresRaw);
    if (Number.isNaN(expiresAt)) {
        pill.textContent = 'Expired';
        pill.classList.remove('is-ok', 'is-warning');
        pill.classList.add('is-expired');

        return;
    }

    const remainingMs = expiresAt - Date.now();
    if (remainingMs <= 0) {
        pill.textContent = 'Expired';
        pill.classList.remove('is-ok', 'is-warning');
        pill.classList.add('is-expired');

        return;
    }

    const totalMinutes = Math.floor(remainingMs / 60000);
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    let label = '⏱ ';
    if (hours >= 1) {
        label += `${hours}h ${minutes}m`;
    } else {
        label += `${minutes}m`;
    }

    pill.textContent = label;
    pill.classList.remove('is-ok', 'is-warning', 'is-expired');
    pill.classList.add(remainingMs >= FOUR_HOURS_MS ? 'is-ok' : 'is-warning');
};

const initWaWindowCountdown = () => {
    const pill = document.getElementById('waWindowCountdown');
    if (!pill) {
        return;
    }

    updateWindowCountdown(pill);
    window.setInterval(() => updateWindowCountdown(pill), TICK_MS);
};

const initWaCustomer360Button = () => {
    const button = document.getElementById('waOpenCustomer360');
    if (!button) {
        return;
    }

    button.addEventListener('click', () => {
        const incidentId = button.getAttribute('data-incident-id');
        if (!incidentId) {
            return;
        }

        const referenceLabel = button.getAttribute('data-reference-label') ?? '';

        document.dispatchEvent(new CustomEvent('customer360:open', {
            detail: {
                incidentId,
                referenceLabel,
            },
        }));
    });
};

document.addEventListener('DOMContentLoaded', () => {
    const pageRoot = document.getElementById('whatsapp-inbox-page');
    if (!pageRoot) {
        return;
    }

    initCustomer360Drawer({
        pageRoot,
        showToast: showAppToast,
        initTooltips,
    });

    initWaWindowCountdown();
    initWaCustomer360Button();
});