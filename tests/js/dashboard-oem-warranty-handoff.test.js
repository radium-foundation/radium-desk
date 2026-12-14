import { describe, expect, it, vi } from 'vitest';
import {
    clearPendingOemDraftReview,
    DESK_OEM_WINDOW_MSG,
    getOemInlineCompletionContext,
    initDashboardOemWarrantyHandoff,
    markPendingOemDraftReview,
    OEM_DRAFT_NOT_RECOVERABLE_MESSAGE,
} from '../../resources/js/dashboard-oem-warranty-handoff';

describe('initDashboardOemWarrantyHandoff', () => {
    const mountDashboardPage = (enabled = false) => {
        document.body.innerHTML = `
            <div id="dashboard-page"
                data-dashboard-oem-handoff-enabled="${enabled ? '1' : '0'}"
                data-dashboard-oem-handoff-url="/dashboard/service-cases"></div>
        `;
    };

    it('surfaces extension unavailable errors via toast', () => {
        mountDashboardPage();
        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        document.dispatchEvent(new CustomEvent('radium:oem-handoff-status', {
            detail: { status: 'error', code: 'extension-unavailable' },
        }));

        expect(showToast).toHaveBeenCalledTimes(1);
        expect(showToast.mock.calls[0][0]).toContain('extension');
    });

    it('surfaces content-script HANDOFF_STATUS errors via window postMessage', () => {
        mountDashboardPage();
        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        window.dispatchEvent(new MessageEvent('message', {
            data: {
                type: DESK_OEM_WINDOW_MSG.HANDOFF_STATUS,
                status: 'error',
                code: 'timeout-awaiting-session',
            },
            origin: window.location.origin,
            source: window,
        }));

        expect(showToast).toHaveBeenCalledTimes(1);
        expect(showToast.mock.calls[0][0]).toContain('extension v0.3.9');
    });

    it('ignores successful handoff events', () => {
        mountDashboardPage();
        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        document.dispatchEvent(new CustomEvent('radium:oem-handoff-status', {
            detail: { status: 'ok', code: 'handoff-started' },
        }));

        expect(showToast).not.toHaveBeenCalled();
    });

    it('calls recover endpoint for visible mantra rows on init', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-42">
                    <td class="case-serial-cell">
                        <button data-oem-warranty-check data-incident-id="42" data-oem-vendor="mantra"></button>
                    </td>
                </tr>
            </table>
        `);

        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({ session: null }),
        });
        global.fetch = fetchMock;

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(fetchMock).toHaveBeenCalledWith(
            '/dashboard/service-cases/42/oem-handoff/recover',
            expect.objectContaining({
                credentials: 'same-origin',
            }),
        );
        expect(showToast).not.toHaveBeenCalled();
    });

    it('shows recovery guidance on 404 only when a draft was pending review', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-42">
                    <td class="case-serial-cell">
                        <button data-oem-warranty-check data-incident-id="42" data-oem-vendor="mantra"></button>
                    </td>
                </tr>
            </table>
        `);

        markPendingOemDraftReview(42);
        global.fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 404,
            json: async () => ({}),
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(showToast).toHaveBeenCalledWith(
            OEM_DRAFT_NOT_RECOVERABLE_MESSAGE,
            { variant: 'warning' },
        );
        clearPendingOemDraftReview(42);
    });

    it('does not show recovery guidance on 404 without pending draft', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-99">
                    <td class="case-serial-cell">
                        <button data-oem-warranty-check data-incident-id="99" data-oem-vendor="mantra"></button>
                    </td>
                </tr>
            </table>
        `);

        global.fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 404,
            json: async () => ({}),
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(showToast).not.toHaveBeenCalled();
    });

    it('does not show recovery guidance on server errors', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-42">
                    <td class="case-serial-cell">
                        <button data-oem-warranty-check data-incident-id="42" data-oem-vendor="mantra"></button>
                    </td>
                </tr>
            </table>
        `);

        markPendingOemDraftReview(42);
        global.fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 500,
            json: async () => ({}),
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(showToast).not.toHaveBeenCalled();
        clearPendingOemDraftReview(42);
    });

    it('starts session via window postMessage from the extension content script', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-42">
                    <td class="case-serial-cell">
                        <span class="dashboard-u-serial-value">SYN6419897</span>
                    </td>
                </tr>
            </table>
        `);

        const postCalls = [];
        const originalPost = window.postMessage.bind(window);
        window.postMessage = (...args) => {
            postCalls.push(args[0]);
            return originalPost(...args);
        };

        global.fetch = vi.fn(async (url, init) => {
            if (init?.method === 'POST' && String(url).includes('/oem-handoff/sessions')) {
                return {
                    ok: true,
                    json: async () => ({
                        handoff_token: 'tok-42',
                        session_public_id: 'sess-42',
                        mantra_capture_enabled: true,
                        result_capture_enabled: true,
                    }),
                };
            }

            return {
                ok: true,
                json: async () => ({ session: { status: 'pending' } }),
            };
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        window.dispatchEvent(new MessageEvent('message', {
            data: {
                type: DESK_OEM_WINDOW_MSG.HANDOFF_REQUEST,
                incident_id: 42,
                oem: 'mantra',
                serial: 'SYN6419897',
            },
            origin: window.location.origin,
            source: window,
        }));

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(postCalls.some((msg) => msg?.type === DESK_OEM_WINDOW_MSG.SESSION_PENDING)).toBe(true);
        expect(postCalls.some((msg) => msg?.type === DESK_OEM_WINDOW_MSG.SESSION_READY)).toBe(true);
        window.postMessage = originalPost;
    });

    it('registers inline REF completion context when a draft is recovered (no serial-column panel)', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-42">
                    <td class="case-serial-cell">
                        <button data-oem-warranty-check data-incident-id="42" data-oem-vendor="mantra"></button>
                    </td>
                </tr>
            </table>
        `);

        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({
                session: {
                    public_id: 'sess-42',
                    status: 'draft_ready',
                    status_label: 'Awaiting administrator review',
                    draft: {
                        oem: 'mantra',
                        outcome: 'found',
                        serial_number: 'SYN6419897',
                        model: 'MFS 110',
                        warranty_expiry_date: '2027-01-15',
                        rd_expiry_date: '2026-06-01',
                    },
                },
            }),
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(document.querySelector('[data-oem-results-panel="42"]')).toBeNull();
        expect(getOemInlineCompletionContext(42)).toMatchObject({
            sessionPublicId: 'sess-42',
            proposedRdExpiryYmd: '2026-06-01',
        });
        expect(showToast).toHaveBeenCalledWith(
            expect.stringContaining('OEM RD expiry captured'),
            { variant: 'info' },
        );
    });

    it('handles Startek icon clicks in capture phase without extension handoff selector', async () => {
        mountDashboardPage(true);
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-77">
                    <td class="case-serial-cell">
                        <span class="dashboard-u-serial-value">M240327686</span>
                        <button data-startek-oem-check data-incident-id="77" data-oem-vendor="startek" data-serial="M240327686"></button>
                    </td>
                    <td class="transaction-id-cell" data-inline-transaction="true" data-incident-id="77">
                        <button type="button" class="transaction-cell-trigger"></button>
                        <div class="transaction-inline-editor d-none">
                            <input type="text" class="transaction-inline-input" value="">
                        </div>
                    </td>
                </tr>
            </table>
        `);

        const extensionSpy = vi.fn((event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }
            if (target.closest('[data-oem-warranty-check]')) {
                extensionSpy.seenExtensionSelector = true;
            }
        });
        extensionSpy.seenExtensionSelector = false;
        document.addEventListener('click', extensionSpy, true);

        global.fetch = vi.fn(async (url, init) => {
            if (init?.method === 'POST' && String(url).includes('/oem-handoff/sessions') && !String(url).includes('/draft')) {
                return {
                    ok: true,
                    json: async () => ({
                        handoff_token: 'tok-77',
                        session_public_id: 'sess-77',
                        startek_capture_enabled: true,
                    }),
                };
            }

            if (init?.method === 'POST' && String(url) === '/oem/startek/lookup') {
                return {
                    ok: true,
                    json: async () => ({
                        enabled: true,
                        device: {
                            serial: 'M240327686',
                            validity_date: '2028-01-27',
                            warranty_date: '2028-01-27',
                            firmware: '1.0.0',
                            is_blocked: false,
                        },
                    }),
                };
            }

            if (init?.method === 'POST' && String(url).includes('/draft')) {
                return {
                    ok: true,
                    json: async () => ({
                        session: {
                            public_id: 'sess-77',
                            status: 'draft_ready',
                            draft: {
                                oem: 'startek',
                                outcome: 'found',
                                serial_number: 'M240327686',
                                rd_expiry_date: '2028-01-27',
                            },
                        },
                    }),
                };
            }

            return { ok: true, json: async () => ({}) };
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        const trigger = document.querySelector('[data-startek-oem-check]');
        trigger.click();

        await vi.waitFor(() => {
            expect(global.fetch).toHaveBeenCalledWith(
                '/oem/startek/lookup',
                expect.objectContaining({ method: 'POST' }),
            );
        });

        expect(extensionSpy.seenExtensionSelector).toBe(false);
        expect(showToast).toHaveBeenCalledWith(
            'Startek RD active through 2028-01-27. AW- ref is ready (₹0 ACPL charge).',
            { variant: 'success' },
        );
        expect(global.fetch.mock.calls.some((call) => String(call[0]).includes('/oem/startek/renew'))).toBe(false);
        expect(document.querySelector('.transaction-inline-input').value).toBe('AW-27-01-2028');

        document.removeEventListener('click', extensionSpy, true);
    });

    it('asks for confirmation before debiting an expired Startek RD and fills the ACPL reference', async () => {
        mountDashboardPage(true);
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-91" data-order-number="RDS11760">
                    <td class="case-serial-cell">
                        <span class="dashboard-u-serial-value">M240303437</span>
                        <button data-startek-oem-check data-incident-id="91" data-oem-vendor="startek" data-serial="M240303437" data-order-number="RDS11760"></button>
                    </td>
                    <td class="transaction-id-cell" data-inline-transaction="true" data-incident-id="91">
                        <button type="button" class="transaction-cell-trigger"></button>
                        <div class="transaction-inline-editor d-none">
                            <input type="text" class="transaction-inline-input" value="">
                        </div>
                    </td>
                </tr>
            </table>
        `);

        global.fetch = vi.fn(async (url, init) => {
            const target = String(url);
            if (init?.method === 'POST' && target.includes('/oem-handoff/sessions') && !target.includes('/draft') && !target.includes('/startek-renewal')) {
                return {
                    ok: true,
                    json: async () => ({
                        handoff_token: 'tok-91-handoff-token-value-0000000000000000',
                        session_public_id: 'sess-91',
                        startek_capture_enabled: true,
                    }),
                };
            }

            if (init?.method === 'POST' && target === '/oem/startek/lookup') {
                return {
                    ok: true,
                    json: async () => ({
                        enabled: true,
                        device: {
                            serial: 'M240303437',
                            validity_date: '2020-01-01',
                            warranty_date: '2025-01-01',
                            is_blocked: false,
                        },
                    }),
                };
            }

            if (init?.method === 'POST' && target.includes('/draft')) {
                return {
                    ok: true,
                    json: async () => ({
                        session: {
                            public_id: 'sess-91',
                            status: 'draft_ready',
                            draft: {
                                oem: 'startek',
                                rd_expiry_date: '2020-01-01',
                            },
                        },
                    }),
                };
            }

            if (init?.method === 'POST' && target === '/oem/startek/renew-preview') {
                return {
                    ok: true,
                    json: async () => ({
                        enabled: true,
                        renewal_enabled: true,
                        result: {
                            renewal_allowed: true,
                            preview_token: 'preview-token',
                            total_payable: 200.6,
                            wallet_before: 36830.8,
                            wallet_after: 36630.2,
                            plan: '1Y',
                        },
                    }),
                };
            }

            if (init?.method === 'POST' && target === '/oem/startek/renew') {
                return {
                    ok: true,
                    json: async () => ({
                        result: {
                            status: 'renewed',
                            oem_reference: '1787703',
                            new_validity_date: '2027-12-14',
                            message: 'SUBSCRIPTION DONE SUCCESSFULLY. REFRENCE NO : 1787703.',
                        },
                    }),
                };
            }

            if (init?.method === 'POST' && target.includes('/startek-renewal')) {
                return {
                    ok: true,
                    json: async () => ({
                        session: {
                            public_id: 'sess-91',
                            status: 'draft_ready',
                            draft: {
                                oem: 'startek',
                                rd_expiry_date: '2027-12-14',
                                new_validity_date: '2027-12-14',
                                oem_reference: '1787703',
                                service_reference_source: 'acpl_oem_reference',
                            },
                        },
                    }),
                };
            }

            return { ok: true, json: async () => ({}) };
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);
        document.querySelector('[data-startek-oem-check]').click();

        await vi.waitFor(() => {
            expect(document.querySelector('[data-startek-renewal-confirm]')).not.toBeNull();
        });

        expect(global.fetch.mock.calls.some((call) => String(call[0]) === '/oem/startek/renew')).toBe(false);
        const previewCall = global.fetch.mock.calls.find((call) => String(call[0]) === '/oem/startek/renew-preview');
        expect(JSON.parse(previewCall[1].body)).toMatchObject({
            serial_number: 'M240303437',
            plan: '1Y',
            order_reference: 'RDS11760',
        });
        expect(document.querySelector('[data-startek-renewal-confirm]').textContent).toBe('Renew 1Y on ACPL & Fill Ref');
        expect(document.querySelector('[data-startek-renewal-validity]').textContent).toBe('2020-01-01');
        expect(document.querySelector('.badge').textContent).toBe('Expired');

        document.querySelector('[data-startek-renewal-confirm]').click();

        await vi.waitFor(() => {
            expect(document.querySelector('.transaction-inline-input').value).toBe('1787703');
        });

        expect(showToast).toHaveBeenCalledWith(
            'Renewed through 2027-12-14 · ACPL Ref: 1787703',
            { variant: 'success' },
        );
        expect(document.querySelector('.transaction-inline-input').value).not.toMatch(/^AW-/);
    });

    it('stops without a modal when an expired Startek preview is not eligible', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-92">
                    <td class="case-serial-cell">
                        <button data-startek-oem-check data-incident-id="92" data-oem-vendor="startek" data-serial="M240303437" data-order-number="RDS11760"></button>
                    </td>
                </tr>
            </table>
        `);

        global.fetch = vi.fn(async (url, init) => {
            const target = String(url);
            if (init?.method === 'POST' && target.includes('/oem-handoff/sessions') && !target.includes('/draft')) {
                return {
                    ok: true,
                    json: async () => ({
                        handoff_token: 'tok-92-handoff-token-value-0000000000000000',
                        session_public_id: 'sess-92',
                        startek_capture_enabled: true,
                    }),
                };
            }
            if (target === '/oem/startek/lookup') {
                return {
                    ok: true,
                    json: async () => ({
                        enabled: true,
                        device: { serial: 'M240303437', validity_date: '2020-01-01', is_blocked: false },
                    }),
                };
            }
            if (target.includes('/draft')) {
                return {
                    ok: true,
                    json: async () => ({
                        session: { public_id: 'sess-92', status: 'draft_ready', draft: { oem: 'startek', rd_expiry_date: '2020-01-01' } },
                    }),
                };
            }
            if (target === '/oem/startek/renew-preview') {
                return {
                    ok: true,
                    json: async () => ({
                        enabled: true,
                        renewal_enabled: false,
                        message: 'Startek ACPL RD service renewal is disabled.',
                        result: { renewal_allowed: true, preview_token: 'should-not-open' },
                    }),
                };
            }
            return { ok: true, json: async () => ({}) };
        });

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);
        document.querySelector('[data-startek-oem-check]').click();

        await vi.waitFor(() => {
            expect(showToast).toHaveBeenCalledWith(
                'Startek ACPL RD service renewal is disabled.',
                { variant: 'warning' },
            );
        });

        expect(document.getElementById('startek-desk-renewal-modal')).toBeNull();
        expect(global.fetch.mock.calls.some((call) => String(call[0]) === '/oem/startek/renew')).toBe(false);
    });

    it('recovers Startek draft rows via data-startek-oem-check on init', async () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table>
                <tr id="service-case-row-88">
                    <td class="case-serial-cell">
                        <button data-startek-oem-check data-incident-id="88" data-oem-vendor="startek" data-serial="M240327686"></button>
                    </td>
                </tr>
            </table>
        `);

        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({ session: null }),
        });
        global.fetch = fetchMock;

        const showToast = vi.fn();
        initDashboardOemWarrantyHandoff(showToast);

        await new Promise((resolve) => {
            setTimeout(resolve, 0);
        });

        expect(fetchMock).toHaveBeenCalledWith(
            '/dashboard/service-cases/88/oem-handoff/recover',
            expect.objectContaining({ credentials: 'same-origin' }),
        );
    });

    it('rejects OEM draft postMessage when handoff token does not match active session', () => {
        mountDashboardPage(true);
        document.body.insertAdjacentHTML('beforeend', `
            <table><tr id="service-case-row-42"><td class="case-serial-cell"></td></tr></table>
        `);

        const showToast = vi.fn();
        const fetchMock = vi.fn();
        global.fetch = fetchMock;

        initDashboardOemWarrantyHandoff(showToast);

        window.dispatchEvent(new MessageEvent('message', {
            data: {
                type: 'RADESK_OEM_HANDOFF_DRAFT',
                incident_id: 42,
                handoff_token: 'known-token',
                outcome: 'found',
                rows: [],
            },
            origin: window.location.origin,
            source: window,
        }));

        expect(showToast).toHaveBeenCalledWith(
            'OEM result rejected (session mismatch).',
            { variant: 'danger' },
        );
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
