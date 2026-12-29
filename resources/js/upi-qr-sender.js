import * as bootstrap from 'bootstrap';
import { showAppToast } from './core/toast';

let lastRequest = null;

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const embeddedAccountsPayload = () => window.__deskUpiAccounts ?? null;

const parseJsonResponse = async (response, fallbackMessage) => {
    const contentType = response.headers.get('content-type') ?? '';
    if (!contentType.includes('application/json')) {
        if (response.status === 401 || response.status === 419) {
            throw new Error('Session expired. Refresh the page and sign in again.');
        }

        throw new Error(fallbackMessage ?? 'Unexpected server response. Refresh and try again.');
    }

    return response.json();
};

const readJsonError = async (response, fallback) => {
    try {
        const data = await parseJsonResponse(response, fallback);
        if (data?.message) {
            return String(data.message);
        }
        if (data?.errors && typeof data.errors === 'object') {
            const key = Object.keys(data.errors)[0];
            const first = key ? data.errors[key] : null;
            if (Array.isArray(first) && first[0]) {
                return String(first[0]);
            }
        }
    } catch {
        // ignore
    }

    return fallback;
};

const setSelectedBankAccount = (accountId) => {
    const select = document.getElementById('upiQrBankAccount');
    if (select) {
        select.value = String(accountId);
    }

    document.querySelectorAll('#upiQrBankAccountToggle [data-upi-bank-id]').forEach((button) => {
        const isActive = button.getAttribute('data-upi-bank-id') === String(accountId);
        button.classList.toggle('active', isActive);
        button.classList.toggle('btn-primary', isActive);
        button.classList.toggle('btn-outline-secondary', !isActive);
    });
};

const populateAccounts = (accounts, defaultId) => {
    const select = document.getElementById('upiQrBankAccount');
    const toggleHost = document.getElementById('upiQrBankAccountToggle');
    if (!select) {
        return;
    }

    select.innerHTML = '';
    if (toggleHost) {
        toggleHost.innerHTML = '';
    }

    const rows = accounts ?? [];
    rows.forEach((account) => {
        const option = document.createElement('option');
        option.value = String(account.id);
        option.textContent = account.label;
        select.appendChild(option);

        if (!toggleHost) {
            return;
        }

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-secondary';
        button.setAttribute('data-upi-bank-id', String(account.id));
        button.textContent = account.short_label || account.label;
        button.addEventListener('click', () => {
            setSelectedBankAccount(account.id);
        });
        toggleHost.appendChild(button);
    });

    if (rows.length > 0) {
        const fallbackId = defaultId ?? rows[0].id;
        setSelectedBankAccount(fallbackId);
    }
};

const seedEmbeddedAccounts = () => {
    const embedded = embeddedAccountsPayload();
    if (!embedded?.accounts?.length) {
        return;
    }

    populateAccounts(embedded.accounts, embedded.default_account_id);
};

const renderRecent = (requests) => {
    const host = document.getElementById('upiQrRecentRequests');
    if (!host) {
        return;
    }

    if (!requests || requests.length === 0) {
        host.hidden = true;
        host.textContent = '';

        return;
    }

    host.hidden = false;
    host.innerHTML = `<strong>Recent requests</strong><ul class="mb-0 ps-3">${requests
        .map((row) => {
            const ping =
                row.status === 'pending'
                    ? ` <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-upi-ping-request="${row.id}">Customer Paid — Ping Shipra</button>`
                    : '';

            return `<li>${row.public_ref} · Rs ${row.amount} · <span class="badge bg-light text-dark border">${row.status_label}</span>${ping}</li>`;
        })
        .join('')}</ul>`;
};

const collectFormPayload = (sendWhatsApp = false) => {
    const form = document.getElementById('upiQrSenderForm');
    if (!form) {
        return null;
    }

    const orderRaw = document.getElementById('upiQrOrderId')?.value?.trim?.() ?? '';
    const payload = {
        customer_name: document.getElementById('upiQrCustomerName')?.value?.trim?.() ?? '',
        customer_phone: document.getElementById('upiQrCustomerPhone')?.value?.trim?.() ?? '',
        amount: document.getElementById('upiQrAmount')?.value ?? '',
        finance_bank_account_id: document.getElementById('upiQrBankAccount')?.value ?? '',
        note: document.getElementById('upiQrNote')?.value?.trim?.() ?? '',
        send_whatsapp: sendWhatsApp,
    };

    if (orderRaw !== '') {
        payload.order_id = orderRaw;
    }

    return payload;
};

export const normalizePhoneDigits = (raw) => {
    const digits = String(raw ?? '').replace(/\D+/g, '');
    if (digits.length === 12 && digits.startsWith('91')) {
        return digits.slice(2);
    }

    return digits;
};

const validateSenderForm = () => {
    const phoneRaw = document.getElementById('upiQrCustomerPhone')?.value ?? '';
    const phone = normalizePhoneDigits(phoneRaw);
    const amountRaw = document.getElementById('upiQrAmount')?.value ?? '';
    const amount = Number(amountRaw);
    const accountId = document.getElementById('upiQrBankAccount')?.value ?? '';

    if (phone.length !== 10) {
        throw new Error('Enter a valid 10-digit Indian mobile number.');
    }

    if (!Number.isFinite(amount) || amount <= 0) {
        throw new Error('Enter a positive amount in rupees.');
    }

    if (accountId === '') {
        throw new Error('Select a receiving account.');
    }
};

const showInlineError = (message) => {
    const errorEl = document.getElementById('upiQrSenderError');
    if (!errorEl) {
        return;
    }

    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
};

const clearInlineError = () => {
    const errorEl = document.getElementById('upiQrSenderError');
    if (!errorEl) {
        return;
    }

    errorEl.textContent = '';
    errorEl.classList.add('d-none');
};

const DEFAULT_UPI_PAYEE_NAME = 'Phil Technologies (P) Limited';

export const buildCustomerPaymentMessage = ({
    customerName = '',
    amount = '',
    orderId = '',
    vpa = '',
    payeeName = '',
    publicRef = '',
} = {}) => {
    const name = String(customerName ?? '').trim();
    const greeting = name !== '' ? `Hi ${name},` : 'Hi,';
    const orderRaw = String(orderId ?? '').trim();
    const amountLine =
        orderRaw !== ''
            ? `Please complete your payment of Rs ${amount} for Order ${orderRaw}:`
            : `Please complete your payment of Rs ${amount}:`;
    const payee = String(payeeName ?? '').trim() || DEFAULT_UPI_PAYEE_NAME;

    return [
        greeting,
        amountLine,
        '',
        `UPI ID: ${vpa}`,
        `Payee: ${payee}`,
        `Reference: ${publicRef}`,
        '',
        'After paying, please share the payment screenshot or UTR number so we can confirm right away.',
        '— Radium Box',
    ].join('\n');
};

const createRequest = async (sendWhatsApp) => {
    validateSenderForm();
    const payload = collectFormPayload(sendWhatsApp);
    if (!payload) {
        return null;
    }

    const response = await fetch('/upi/payment-requests', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(payload),
    });

    if (!response.ok) {
        throw new Error(await readJsonError(response, 'Could not create UPI payment request.'));
    }

    const data = await parseJsonResponse(response, 'Could not create UPI payment request.');
    lastRequest = data.request ?? null;

    const downloadBtn = document.getElementById('upiQrDownloadBtn');
    const copyBtn = document.getElementById('upiQrCopyDetailsBtn');
    if (downloadBtn && lastRequest?.download_url) {
        downloadBtn.disabled = false;
        downloadBtn.dataset.downloadUrl = lastRequest.download_url;
    }
    if (copyBtn && lastRequest) {
        copyBtn.disabled = false;
    }

    return data;
};

const resolveBootstrapModal = () => window.bootstrap?.Modal ?? bootstrap.Modal;

const setActionButtonBusy = (button, busy, busyLabel) => {
    if (!button) {
        return;
    }

    if (busy) {
        if (!button.dataset.upiQrIdleLabel) {
            button.dataset.upiQrIdleLabel = button.textContent.trim();
        }
        button.disabled = true;
        button.textContent = busyLabel;

        return;
    }

    button.disabled = false;
    if (button.dataset.upiQrIdleLabel) {
        button.textContent = button.dataset.upiQrIdleLabel;
    }
};

const fetchRecentPayload = async (phone, orderId) => {
    const params = new URLSearchParams({ phone });
    if (orderId) {
        params.set('order_id', String(orderId));
    }

    const response = await fetch(`/upi/payment-requests/recent?${params.toString()}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });

    if (response.ok) {
        return parseJsonResponse(response, 'Could not load UPI receiving accounts.');
    }

    if (orderId) {
        const fallback = await fetch(
            `/upi/payment-requests/recent?${new URLSearchParams({ phone }).toString()}`,
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            },
        );
        if (fallback.ok) {
            return fallback.json();
        }
    }

    throw new Error(await readJsonError(response, 'Could not load UPI receiving accounts.'));
};

const loadRecent = async (phone, orderId) => {
    const data = await fetchRecentPayload(phone, orderId);
    populateAccounts(data.accounts, data.default_account_id);
    renderRecent(data.requests);
};

const UPI_QR_MODAL_Z_INDEX = '1095';
const UPI_QR_BACKDROP_Z_INDEX = '1090';

const isCustomer360DrawerOpen = () => document.body.classList.contains('customer-360-drawer-open');

const syncUpiQrModalBackdropStacking = () => {
    if (!isCustomer360DrawerOpen()) {
        return;
    }

    document.querySelectorAll('.modal-backdrop.show').forEach((backdrop) => {
        backdrop.style.zIndex = UPI_QR_BACKDROP_Z_INDEX;
    });
};

const ensureModalOnBody = (modalEl) => {
    if (modalEl.parentElement !== document.body) {
        document.body.appendChild(modalEl);
    }

    modalEl.style.zIndex = UPI_QR_MODAL_Z_INDEX;
};

const openModal = async ({ name, phone, orderId } = {}) => {
    const modalEl = document.getElementById('upiQrSenderModal');
    const Modal = resolveBootstrapModal();

    if (!modalEl) {
        showAppToast('Send UPI QR dialog is missing on this page. Refresh and try again.', { variant: 'danger' });

        return;
    }

    ensureModalOnBody(modalEl);
    bindModalActions();

    if (!Modal?.getOrCreateInstance) {
        showAppToast('Could not open Send UPI QR (dialog runtime unavailable).', { variant: 'danger' });

        return;
    }

    const form = document.getElementById('upiQrSenderForm');
    if (form) {
        form.reset();
    }

    const normalizedPhone = normalizePhoneDigits(phone);

    const nameInput = document.getElementById('upiQrCustomerName');
    const phoneInput = document.getElementById('upiQrCustomerPhone');
    if (nameInput) nameInput.value = name ?? '';
    if (phoneInput) phoneInput.value = normalizedPhone;

    const recentEl = document.getElementById('upiQrRecentRequests');
    if (recentEl) {
        recentEl.hidden = true;
        recentEl.textContent = '';
    }

    lastRequest = null;
    const downloadBtn = document.getElementById('upiQrDownloadBtn');
    const copyBtn = document.getElementById('upiQrCopyDetailsBtn');
    if (downloadBtn) {
        delete downloadBtn.dataset.downloadUrl;
        setActionButtonBusy(downloadBtn, false);
    }
    if (copyBtn) {
        setActionButtonBusy(copyBtn, false);
    }

    const errorEl = document.getElementById('upiQrSenderError');
    if (errorEl) {
        errorEl.classList.add('d-none');
        errorEl.textContent = '';
    }

    seedEmbeddedAccounts();

    Modal.getOrCreateInstance(modalEl).show();

    if (normalizedPhone !== '') {
        void loadRecent(normalizedPhone, orderId ?? '').catch((error) => {
            const errorEl = document.getElementById('upiQrSenderError');
            if (errorEl) {
                errorEl.textContent = error?.message ?? 'Could not load receiving accounts.';
                errorEl.classList.remove('d-none');
            }
        });
    }
};

const bindModalActions = () => {
    const modalEl = document.getElementById('upiQrSenderModal');
    if (!modalEl || modalEl.dataset.upiQrBound === '1') {
        return;
    }

    modalEl.dataset.upiQrBound = '1';

    modalEl.addEventListener('shown.bs.modal', syncUpiQrModalBackdropStacking);

    document.getElementById('upiQrSendWhatsAppBtn')?.addEventListener('click', async () => {
        const button = document.getElementById('upiQrSendWhatsAppBtn');
        try {
            clearInlineError();
            setActionButtonBusy(button, true, 'Sending…');
            await createRequest(true);
            showAppToast('UPI QR sent on WhatsApp.', { variant: 'success' });
        } catch (error) {
            showInlineError(error.message);
        } finally {
            setActionButtonBusy(button, false);
        }
    });

    document.getElementById('upiQrDownloadBtn')?.addEventListener('click', async () => {
        const button = document.getElementById('upiQrDownloadBtn');
        try {
            clearInlineError();
            if (!lastRequest?.download_url) {
                setActionButtonBusy(button, true, 'Generating…');
                await createRequest(false);
            }
            const url = lastRequest?.download_url ?? document.getElementById('upiQrDownloadBtn')?.dataset.downloadUrl;
            if (url) {
                window.open(url, '_blank');
            }
        } catch (error) {
            showInlineError(error.message);
        } finally {
            setActionButtonBusy(button, false);
        }
    });

    document.getElementById('upiQrCopyDetailsBtn')?.addEventListener('click', async () => {
        const button = document.getElementById('upiQrCopyDetailsBtn');
        try {
            clearInlineError();
            if (!lastRequest) {
                setActionButtonBusy(button, true, 'Generating…');
                await createRequest(false);
            }
            if (!lastRequest) {
                return;
            }
            setActionButtonBusy(button, true, 'Copying…');
            const text = buildCustomerPaymentMessage({
                customerName: document.getElementById('upiQrCustomerName')?.value ?? '',
                amount: lastRequest.amount,
                orderId: document.getElementById('upiQrOrderId')?.value ?? '',
                vpa: lastRequest.vpa,
                payeeName: lastRequest.payee_name,
                publicRef: lastRequest.public_ref,
            });
            await navigator.clipboard.writeText(text);
            showAppToast('Payment message copied.', { variant: 'success' });
        } catch (error) {
            showInlineError(error.message);
        } finally {
            setActionButtonBusy(button, false);
        }
    });

    modalEl.addEventListener('click', async (event) => {
        const pingBtn = event.target.closest('[data-upi-ping-request]');
        if (!pingBtn) {
            return;
        }

        event.preventDefault();
        const requestId = pingBtn.getAttribute('data-upi-ping-request');
        const utrHint = window.prompt('Customer UTR / note (optional)') ?? '';

        try {
            clearInlineError();
            const response = await fetch(`/upi/payment-requests/${requestId}/ping-verifier`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ utr_hint: utrHint.trim() }),
            });

            if (!response.ok) {
                throw new Error(await readJsonError(response, 'Could not ping Shipra.'));
            }

            showAppToast('Shipra pinged.', { variant: 'success' });
        } catch (error) {
            showInlineError(error.message);
        }
    });
};

let upiQrDocumentClickBound = false;

export const bindUpiQrSenderDocumentDelegation = () => {
    if (upiQrDocumentClickBound || document.documentElement?.dataset?.upiQrDocBound === '1') {
        return;
    }

    upiQrDocumentClickBound = true;
    document.documentElement.dataset.upiQrDocBound = '1';

    document.addEventListener(
        'click',
        (event) => {
            const trigger = event.target.closest('[data-upi-qr-open]');
            if (!trigger) {
                return;
            }

            event.preventDefault();
            openModal({
                name: trigger.getAttribute('data-upi-qr-name') ?? '',
                phone: trigger.getAttribute('data-upi-qr-phone') ?? '',
                orderId: trigger.getAttribute('data-upi-qr-order') ?? '',
            });
        },
        true,
    );
};

/** Binds modal action buttons; safe to call when the modal is injected or re-mounted. */
export const initUpiQrSender = () => {
    bindModalActions();
};

export const openUpiQrSenderModal = openModal;