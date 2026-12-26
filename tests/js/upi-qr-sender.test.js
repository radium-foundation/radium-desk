import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const modalShow = vi.fn();

vi.mock('../../resources/js/core/toast', () => ({
    showAppToast: vi.fn(),
}));

vi.mock('bootstrap', () => ({
    Modal: {
        getOrCreateInstance: vi.fn(() => ({ show: modalShow })),
    },
}));

import { showAppToast } from '../../resources/js/core/toast';
import { Modal } from 'bootstrap';
import {
    bindUpiQrSenderDocumentDelegation,
    buildCustomerPaymentMessage,
    initUpiQrSender,
    normalizePhoneDigits,
    openUpiQrSenderModal,
} from '../../resources/js/upi-qr-sender';

const mountModal = () => {
    document.body.innerHTML = `
        <meta name="csrf-token" content="test-csrf">
        <button type="button"
                data-upi-qr-open
                data-upi-qr-name="Ada Lovelace"
                data-upi-qr-phone="9876543210"
                data-upi-qr-order="42">
            Send UPI QR
        </button>
        <div class="modal fade" id="upiQrSenderModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form id="upiQrSenderForm">
                        <input id="upiQrCustomerName">
                        <input id="upiQrCustomerPhone">
                        <input id="upiQrOrderId">
                        <input id="upiQrAmount" value="100">
                        <select id="upiQrBankAccount"></select>
                        <input id="upiQrNote">
                        <div id="upiQrSenderError" class="d-none"></div>
                        <div id="upiQrRecentRequests" hidden></div>
                    </form>
                    <button type="button" id="upiQrSendWhatsAppBtn">Send on WhatsApp</button>
                    <button type="button" id="upiQrDownloadBtn">Download QR PNG</button>
                    <button type="button" id="upiQrCopyDetailsBtn">Copy Message</button>
                </div>
            </div>
        </div>
    `;
};

describe('upi qr sender modal', () => {
    beforeEach(() => {
        modalShow.mockClear();
        Modal.getOrCreateInstance.mockClear();
        showAppToast.mockClear();
        delete window.bootstrap;
        global.fetch = vi.fn(async (url) => {
            if (String(url).includes('/upi/payment-requests/recent')) {
                return {
                    ok: true,
                    json: async () => ({
                        accounts: [{ id: 1, label: 'HDFC · Phil' }],
                        default_account_id: 1,
                        requests: [],
                    }),
                };
            }

            return { ok: false, json: async () => ({}) };
        });
    });

    afterEach(() => {
        document.body.innerHTML = '';
        delete document.documentElement.dataset.upiQrDocBound;
    });

    it('opens #upiQrSenderModal when a stopPropagation panel wraps the trigger', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="test-csrf">
            <div class="customer-360-drawer-panel">
                <button type="button"
                        data-upi-qr-open
                        data-upi-qr-name="Grace Hopper"
                        data-upi-qr-phone="9123456789">
                    Send UPI QR
                </button>
            </div>
            <div class="modal fade" id="upiQrSenderModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form id="upiQrSenderForm">
                            <input id="upiQrCustomerName">
                            <input id="upiQrCustomerPhone">
                            <input id="upiQrOrderId">
                            <input id="upiQrAmount" value="100">
                            <select id="upiQrBankAccount"></select>
                            <input id="upiQrNote">
                        </form>
                    </div>
                </div>
            </div>
        `;

        document.querySelector('.customer-360-drawer-panel').addEventListener('click', (event) => {
            if (event.target.closest('[data-workspace-trigger]')) {
                return;
            }

            event.stopPropagation();
        });

        bindUpiQrSenderDocumentDelegation();
        initUpiQrSender();

        document.querySelector('[data-upi-qr-open]').click();
        await vi.waitFor(() => {
            expect(modalShow).toHaveBeenCalled();
        });

        expect(Modal.getOrCreateInstance).toHaveBeenCalled();
        expect(document.getElementById('upiQrCustomerName').value).toBe('Grace Hopper');
    });

    it('opens #upiQrSenderModal via bootstrap.Modal when window.bootstrap is undefined', async () => {
        mountModal();
        bindUpiQrSenderDocumentDelegation();
        initUpiQrSender();

        document.querySelector('[data-upi-qr-open]').click();
        await vi.waitFor(() => {
            expect(Modal.getOrCreateInstance).toHaveBeenCalled();
        });

        expect(modalShow).toHaveBeenCalled();
        expect(document.getElementById('upiQrSenderModal').parentElement).toBe(document.body);
        expect(document.getElementById('upiQrSenderModal').style.zIndex).toBe('1095');
        expect(document.getElementById('upiQrCustomerName').value).toBe('Ada Lovelace');
        expect(document.getElementById('upiQrCustomerPhone').value).toBe('9876543210');
        expect(document.getElementById('upiQrOrderId').value).toBe('42');
    });

    it('keeps Download and Copy buttons enabled after open', async () => {
        mountModal();
        bindUpiQrSenderDocumentDelegation();
        initUpiQrSender();

        document.querySelector('[data-upi-qr-open]').click();
        await vi.waitFor(() => {
            expect(modalShow).toHaveBeenCalled();
        });

        const downloadBtn = document.getElementById('upiQrDownloadBtn');
        const copyBtn = document.getElementById('upiQrCopyDetailsBtn');
        expect(downloadBtn.disabled).toBe(false);
        expect(copyBtn.disabled).toBe(false);
    });

    it('blocks copy when phone and amount are invalid', async () => {
        mountModal();
        window.__deskUpiAccounts = {
            accounts: [{ id: 1, label: 'HDFC · Phil (•••• 4343)' }],
            default_account_id: 1,
        };
        bindUpiQrSenderDocumentDelegation();
        initUpiQrSender();

        document.getElementById('upiQrCustomerPhone').value = '123';
        document.getElementById('upiQrAmount').value = '';

        document.getElementById('upiQrCopyDetailsBtn').click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(document.getElementById('upiQrSenderError').textContent).toContain('10-digit');
    });

    it('buildCustomerPaymentMessage includes order line when order id is set', () => {
        const text = buildCustomerPaymentMessage({
            customerName: 'Ravi',
            amount: '499.50',
            orderId: 'RA3506774',
            vpa: 'radium@upi',
            payeeName: 'Phil Technologies',
            publicRef: 'UPI-TEST-REF',
        });

        expect(text).toContain('Hi Ravi,');
        expect(text).toContain('Please complete your payment of Rs 499.50 for Order RA3506774:');
        expect(text).toContain('UPI ID: radium@upi');
        expect(text).toContain('Payee: Phil Technologies');
        expect(text).toContain('Reference: UPI-TEST-REF');
        expect(text).toContain('— Radium Box');
    });

    it('buildCustomerPaymentMessage omits order clause when order id is blank', () => {
        const text = buildCustomerPaymentMessage({
            amount: '100.00',
            vpa: '8434384343@upi',
            publicRef: 'UPI-TEST',
        });

        expect(text).toContain('Hi,');
        expect(text).toContain('Please complete your payment of Rs 100.00:');
        expect(text).not.toContain('for Order');
        expect(text).toContain('Payee: Phil Technologies (P) Limited');
    });

    it('copies customer payment message and toasts on success', async () => {
        mountModal();
        window.__deskUpiAccounts = {
            accounts: [{ id: 1, label: 'IndusInd Bank · radium@upi (Primary)' }],
            default_account_id: 1,
        };
        bindUpiQrSenderDocumentDelegation();
        initUpiQrSender();

        const accountSelect = document.getElementById('upiQrBankAccount');
        accountSelect.innerHTML = '<option value="1" selected>IndusInd Bank · radium@upi (Primary)</option>';

        document.getElementById('upiQrCustomerName').value = 'Ada Lovelace';
        document.getElementById('upiQrCustomerPhone').value = '9876543210';
        document.getElementById('upiQrOrderId').value = 'RA42';
        document.getElementById('upiQrAmount').value = '250';

        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });

        global.fetch = vi.fn(async (url, options) => {
            if (String(url).includes('/upi/payment-requests/recent')) {
                return {
                    ok: true,
                    headers: { get: () => 'application/json' },
                    json: async () => ({
                        accounts: [{ id: 1, label: 'IndusInd Bank · radium@upi (Primary)' }],
                        default_account_id: 1,
                        requests: [],
                    }),
                };
            }

            if (String(url) === '/upi/payment-requests' && options?.method === 'POST') {
                return {
                    ok: true,
                    headers: { get: () => 'application/json' },
                    json: async () => ({
                        request: {
                            amount: '250.00',
                            vpa: 'radium@upi',
                            payee_name: 'Phil Technologies',
                            public_ref: 'UPI-COPY-TEST',
                            download_url: '/upi/payment-requests/1/qr',
                        },
                    }),
                };
            }

            return { ok: false, json: async () => ({}) };
        });

        document.getElementById('upiQrCopyDetailsBtn').click();
        await vi.waitFor(() => {
            expect(writeText).toHaveBeenCalled();
        });

        expect(writeText.mock.calls[0][0]).toContain('for Order RA42:');
        expect(showAppToast).toHaveBeenCalledWith('Payment message copied.', { variant: 'success' });
    });

    it('normalizePhoneDigits strips country code from 12-digit Indian numbers', () => {
        expect(normalizePhoneDigits('919031487442')).toBe('9031487442');
        expect(normalizePhoneDigits('+91 90314 87442')).toBe('9031487442');
    });

    it('openModal with blank phone does not fetch recent payment requests', async () => {
        mountModal();
        window.__deskUpiAccounts = {
            accounts: [{ id: 1, label: 'HDFC · Phil' }],
            default_account_id: 1,
        };
        global.fetch = vi.fn();

        openUpiQrSenderModal({ name: '', phone: '', orderId: '' });

        await vi.waitFor(() => {
            expect(modalShow).toHaveBeenCalled();
        });

        expect(global.fetch).not.toHaveBeenCalled();
        expect(document.getElementById('upiQrCustomerPhone').value).toBe('');
    });

    it('openModal prefills 10-digit phone after normalizing 91 prefix', async () => {
        mountModal();
        window.__deskUpiAccounts = {
            accounts: [{ id: 1, label: 'HDFC · Phil' }],
            default_account_id: 1,
        };

        openUpiQrSenderModal({ name: 'Test', phone: '919031487442', orderId: '' });

        await vi.waitFor(() => {
            expect(modalShow).toHaveBeenCalled();
        });

        expect(document.getElementById('upiQrCustomerPhone').value).toBe('9031487442');
        expect(global.fetch).toHaveBeenCalledWith(
            expect.stringContaining('/upi/payment-requests/recent'),
            expect.anything(),
        );
    });

    it('toasts when the modal element is missing', () => {
        document.body.innerHTML = '<button type="button" data-upi-qr-open>Send</button>';
        bindUpiQrSenderDocumentDelegation();
        initUpiQrSender();

        document.querySelector('[data-upi-qr-open]').click();

        expect(showAppToast).toHaveBeenCalledWith(
            expect.stringContaining('missing'),
            expect.objectContaining({ variant: 'danger' }),
        );
        expect(Modal.getOrCreateInstance).not.toHaveBeenCalled();
    });
});