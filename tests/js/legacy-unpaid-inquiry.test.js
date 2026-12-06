import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import * as bootstrap from 'bootstrap';
import { initUniversalSearch } from '../../resources/js/universal-search';
import { resetDashboardSearchMode } from '../../resources/js/dashboard-search-mode';

describe('unpaid legacy order inquiry', () => {
    beforeEach(() => {
        resetDashboardSearchMode();
        vi.stubGlobal('fetch', vi.fn());
        window.history.replaceState({}, '', '/dashboard');
    });

    afterEach(() => {
        document.body.innerHTML = '';
        resetDashboardSearchMode();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('hides paid import and opens a prefilled inquiry case', async () => {
        const show = vi.fn();
        vi.spyOn(bootstrap.Modal, 'getOrCreateInstance').mockImplementation(() => ({
            show,
            hide: vi.fn(),
        }));

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-content">
                        <div data-dashboard-search-banner hidden>
                            <strong data-dashboard-search-banner-title>Search Results</strong>
                            <p data-dashboard-search-banner-message></p>
                        </div>
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
            </div>
            <div id="quickCreateModal">
                <h2 id="quickCreateModalLabel">Find Customer</h2>
                <form id="customerIntakeForm">
                    <input type="hidden" name="action" id="intake_action" value="new_contact">
                    <input type="hidden" name="legacy_order_id" id="intake_legacy_order_id" value="">
                    <input id="intake_phone" value="">
                    <div id="intake-step-search" class="intake-step"></div>
                    <div id="intake-step-new-contact" class="intake-step d-none">
                        <input type="hidden" name="phone" id="intake_new_contact_phone" value="">
                        <input type="hidden" name="email" id="intake_new_contact_email" value="">
                        <input type="hidden" name="serial_number" id="intake_new_contact_serial_number" value="">
                        <div data-intake-searched-contact class="d-none">
                            <div data-intake-searched-field="phone" class="d-none"><span data-intake-searched-value="phone"></span></div>
                            <div data-intake-searched-field="email" class="d-none"><span data-intake-searched-value="email"></span></div>
                            <div data-intake-searched-field="order_id" class="d-none"><span data-intake-searched-value="order_id"></span></div>
                            <div data-intake-searched-field="serial_number" class="d-none"><span data-intake-searched-value="serial_number"></span></div>
                        </div>
                        <input id="intake_customer_name" value="">
                        <input type="radio" name="intent" value="general_support" id="intent_general_support">
                        <input type="radio" name="intent" value="other" id="intent_other">
                    </div>
                    <div id="intake-step-details" class="intake-step d-none">
                        <textarea id="intake_notes"></textarea>
                    </div>
                    <button type="button" id="intake-search-button">Search Customer</button>
                    <button type="submit" id="intake-submit-button" class="d-none">Create Service Request</button>
                </form>
            </div>
        `;

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows: vi.fn(),
                restoreDashboard: vi.fn(),
            },
        });

        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 0,
                incident_ids: [],
                results: [],
                intake: {
                    classification: 'legacy',
                    requires_confirmation: true,
                    legacy_preview_complete: true,
                    legacy_preview: {
                        order_id: 'RD153099',
                        order_type: 'service',
                        order_type_label: 'Service Order',
                        customer_name: 'Unpaid Customer',
                        mobile: '9876543210',
                        email: 'unpaid@example.com',
                        product_model: 'MFS 110',
                        payment_status: 'FAILED',
                        payment_status_presentation: {
                            label: 'FAILED',
                            tone: 'failed',
                            icon: 'x',
                        },
                        blocks_paid_legacy_import: true,
                    },
                    parsed_query: {
                        phone: null,
                        order_id: 'RD153099',
                        serial_number: null,
                        email: null,
                    },
                },
            }),
        });

        document.getElementById('global-search-input').value = 'RD153099';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-dashboard-search-inquiry-action]')).not.toBeNull();
        });

        const card = document.querySelector('.dashboard-legacy-preview-card');
        expect(card?.textContent).toContain('Service Order');
        expect(card?.textContent).toContain('Payment Failed / Unpaid — Do not assign Ref. No. until payment is received');
        expect(card?.querySelector('[data-dashboard-search-intake-action]')).toBeNull();
        expect(card?.querySelector('[data-legacy-search-confirm-submit]')).toBeNull();

        document.querySelector('[data-dashboard-search-inquiry-action]')?.click();

        expect(show).toHaveBeenCalled();
        expect(document.getElementById('intake_action')?.value).toBe('new_contact');
        expect(document.getElementById('intake_legacy_order_id')?.value).toBe('');
        expect(document.getElementById('intake_customer_name')?.value).toBe('Unpaid Customer');
        expect(document.getElementById('intake_new_contact_phone')?.value).toBe('9876543210');
        expect(document.getElementById('intake_new_contact_email')?.value).toBe('unpaid@example.com');
        expect(document.getElementById('intake_notes')?.value).toBe('Failed/unpaid order RD153099');
        expect(document.getElementById('intent_general_support')?.checked).toBe(true);
        expect(document.getElementById('intake-step-new-contact')?.classList.contains('d-none')).toBe(false);
        expect(document.getElementById('intake-submit-button')?.classList.contains('d-none')).toBe(false);
    });
});
