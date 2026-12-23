import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    initUniversalSearch,
    resolveOpenableSearchIncidentId,
    resolveUniqueExactOrderIdIncidentId,
} from '../../resources/js/universal-search';
import { resetDashboardSearchMode } from '../../resources/js/dashboard-search-mode';

describe('initUniversalSearch', () => {
    const originalLocation = window.location;

    beforeEach(() => {
        resetDashboardSearchMode();
        vi.stubGlobal('fetch', vi.fn());
        window.history.replaceState({}, '', '/');
    });

    afterEach(() => {
        document.body.innerHTML = '';
        resetDashboardSearchMode();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        window.history.replaceState({}, '', originalLocation.href);
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: originalLocation,
        });
    });

    it('bootstraps search from dashboard q query parameter on init', async () => {
        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 1,
                incident_ids: [42],
                results: [{ incident_id: 42 }],
            }),
        }).mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                service_cases_empty: false,
                rows: [{
                    incident_id: 42,
                    html: '<tr id="service-case-row-42" data-incident-id="42"><td><a class="case-reference-link">SC03587</a></td><td>RD3437143</td></tr>',
                }],
            }),
        });

        window.history.replaceState({}, '', '/dashboard?q=RD3437143');

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search">
                <span data-universal-search-control>
                    <span data-universal-search-icon"><i class="bi bi-search"></i></span>
                </span>
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div class="dashboard-search-banner d-none"
                         data-dashboard-search-banner
                         hidden>
                        <strong data-dashboard-search-banner-title>Search Results</strong>
                        <p data-dashboard-search-banner-message></p>
                        <button type="button" data-dashboard-search-clear>Clear Search</button>
                    </div>
                    <div id="dashboard-service-cases-scroll">
                        <table>
                            <thead><tr><th>Ref</th><th>Order</th></tr></thead>
                            <tbody id="dashboard-service-cases-body">
                                <tr id="service-case-row-10" data-incident-id="10">
                                    <td><a class="case-reference-link">SC00010</a></td>
                                    <td>RD-LOCAL-010</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        `;

        const applyRows = vi.fn();

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows,
                restoreDashboard: vi.fn(),
            },
        });

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledWith(
                '/search?q=RD3437143',
                expect.any(Object),
            );
        });

        await vi.waitFor(() => {
            expect(applyRows).toHaveBeenCalled();
        });

        expect(document.getElementById('global-search-input')?.value).toBe('RD3437143');
    });

    it('redirects to dashboard search when dashboard integration is unavailable', () => {
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: { assign },
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <span data-universal-search-control>
                    <span data-universal-search-icon"><i class="bi bi-search"></i></span>
                </span>
                <input id="global-search-input" type="search" value="">
            </form>
        `;

        initUniversalSearch();

        document.getElementById('global-search-input').value = 'RD3434509';

        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        expect(fetch).not.toHaveBeenCalled();
        expect(assign).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/dashboard?workspace=my_work&q=RD3434509');
    });

    it('routes a hardware workspace search to the service-case workspace once', () => {
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '?workspace=hardware',
                href: 'http://localhost/dashboard?workspace=hardware',
                origin: 'http://localhost',
                pathname: '/dashboard',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <span data-universal-search-control>
                    <span data-universal-search-icon><i class="bi bi-search"></i></span>
                </span>
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card" data-operation-queue="hardware">
                    <form>
                        <input type="hidden" name="workspace" value="hardware">
                        <input id="hardware-quick-filter-input" name="q" value="" data-hardware-quick-filter-input>
                    </form>
                </div>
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

        document.getElementById('global-search-input').value = 'RD153045';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        expect(fetch).not.toHaveBeenCalled();
        expect(assign).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/dashboard?workspace=my_work&q=RD153045');
        expect(document.querySelector('[data-universal-search-icon] .spinner-border')).toBeNull();
        expect(document.getElementById('hardware-quick-filter-input')).not.toBeNull();
        expect(document.querySelector('input[name="workspace"]')?.value).toBe('hardware');
    });

    it('runs search on Enter when dashboard integration is provided', async () => {
        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-scroll">
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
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
            }),
        });

        document.getElementById('global-search-input').value = 'D';
        document.getElementById('global-search-input')?.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
        );

        await Promise.resolve();
        await Promise.resolve();

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch).toHaveBeenCalledWith(
            '/search?q=D',
            expect.any(Object),
        );
    });

    it('debounces live search input before fetching', async () => {
        vi.useFakeTimers();

        fetch.mockResolvedValue({
            ok: true,
            json: async () => ({
                match_count: 0,
                incident_ids: [],
                results: [],
            }),
        });

        document.body.innerHTML = `
            <form data-universal-search-form
                  data-search-url="/search"
                  data-universal-search-debounce-ms="400"
                  data-universal-search-min-length="3">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-scroll">
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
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

        const input = document.getElementById('global-search-input');
        input.value = 'RD12';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        expect(fetch).not.toHaveBeenCalled();

        input.value = 'RD123';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        expect(fetch).not.toHaveBeenCalled();

        input.value = 'RD1234';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        await vi.advanceTimersByTimeAsync(399);
        expect(fetch).not.toHaveBeenCalled();

        input.value = 'RD12345';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        await vi.advanceTimersByTimeAsync(400);
        expect(fetch).toHaveBeenCalledTimes(1);

        vi.useRealTimers();
    });

    const mountDashboardSearch = () => {
        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search">
                <span data-universal-search-control>
                    <span data-universal-search-icon><i class="bi bi-search"></i></span>
                </span>
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div class="dashboard-search-banner d-none"
                         data-dashboard-search-banner
                         hidden>
                        <strong data-dashboard-search-banner-title>Search Results</strong>
                        <p data-dashboard-search-banner-message></p>
                        <button type="button" data-dashboard-search-clear>Clear Search</button>
                    </div>
                    <div id="dashboard-service-cases-scroll">
                        <table>
                            <thead><tr><th>Ref</th></tr></thead>
                            <tbody id="dashboard-service-cases-body">
                                <tr id="service-case-row-10"><td>Existing case</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        `;
    };

    it('renders statutory invoices without the create service request fallback', async () => {
        mountDashboardSearch();

        const applyRows = vi.fn();
        const restoreDashboard = vi.fn();

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows,
                restoreDashboard,
                onRowsUpdated: vi.fn(),
            },
        });

        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 1,
                incident_ids: [],
                intake: { classification: 'new_contact' },
                historical: {
                    query: 'INV-0767652',
                    url: '/finance/invoices/historical?q=INV-0767652',
                    kind: 'invoice',
                },
                results: [{
                    type: 'statutory_invoice',
                    entity_id: 12,
                    invoice_number: 'INV-0767652',
                    document_type_label: 'Tax Invoice',
                    status_label: 'Issued',
                    customer_name: 'Acme <img src=x onerror=alert(1)>',
                    source_reference: 'SVC-680',
                    issued_at_display: '28 Oct 2026',
                    total_formatted: '₹1,12,100.00',
                    url: '/finance/invoices/12',
                }],
            }),
        });

        document.getElementById('global-search-input').value = 'INV-0767652';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-dashboard-search-statutory-invoices]')).not.toBeNull();
        });

        const panel = document.querySelector('[data-dashboard-search-statutory-invoices]');
        expect(panel?.querySelector('img')).toBeNull();
        expect(panel?.textContent).toContain('INV-0767652');
        expect(panel?.textContent).toContain('Tax Invoice · Issued');
        expect(panel?.textContent).toContain('Acme <img src=x onerror=alert(1)>');
        expect(panel?.textContent).toContain('SVC-680');
        expect(panel?.textContent).toContain('28 Oct 2026');
        expect(panel?.textContent).toContain('₹1,12,100.00');
        expect(panel?.querySelector('a')?.textContent).toBe('Open Invoice');
        expect(panel?.querySelector('a')?.getAttribute('href')).toBe('/finance/invoices/12');
        expect(document.querySelector('[data-dashboard-search-banner-message]')?.textContent)
            .toBe('Showing 1 statutory invoice for INV-0767652');
        expect(document.body.textContent).not.toContain('No existing record — create new service request');
        expect(document.body.textContent).not.toContain('Create Service Request');
        expect(document.querySelector('[data-dashboard-search-intake-fallback]')).toBeNull();
        expect(document.querySelector('[data-dashboard-search-historical-fallback]')).toBeNull();
        expect(applyRows).toHaveBeenCalledWith([], { serviceCasesEmpty: false });

        document.querySelector('[data-dashboard-search-clear]')?.dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-dashboard-search-statutory-invoices]')).toBeNull();
        });
        expect(restoreDashboard).toHaveBeenCalled();
        expect(document.querySelector('[data-dashboard-search-banner]')?.hidden).toBe(true);
    });

    it('does not reload the same URL when a hardware-default search has no service-case mount', () => {
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '?q=rdp',
                href: 'http://localhost/dashboard?q=rdp',
                origin: 'http://localhost',
                pathname: '/dashboard',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div id="dashboard-hardware-workspace" data-hardware-workspace></div>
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

        expect(assign).not.toHaveBeenCalled();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('redirects a hardware queue search to the service-case workspace once', () => {
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '?hw_filter=needs_action&hw_scope=active&hw_per_page=25',
                href: 'http://localhost/dashboard?hw_filter=needs_action&hw_scope=active&hw_per_page=25',
                origin: 'http://localhost',
                pathname: '/dashboard',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div id="dashboard-hardware-workspace" data-hardware-workspace></div>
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

        document.getElementById('global-search-input').value = 'rdp';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        expect(fetch).not.toHaveBeenCalled();
        expect(assign).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/dashboard?workspace=my_work&q=rdp');
    });

    it('searches in place on the service-case workspace', async () => {
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '?workspace=my_work',
                href: 'http://localhost/dashboard?workspace=my_work',
                origin: 'http://localhost',
                pathname: '/dashboard',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-content">
                        <table>
                            <tbody id="dashboard-service-cases-body"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        `;

        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 0,
                incident_ids: [],
                results: [],
            }),
        });

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows: vi.fn(),
                restoreDashboard: vi.fn(),
            },
        });

        document.getElementById('global-search-input').value = 'rdp';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledWith('/search?q=rdp', expect.any(Object));
        });
        expect(assign).not.toHaveBeenCalled();
    });

    it('does not assign when the dashboard search URL is already current', () => {
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '?q=rdp&workspace=my_work',
                href: 'http://localhost/dashboard?q=rdp&workspace=my_work',
                origin: 'http://localhost',
                pathname: '/dashboard',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search" data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page"></div>
        `;

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows: vi.fn(),
                restoreDashboard: vi.fn(),
            },
        });

        document.getElementById('global-search-input').value = 'rdp';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        expect(assign).not.toHaveBeenCalled();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('resolveUniqueExactOrderIdIncidentId returns one incident for a unique exact order id', () => {
        const incidentId = resolveUniqueExactOrderIdIncidentId([
            { type: 'service_case', incident_id: 1, order_id: 'RD34757' },
            { type: 'service_case', incident_id: 2, order_id: 'RD3475715' },
            { type: 'service_case', incident_id: 3, order_id: 'RD3475785' },
        ], 'rd34757');

        expect(incidentId).toBe(1);
    });

    it('resolveUniqueExactOrderIdIncidentId is null when multiple incidents share the exact order id', () => {
        const incidentId = resolveUniqueExactOrderIdIncidentId([
            { type: 'service_case', incident_id: 10, order_id: 'RD3475715' },
            { type: 'service_case', incident_id: 11, order_id: 'RD3475715' },
            { type: 'service_case', incident_id: 12, order_id: 'RD34757150' },
        ], 'RD3475715');

        expect(incidentId).toBeNull();
    });

    it('auto-opens Customer 360 when search has a unique exact order id among prefix matches', async () => {
        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 3,
                incident_ids: [1, 2, 3],
                results: [
                    { type: 'service_case', incident_id: 1, order_id: 'RD34757' },
                    { type: 'service_case', incident_id: 2, order_id: 'RD3475715' },
                    { type: 'service_case', incident_id: 3, order_id: 'RD3475785' },
                ],
            }),
        }).mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                service_cases_empty: false,
                rows: [
                    {
                        incident_id: 1,
                        html: '<tr id="service-case-row-1" data-incident-id="1" data-customer-360-label="SC00001"><td><a class="case-reference-link">SC00001</a></td><td>RD34757</td></tr>',
                    },
                    {
                        incident_id: 2,
                        html: '<tr id="service-case-row-2" data-incident-id="2"><td><a class="case-reference-link">SC00002</a></td><td>RD3475715</td></tr>',
                    },
                    {
                        incident_id: 3,
                        html: '<tr id="service-case-row-3" data-incident-id="3"><td><a class="case-reference-link">SC00003</a></td><td>RD3475785</td></tr>',
                    },
                ],
            }),
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-scroll">
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
            </div>
        `;

        const openDrawer = vi.fn();
        const applyRows = vi.fn((rows) => {
            const tbody = document.getElementById('dashboard-service-cases-body');

            rows.forEach((row) => {
                tbody?.insertAdjacentHTML('beforeend', row.html);
            });
        });

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows,
                restoreDashboard: vi.fn(),
                openDrawer,
            },
        });

        document.getElementById('global-search-input').value = 'RD34757';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(openDrawer).toHaveBeenCalledTimes(1);
        });

        expect(openDrawer.mock.calls[0]?.[0]).toBe(1);
    });

    it('does not auto-open Customer 360 when two incidents share the exact order id', async () => {
        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 2,
                incident_ids: [10, 11],
                results: [
                    { type: 'service_case', incident_id: 10, order_id: 'RD3475715' },
                    { type: 'service_case', incident_id: 11, order_id: 'RD3475715' },
                ],
            }),
        }).mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                service_cases_empty: false,
                rows: [
                    {
                        incident_id: 10,
                        html: '<tr id="service-case-row-10" data-incident-id="10"><td><a class="case-reference-link">SC00010</a></td><td>RD3475715</td></tr>',
                    },
                    {
                        incident_id: 11,
                        html: '<tr id="service-case-row-11" data-incident-id="11"><td><a class="case-reference-link">SC00011</a></td><td>RD3475715</td></tr>',
                    },
                ],
            }),
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-scroll">
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
            </div>
        `;

        const openDrawer = vi.fn();

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows: vi.fn(),
                restoreDashboard: vi.fn(),
                openDrawer,
            },
        });

        document.getElementById('global-search-input').value = 'RD3475715';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledTimes(2);
        });

        expect(openDrawer).not.toHaveBeenCalled();
    });

    it('resolveUniqueExactOrderIdIncidentId still returns RN207 when sibling customer orders are included', () => {
        const incidentId = resolveUniqueExactOrderIdIncidentId([
            { type: 'service_case', incident_id: 207, order_id: 'RN207' },
            { type: 'service_case', incident_id: 3407, order_id: 'RBP3407' },
            { type: 'service_case', incident_id: 13874, order_id: 'RD13874' },
        ], 'rn207');

        expect(incidentId).toBe(207);
    });

    it('keeps rendered results and opens Customer 360 when post-render hooks throw', async () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 3,
                incident_ids: [207, 3407, 13874],
                results: [
                    { type: 'service_case', incident_id: 207, order_id: 'RN207' },
                    { type: 'service_case', incident_id: 3407, order_id: 'RBP3407' },
                    { type: 'service_case', incident_id: 13874, order_id: 'RD13874' },
                ],
            }),
        }).mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                service_cases_empty: false,
                rows: [
                    {
                        incident_id: 207,
                        html: '<tr id="service-case-row-207" data-incident-id="207" data-customer-360-label="SC00207"><td><a class="case-reference-link">SC00207</a></td><td>RN207</td></tr>',
                    },
                    {
                        incident_id: 3407,
                        html: '<tr id="service-case-row-3407" data-incident-id="3407"><td><a class="case-reference-link">SC03407</a></td><td>RBP3407</td></tr>',
                    },
                    {
                        incident_id: 13874,
                        html: '<tr id="service-case-row-13874" data-incident-id="13874"><td><a class="case-reference-link">SC13874</a></td><td>RD13874</td></tr>',
                    },
                ],
            }),
        });

        document.body.innerHTML = `
            <form data-universal-search-form data-search-url="/search">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div class="dashboard-search-banner d-none"
                         data-dashboard-search-banner
                         hidden>
                        <strong data-dashboard-search-banner-title>Search Results</strong>
                        <p data-dashboard-search-banner-message></p>
                    </div>
                    <div id="dashboard-service-cases-scroll">
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
            </div>
        `;

        const openDrawer = vi.fn(async () => {
            throw new Error('drawer failed');
        });
        const applyRows = vi.fn((rows) => {
            const tbody = document.getElementById('dashboard-service-cases-body');

            rows.forEach((row) => {
                const template = document.createElement('template');
                template.innerHTML = row.html.trim();
                const element = template.content.firstElementChild;

                if (element) {
                    tbody?.appendChild(element);
                }
            });

            throw new Error('tooltip init failed');
        });
        const onRowsUpdated = vi.fn(() => {
            throw new Error('reapply failed');
        });

        initUniversalSearch({
            dashboardIntegration: {
                pageRoot: document.getElementById('dashboard-page'),
                searchRowsUrl: '/dashboard/service-cases/search-rows',
                applyRows,
                onRowsUpdated,
                restoreDashboard: vi.fn(),
                openDrawer,
            },
        });

        document.getElementById('global-search-input').value = 'RN207';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(openDrawer).toHaveBeenCalledTimes(1);
        });

        expect(openDrawer.mock.calls[0]?.[0]).toBe(207);
        expect(document.getElementById('service-case-row-207')?.classList.contains('dashboard-case-row--search-match')).toBe(true);
        expect(document.querySelector('[data-dashboard-search-banner-message]')?.textContent).toBe('Showing results for RN207');
        expect(document.querySelector('[data-dashboard-search-banner]')?.classList.contains('dashboard-search-banner--error')).toBe(false);
        expect(document.body.textContent).not.toContain('Unable to load search results. Please try again.');
    });

    it('does not start a second search when Enter repeats the in-flight query', async () => {
        let resolveSearch;
        const searchPromise = new Promise((resolve) => {
            resolveSearch = resolve;
        });

        fetch.mockImplementation((url) => {
            if (String(url).startsWith('/search')) {
                return searchPromise;
            }

            return Promise.resolve({
                ok: true,
                json: async () => ({
                    service_cases_empty: true,
                    rows: [],
                }),
            });
        });

        document.body.innerHTML = `
            <form data-universal-search-form
                  data-search-url="/search"
                  data-universal-search-debounce-ms="400"
                  data-universal-search-min-length="3">
                <input id="global-search-input" type="search" value="">
            </form>
            <div id="dashboard-page">
                <div class="dashboard-service-cases-card">
                    <div id="dashboard-service-cases-scroll">
                        <table><tbody id="dashboard-service-cases-body"></tbody></table>
                    </div>
                </div>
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

        const input = document.getElementById('global-search-input');
        const form = document.querySelector('[data-universal-search-form]');
        input.value = 'RN207';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        form?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch).toHaveBeenCalledWith('/search?q=RN207', expect.any(Object));

        resolveSearch({
            ok: true,
            json: async () => ({
                match_count: 0,
                incident_ids: [],
                results: [],
            }),
        });

        await vi.waitFor(() => {
            expect(fetch.mock.calls.length).toBeGreaterThanOrEqual(1);
        });

        expect(fetch.mock.calls.filter(([url]) => String(url).startsWith('/search'))).toHaveLength(1);
    });

    it('does not fetch live suggestions without dashboard integration', async () => {
        vi.useFakeTimers();

        document.body.innerHTML = `
            <form data-universal-search-form
                  data-search-url="/search"
                  data-universal-search-debounce-ms="200"
                  data-universal-search-min-length="5">
                <input id="global-search-input" type="search" value="">
            </form>
        `;

        initUniversalSearch({ dashboardIntegration: null });

        const input = document.getElementById('global-search-input');
        input.value = 'RD12345';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        await vi.advanceTimersByTimeAsync(250);

        expect(fetch).not.toHaveBeenCalled();

        vi.useRealTimers();
    });

    it('opens inbox Customer 360 drawer on Enter for a single exact match', async () => {
        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 1,
                incident_ids: [88],
                results: [
                    {
                        type: 'service_case',
                        incident_id: 88,
                        order_id: 'RBP3689',
                        service_case: 'SC00088',
                        actions: { display_reference: 'SC00088' },
                    },
                ],
            }),
        });

        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '',
                href: 'http://localhost/email-inbox',
                origin: 'http://localhost',
                pathname: '/email-inbox',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form
                  data-search-url="/search"
                  data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
        `;

        const openDrawer = vi.fn();

        initUniversalSearch({
            dashboardIntegration: null,
            inboxIntegration: { openDrawer },
        });

        document.getElementById('global-search-input').value = 'RBP3689';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(openDrawer).toHaveBeenCalledTimes(1);
        });

        expect(openDrawer.mock.calls[0]?.[0]).toBe(88);
        expect(openDrawer.mock.calls[0]?.[1]).toBe('SC00088');
        expect(assign).not.toHaveBeenCalled();
    });

    it('redirects inbox Enter search to dashboard when matches are ambiguous', async () => {
        fetch.mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                match_count: 2,
                incident_ids: [10, 11],
                results: [
                    { type: 'service_case', incident_id: 10, order_id: 'RD3475715' },
                    { type: 'service_case', incident_id: 11, order_id: 'RD3475715' },
                ],
            }),
        });

        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                assign,
                search: '',
                href: 'http://localhost/whatsapp-inbox',
                origin: 'http://localhost',
                pathname: '/whatsapp-inbox',
            },
        });

        document.body.innerHTML = `
            <form data-universal-search-form
                  data-search-url="/search"
                  data-dashboard-url="/dashboard">
                <input id="global-search-input" type="search" value="">
            </form>
        `;

        const openDrawer = vi.fn();

        initUniversalSearch({
            dashboardIntegration: null,
            inboxIntegration: { openDrawer },
        });

        document.getElementById('global-search-input').value = 'RD3475715';
        document.querySelector('[data-universal-search-form]')?.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );

        await vi.waitFor(() => {
            expect(assign).toHaveBeenCalledTimes(1);
        });

        expect(openDrawer).not.toHaveBeenCalled();
        expect(assign.mock.calls[0]?.[0]).toContain('/dashboard?');
        expect(assign.mock.calls[0]?.[0]).toContain('q=RD3475715');
    });
});

describe('resolveOpenableSearchIncidentId', () => {
    it('prefers a single match from incident ids', () => {
        expect(resolveOpenableSearchIncidentId({
            match_count: 1,
            incident_ids: [5],
            results: [],
        }, 'RD9001')).toBe(5);
    });
});
