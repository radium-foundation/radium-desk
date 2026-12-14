import * as bootstrap from 'bootstrap';
import {
    getTodayYmdInAsiaKolkata,
    normalizeRdSubscriptionExpiryYmd,
} from './dashboard-oem-rd-expiry-prefill';

export const STARTEK_DESK_RENEWAL_MODAL_ID = 'startek-desk-renewal-modal';

const YEAR_PLANS = [
    { value: '1Y', label: '1 Year (1Y)' },
    { value: '2Y', label: '2 Years (2Y)' },
];

/** @type {{ plan: string, onPlanChange: Function, onConfirm: Function }|null} */
let activeRenewal = null;
let renewalInFlight = false;
let modalEventsWired = false;

export const isStartekRdExpired = (validityDate, todayYmd = null) => {
    const ymd = normalizeRdSubscriptionExpiryYmd(typeof validityDate === 'string' ? validityDate : null);
    if (!ymd) {
        return false;
    }

    const today = todayYmd ?? getTodayYmdInAsiaKolkata();

    return ymd.localeCompare(today) <= 0;
};

export const formatInrAmount = (amount) => {
    const value = Number(amount);
    if (!Number.isFinite(value)) {
        return '—';
    }

    return `₹${value.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
};

export const startekRenewButtonLabel = (plan) => `Renew ${plan} on ACPL & Fill Ref`;

const setText = (root, selector, value) => {
    const node = root.querySelector(selector);
    if (node) {
        node.textContent = value ?? '';
    }
};

const showModalError = (modal, message) => {
    const error = modal.querySelector('[data-startek-renewal-error]');
    if (!(error instanceof HTMLElement)) {
        return;
    }

    error.textContent = message;
    error.classList.remove('d-none');
};

const clearModalError = (modal) => {
    const error = modal.querySelector('[data-startek-renewal-error]');
    if (!(error instanceof HTMLElement)) {
        return;
    }

    error.textContent = '';
    error.classList.add('d-none');
};

const setRenewalBusy = (modal, busy) => {
    const confirm = modal.querySelector('[data-startek-renewal-confirm]');
    const plan = modal.querySelector('[data-startek-renewal-plan]');
    const cancel = modal.querySelector('[data-startek-renewal-cancel]');

    if (confirm instanceof HTMLButtonElement) {
        confirm.disabled = busy || confirm.dataset.startekRenewalEligible === 'false';
        confirm.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    if (plan instanceof HTMLSelectElement) {
        plan.disabled = busy;
    }

    if (cancel instanceof HTMLButtonElement) {
        cancel.disabled = busy;
    }
};

const paintQuote = (modal, { plan, payable, walletBefore, walletAfter }) => {
    const select = modal.querySelector('[data-startek-renewal-plan]');
    if (select instanceof HTMLSelectElement && YEAR_PLANS.some((option) => option.value === plan)) {
        select.value = plan;
    }

    setText(modal, '[data-startek-renewal-payable]', formatInrAmount(payable));
    setText(
        modal,
        '[data-startek-renewal-wallet]',
        `${formatInrAmount(walletBefore)} → ${formatInrAmount(walletAfter)}`,
    );

    const confirm = modal.querySelector('[data-startek-renewal-confirm]');
    if (confirm instanceof HTMLButtonElement) {
        confirm.textContent = startekRenewButtonLabel(plan);
        confirm.dataset.startekRenewalEligible = 'true';
    }
};

const openModal = (modal) => {
    modal.classList.add('show');
    modal.style.display = 'block';
    modal.removeAttribute('aria-hidden');
    modal.setAttribute('aria-modal', 'true');

    try {
        bootstrap.Modal.getOrCreateInstance(modal).show();
    } catch {
        // The element is already visible when Bootstrap transitions are unavailable.
    }
};

const hideModal = (modal) => {
    try {
        bootstrap.Modal.getInstance(modal)?.hide();
    } catch {
        modal.classList.remove('show');
        modal.style.display = 'none';
        modal.setAttribute('aria-hidden', 'true');
    }
};

const ensureModal = () => {
    const existing = document.getElementById(STARTEK_DESK_RENEWAL_MODAL_ID);
    if (existing instanceof HTMLElement) {
        return existing;
    }

    const planOptions = YEAR_PLANS
        .map((option) => `<option value="${option.value}">${option.label}</option>`)
        .join('');

    const wrapper = document.createElement('div');
    wrapper.innerHTML = `
        <div class="modal fade" id="${STARTEK_DESK_RENEWAL_MODAL_ID}" tabindex="-1" aria-labelledby="startek-desk-renewal-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header py-2">
                        <h2 class="modal-title h6 mb-0" id="startek-desk-renewal-title">Renew expired Startek RD</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body small">
                        <dl class="row mb-2">
                            <dt class="col-5">Order ID</dt>
                            <dd class="col-7" data-startek-renewal-order></dd>
                            <dt class="col-5">Serial number</dt>
                            <dd class="col-7" data-startek-renewal-serial></dd>
                            <dt class="col-5">RD validity</dt>
                            <dd class="col-7">
                                <span class="badge text-bg-danger">Expired</span>
                                <span data-startek-renewal-validity></span>
                            </dd>
                            <dt class="col-5">Plan</dt>
                            <dd class="col-7">
                                <select class="form-select form-select-sm" data-startek-renewal-plan aria-label="Renewal plan">
                                    ${planOptions}
                                </select>
                            </dd>
                            <dt class="col-5">Payable</dt>
                            <dd class="col-7" data-startek-renewal-payable></dd>
                            <dt class="col-5">ACPL wallet</dt>
                            <dd class="col-7" data-startek-renewal-wallet></dd>
                        </dl>
                        <div class="alert alert-danger py-2 mb-0 d-none" data-startek-renewal-error role="alert"></div>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" data-startek-renewal-cancel>Cancel</button>
                        <button type="button" class="btn btn-primary btn-sm" data-startek-renewal-confirm>Renew 1Y on ACPL &amp; Fill Ref</button>
                    </div>
                </div>
            </div>
        </div>
    `.trim();

    const modal = wrapper.firstElementChild;
    if (!(modal instanceof HTMLElement)) {
        throw new Error('Unable to build the Startek renewal confirmation.');
    }

    document.body.appendChild(modal);
    wireModal(modal);

    return modal;
};

const wireModal = (modal) => {
    if (modalEventsWired) {
        return;
    }

    modalEventsWired = true;

    modal.querySelector('[data-startek-renewal-plan]')?.addEventListener('change', async (event) => {
        const select = event.target;
        if (!(select instanceof HTMLSelectElement) || renewalInFlight || !activeRenewal) {
            return;
        }

        const plan = select.value;
        renewalInFlight = true;
        clearModalError(modal);
        setRenewalBusy(modal, true);

        try {
            const next = await activeRenewal.onPlanChange(plan);
            if (!next?.eligible) {
                const confirm = modal.querySelector('[data-startek-renewal-confirm]');
                if (confirm instanceof HTMLButtonElement) {
                    confirm.dataset.startekRenewalEligible = 'false';
                }
                showModalError(modal, next?.message || 'This plan is not eligible.');
                return;
            }

            activeRenewal.plan = next.plan || plan;
            paintQuote(modal, {
                plan: activeRenewal.plan,
                payable: next.payable,
                walletBefore: next.walletBefore,
                walletAfter: next.walletAfter,
            });
        } catch (error) {
            const confirm = modal.querySelector('[data-startek-renewal-confirm]');
            if (confirm instanceof HTMLButtonElement) {
                confirm.dataset.startekRenewalEligible = 'false';
            }
            showModalError(modal, error instanceof Error ? error.message : 'Startek renewal preview failed.');
        } finally {
            renewalInFlight = false;
            setRenewalBusy(modal, false);
        }
    });

    modal.querySelector('[data-startek-renewal-confirm]')?.addEventListener('click', async () => {
        if (renewalInFlight || !activeRenewal) {
            return;
        }

        renewalInFlight = true;
        clearModalError(modal);
        setRenewalBusy(modal, true);

        try {
            const outcome = await activeRenewal.onConfirm({ plan: activeRenewal.plan });
            if (!outcome?.ok) {
                showModalError(modal, outcome?.message || 'ACPL renewal did not complete.');
                return;
            }

            hideModal(modal);
        } catch (error) {
            showModalError(modal, error instanceof Error ? error.message : 'ACPL renewal did not complete.');
        } finally {
            renewalInFlight = false;
            setRenewalBusy(modal, false);
        }
    });
};

/**
 * Opens the compact Dashboard confirmation. Does not debit ACPL until the confirm button is clicked.
 */
export const presentStartekDeskRenewal = ({
    orderNumber,
    serial,
    validityDate,
    plan = '1Y',
    payable,
    walletBefore,
    walletAfter,
    onPlanChange,
    onConfirm,
}) => {
    const modal = ensureModal();
    activeRenewal = {
        plan,
        onPlanChange,
        onConfirm,
    };

    setText(modal, '[data-startek-renewal-order]', orderNumber || '—');
    setText(modal, '[data-startek-renewal-serial]', serial || '—');
    setText(modal, '[data-startek-renewal-validity]', validityDate || '—');
    paintQuote(modal, { plan, payable, walletBefore, walletAfter });
    clearModalError(modal);
    renewalInFlight = false;
    setRenewalBusy(modal, false);
    openModal(modal);
};
