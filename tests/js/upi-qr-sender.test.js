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
import { bindUpiQrSenderDocumentDelegation, initUpiQrSender } from '../../resources/js/upi-qr-sender';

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
                    <button type="button" id="upiQrCopyDetailsBtn">Copy UPI Details</button>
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