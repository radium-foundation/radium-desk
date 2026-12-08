import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/js/dashboard-live-counts', () => ({
    reconcileViewOnlyMetrics: vi.fn().mockResolvedValue(undefined),
}));

import {
    ensureConnectionIndicator,
    handleHybridIncidentsUpdated,
    handleKpisUpdated,
    handleReferenceNumbersUpdated,
    handleServiceCaseEvent,
    isHttpAuthSessionExpired,
    normalizeIncidentIds,
    resetHttpAuthSessionExpiredForTests,
    resolveListAction,
    updateConnectionIndicator,
} from '../../resources/js/live-dashboard-reverb';
import { HTTP_AUTH_EXPIRED_EVENT } from '../../resources/js/core/session-lifecycle';
import { resetHybridKpiReconcileForTests } from '../../resources/js/hybrid-kpi-reconcile';
import { resetReadyQueueCountDeltaForTests } from '../../resources/js/ready-queue-count-delta';
import { resetReadyQueueRowReconcileForTests } from '../../resources/js/ready-queue-row-reconcile';
import * as liveDashboard from '../../resources/js/live-dashboard';
import { getWorkspaceSession, resetWorkspaceSession } from '../../resources/js/workspace/session';

describe('live dashboard reverb handlers', () => {
    beforeEach(() => {
        resetWorkspaceSession();
        resetHybridKpiReconcileForTests();
        resetReadyQueueCountDeltaForTests();
        resetReadyQueueRowReconcileForTests();
        document.body.innerHTML = `
            <div id="dashboard-page"
                 data-live-queue="action_required"
                 data-live-filter="pending_admin"
                 data-live-rows-url="/dashboard/live/rows"></div>
            <div id="dashboard-kpi-strip">stats-old</div>
            <div class="dashboard-service-cases-card">
                <span data-dashboard-case-filter-count="action_required">(10)</span>
                <span data-dashboard-case-filter-count="waiting_customer">(3)</span>
                <div id="dashboard-service-cases-scroll">
                    <table>
                        <thead><tr><th>Ref</th></tr></thead>
                        <tbody id="dashboard-service-cases-body">
                            <tr id="service-case-row-10"><td>SC00010</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        `;
    });

    afterEach(() => {
        resetWorkspaceSession();
        resetHybridKpiReconcileForTests();
        resetReadyQueueCountDeltaForTests();
        resetReadyQueueRowReconcileForTests();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('updates KPI strip from DashboardKpisUpdated payload', async () => {
        await handleKpisUpdated({ kpi_strip_html: 'stats-live' });

        expect(document.getElementById('dashboard-kpi-strip')?.textContent).toBe('stats-live');
    });

    it('updates queue filter counts from DashboardKpisUpdated payload', async () => {
        await handleKpisUpdated({
            kpi_strip_html: 'stats-live',
            service_case_filter_count_variants: {
                operations_scope: {
                    action_required: 12,
                    waiting_customer: 4,
                },
            },
        });

        expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent).toBe('(12)');
        expect(document.querySelector('[data-dashboard-case-filter-count="waiting_customer"]')?.textContent).toBe('(4)');
    });

    it('applies support scope counts when the active tab uses support_scope', async () => {
        document.getElementById('dashboard-page').dataset.liveScope = 'support_scope';

        await handleKpisUpdated({
            kpi_strip_html: 'stats-live',
            service_case_filter_count_variants: {
                support_scope: {
                    waiting_customer: 7,
                },
                operations_scope: {
                    waiting_customer: 99,
                },
            },
        });

        expect(document.querySelector('[data-dashboard-case-filter-count="waiting_customer"]')?.textContent).toBe('(7)');
    });

    it('merges a service case row when list action is add', async () => {
        const pageRoot = document.getElementById('dashboard-page');

        await handleServiceCaseEvent(pageRoot, {
            incident_id: 10,
            queue: 'action_required',
            list_actions: {
                action_required: 'add',
            },
            html: '<tr id="service-case-row-10"><td>SC00010 updated</td></tr>',
        }, 'ServiceCaseRemarked');

        expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010 updated');
    });

    it('skips KPI reconcile for ServiceCaseCreated ADD when Ready ±1 is proven', async () => {
        vi.useFakeTimers();
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 99,
                queue: 'action_required',
                list_actions: {
                    action_required: 'add',
                },
                html: '<tr id="service-case-row-99"><td>SC00099 created</td></tr>',
            }, 'ServiceCaseCreated');

            expect(document.querySelector('#service-case-row-99 td')?.textContent).toBe('SC00099 created');
            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(11)');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).not.toHaveBeenCalled();
        } finally {
            rafSpy.mockRestore();
            vi.useRealTimers();
        }
    });

    it('skips KPI reconcile for ServiceCaseCreated upsert when row already present (UPDATE)', async () => {
        vi.useFakeTimers();
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 10,
                queue: 'action_required',
                list_actions: {
                    action_required: 'add',
                },
                html: '<tr id="service-case-row-10"><td>SC00010 created</td></tr>',
            }, 'ServiceCaseCreated');

            expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010 created');
            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(10)');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).not.toHaveBeenCalled();
        } finally {
            rafSpy.mockRestore();
            vi.useRealTimers();
        }
    });

    it('schedules KPI reconcile for ServiceCaseCreated even when list action is ignore', async () => {
        vi.useFakeTimers();

        try {
            const pageRoot = document.getElementById('dashboard-page');
            pageRoot.dataset.liveQueue = 'waiting_customer';
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 10,
                queue: 'action_required',
                list_actions: {
                    waiting_customer: 'ignore',
                    action_required: 'add',
                },
                html: '<tr id="service-case-row-10"><td>hidden</td></tr>',
            }, 'ServiceCaseCreated');

            expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).toHaveBeenCalledWith(
                pageRoot,
                'hybrid-kpi-reconcile',
                { kpisOnly: true },
            );
        } finally {
            vi.useRealTimers();
        }
    });

    it('schedules Ready Queue row reconcile after DashboardKpisUpdated count changes', async () => {
        vi.useFakeTimers();
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            pageRoot.dataset.liveFilter = 'action_required';
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleKpisUpdated({
                kpi_strip_html: 'stats-live',
                service_case_filter_count_variants: {
                    operations_scope: {
                        action_required: 12,
                    },
                },
            });

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).toHaveBeenCalledTimes(1);
            expect(refreshSpy).toHaveBeenCalledWith(
                pageRoot,
                'ready-queue-row-reconcile',
            );
        } finally {
            rafSpy.mockRestore();
            vi.useRealTimers();
        }
    });

    it('coalesces rapid DashboardKpisUpdated events into one row reconcile', async () => {
        vi.useFakeTimers();
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            pageRoot.dataset.liveFilter = 'action_required';
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleKpisUpdated({
                service_case_filter_count_variants: {
                    operations_scope: { action_required: 12 },
                },
            });
            await handleKpisUpdated({
                service_case_filter_count_variants: {
                    operations_scope: { action_required: 13 },
                },
            });
            await handleKpisUpdated({
                service_case_filter_count_variants: {
                    operations_scope: { action_required: 14 },
                },
            });

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).toHaveBeenCalledTimes(1);
            expect(refreshSpy).toHaveBeenCalledWith(
                pageRoot,
                'ready-queue-row-reconcile',
            );
        } finally {
            rafSpy.mockRestore();
            vi.useRealTimers();
        }
    });

    it('does not schedule row reconcile after hybrid Ready REMOVE with proven delta', async () => {
        vi.useFakeTimers();
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            pageRoot.dataset.liveFilter = 'action_required';
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
                ok: true,
                json: async () => ({
                    rows: [],
                    remove_incident_ids: [10],
                }),
            }));

            await handleHybridIncidentsUpdated(pageRoot, { incident_ids: [10] });

            expect(document.querySelector('#service-case-row-10')).toBeNull();

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).not.toHaveBeenCalled();
        } finally {
            rafSpy.mockRestore();
            vi.unstubAllGlobals();
            vi.useRealTimers();
        }
    });

    it('does not schedule KPI reconcile for ServiceCaseRemarked', async () => {
        vi.useFakeTimers();
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 10,
                queue: 'action_required',
                list_actions: {
                    action_required: 'update',
                },
                html: '<tr id="service-case-row-10"><td>remarked</td></tr>',
            }, 'ServiceCaseRemarked');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).not.toHaveBeenCalled();
        } finally {
            rafSpy.mockRestore();
            vi.useRealTimers();
        }
    });

    it('removes rows when list action is remove for the active queue', async () => {
        const pageRoot = document.getElementById('dashboard-page');

        await handleServiceCaseEvent(pageRoot, {
            incident_id: 10,
            queue: 'waiting_customer',
            list_actions: {
                action_required: 'remove',
            },
        });

        expect(document.querySelector('#service-case-row-10')).toBeNull();
    });

    it('ignores row updates when list action is ignore for the active queue', async () => {
        const pageRoot = document.getElementById('dashboard-page');

        await handleServiceCaseEvent(pageRoot, {
            incident_id: 10,
            queue: 'waiting_customer',
            list_actions: {
                waiting_customer: 'add',
            },
            html: '<tr id="service-case-row-10"><td>Should not apply</td></tr>',
        });

        expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010');
    });

    it('ignores row updates for locked incidents', async () => {
        const pageRoot = document.getElementById('dashboard-page');
        const session = getWorkspaceSession();

        session.acquire('inline-transaction', { incidentId: 10 });

        await handleServiceCaseEvent(pageRoot, {
            incident_id: 10,
            queue: 'action_required',
            list_actions: {
                action_required: 'update',
            },
            html: '<tr id="service-case-row-10"><td>Should not apply</td></tr>',
        });

        expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010');
    });

    it('queues updates while workspace session is active', async () => {
        const pageRoot = document.getElementById('dashboard-page');
        const session = getWorkspaceSession();

        session.acquire('workspace-modal');

        await handleKpisUpdated({ kpi_strip_html: 'stats-deferred' });

        expect(document.getElementById('dashboard-kpi-strip')?.textContent).toBe('stats-old');
    });

    it('resolves list action from the active queue tab', () => {
        const pageRoot = document.getElementById('dashboard-page');

        expect(resolveListAction(pageRoot, {
            list_actions: {
                action_required: 'remove',
                waiting_customer: 'add',
            },
        })).toBe('remove');

        pageRoot.dataset.liveQueue = 'waiting_customer';

        expect(resolveListAction(pageRoot, {
            list_actions: {
                action_required: 'remove',
                waiting_customer: 'add',
            },
        })).toBe('add');
    });

    it('normalizes bulk and single incident ids from ReferenceNumbersUpdated payloads', () => {
        expect(normalizeIncidentIds({ incident_ids: ['10', 11, 0, 'x'] })).toEqual([10, 11]);
        expect(normalizeIncidentIds({ incident_id: 12 })).toEqual([12]);
    });

    it('fetches row fragments for ReferenceNumbersUpdated and merges without KPI changes', async () => {
        const pageRoot = document.getElementById('dashboard-page');
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({
                rows: [{
                    incident_id: 10,
                    html: '<tr id="service-case-row-10"><td>SC00010 hybrid</td></tr>',
                }],
                remove_incident_ids: [],
            }),
        });

        vi.stubGlobal('fetch', fetchMock);

        await handleReferenceNumbersUpdated(pageRoot, {
            incident_ids: [10],
            updated_at: '2026-07-21T04:30:00Z',
        });

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0][0])).toContain('/dashboard/live/rows');
        expect(String(fetchMock.mock.calls[0][0])).toContain('ids');
        expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010 hybrid');
        expect(document.getElementById('dashboard-kpi-strip')?.textContent).toBe('stats-old');
    });

    it('fetches row fragments for ServiceCasesAssigned without KPI changes', async () => {
        const pageRoot = document.getElementById('dashboard-page');
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({
                rows: [{
                    incident_id: 10,
                    html: '<tr id="service-case-row-10"><td>SC00010 assigned</td></tr>',
                }],
                remove_incident_ids: [],
            }),
        });

        vi.stubGlobal('fetch', fetchMock);

        await handleHybridIncidentsUpdated(pageRoot, {
            incident_ids: [10],
            incidents: [{
                incident_id: 10,
                queue: 'action_required',
                status: 'in_progress',
                updated_at: '2026-07-21T05:00:00Z',
            }],
        });

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010 assigned');
        expect(document.getElementById('dashboard-kpi-strip')?.textContent).toBe('stats-old');
    });

    it('skips ReferenceNumbersUpdated fetch for locked incidents', async () => {
        const pageRoot = document.getElementById('dashboard-page');
        const fetchMock = vi.fn();
        const session = getWorkspaceSession();

        session.acquire('inline-transaction', { incidentId: 10 });
        vi.stubGlobal('fetch', fetchMock);

        await handleReferenceNumbersUpdated(pageRoot, {
            incident_ids: [10],
        });

        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010');
    });

    it('skips KPI reconcile after hybrid UPDATE when Ready membership is unchanged', async () => {
        vi.useFakeTimers();

        try {
            const pageRoot = document.getElementById('dashboard-page');
            pageRoot.dataset.liveUrl = '/dashboard/live';

            vi.stubGlobal('requestAnimationFrame', (callback) => {
                callback(0);

                return 1;
            });

            const fetchMock = vi.fn().mockResolvedValue({
                ok: true,
                json: async () => ({
                    rows: [{
                        incident_id: 10,
                        html: '<tr id="service-case-row-10"><td>SC00010 hybrid</td></tr>',
                    }],
                    remove_incident_ids: [],
                }),
            });

            vi.stubGlobal('fetch', fetchMock);

            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            await handleHybridIncidentsUpdated(pageRoot, { incident_ids: [10] });

            expect(document.querySelector('#service-case-row-10 td')?.textContent).toBe('SC00010 hybrid');
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(10)');

            await handleKpisUpdated({ kpi_strip_html: 'stats-live' });

            expect(document.getElementById('dashboard-kpi-strip')?.textContent).toBe('stats-live');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).not.toHaveBeenCalled();

            refreshSpy.mockRestore();
        } finally {
            vi.useRealTimers();
        }
    });

    it('applies hybrid Ready REMOVE ±1 and skips counts-only reconcile', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('requestAnimationFrame', (callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
                ok: true,
                json: async () => ({
                    rows: [],
                    remove_incident_ids: [10],
                }),
            }));

            await handleHybridIncidentsUpdated(pageRoot, { incident_ids: [10] });

            expect(document.querySelector('#service-case-row-10')).toBeNull();
            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(9)');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).not.toHaveBeenCalled();
            refreshSpy.mockRestore();
        } finally {
            vi.useRealTimers();
        }
    });

    it('keeps counts-only reconcile when not viewing Ready Queue', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('requestAnimationFrame', (callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');
            pageRoot.dataset.liveQueue = 'waiting_customer';
            pageRoot.dataset.liveUrl = '/dashboard/live';

            const refreshSpy = vi.spyOn(liveDashboard, 'refreshDashboard').mockResolvedValue(undefined);

            vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
                ok: true,
                json: async () => ({
                    rows: [{
                        incident_id: 10,
                        html: '<tr id="service-case-row-10"><td>SC00010 waiting</td></tr>',
                    }],
                    remove_incident_ids: [],
                }),
            }));

            await handleHybridIncidentsUpdated(pageRoot, { incident_ids: [10] });

            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(10)');

            await vi.advanceTimersByTimeAsync(500);

            expect(refreshSpy).toHaveBeenCalledWith(
                pageRoot,
                'hybrid-kpi-reconcile',
                { kpisOnly: true },
            );
            refreshSpy.mockRestore();
        } finally {
            vi.useRealTimers();
        }
    });

    it('G: Ready row ADD/UPDATE/REMOVE behavior is unchanged', async () => {
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 99,
                queue: 'action_required',
                list_actions: { action_required: 'add' },
                html: '<tr id="service-case-row-99"><td>SC00099</td></tr>',
            }, 'ServiceCaseRemarked');

            expect(document.querySelector('#service-case-row-99 td')?.textContent).toBe('SC00099');

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 99,
                queue: 'action_required',
                list_actions: { action_required: 'update' },
                html: '<tr id="service-case-row-99"><td>SC00099 updated</td></tr>',
            }, 'ServiceCaseRemarked');

            expect(document.querySelector('#service-case-row-99 td')?.textContent).toBe('SC00099 updated');

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 99,
                queue: 'action_required',
                list_actions: { action_required: 'remove' },
            }, 'ServiceCaseRemarked');

            expect(document.querySelector('#service-case-row-99')).toBeNull();
        } finally {
            rafSpy.mockRestore();
        }
    });

    it('H: absolute DashboardKpisUpdated filter counts remain authoritative', async () => {
        const rafSpy = vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((callback) => {
            callback(0);

            return 1;
        });

        try {
            const pageRoot = document.getElementById('dashboard-page');

            await handleServiceCaseEvent(pageRoot, {
                incident_id: 99,
                queue: 'action_required',
                list_actions: { action_required: 'add' },
                html: '<tr id="service-case-row-99"><td>SC00099</td></tr>',
            }, 'ServiceCaseCreated');

            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(11)');

            await handleKpisUpdated({
                kpi_strip_html: 'stats-live',
                service_case_filter_count_variants: {
                    operations_scope: {
                        action_required: 4,
                        waiting_customer: 1,
                    },
                },
            });

            expect(document.getElementById('dashboard-kpi-strip')?.textContent).toBe('stats-live');
            expect(document.querySelector('[data-dashboard-case-filter-count="action_required"]')?.textContent)
                .toBe('(4)');
            expect(document.querySelector('[data-dashboard-case-filter-count="waiting_customer"]')?.textContent)
                .toBe('(1)');
            expect(document.querySelector('#service-case-row-99')).not.toBeNull();
        } finally {
            rafSpy.mockRestore();
        }
    });
});

describe('live dashboard reverb reconnect fallback', () => {
    it('exports initLiveDashboardReverb for wiring', async () => {
        const module = await import('../../resources/js/live-dashboard-reverb');

        expect(typeof module.initLiveDashboardReverb).toBe('function');
    });
});

describe('dashboard refresh architecture phase 1', () => {
    const connectionListeners = {};
    const mockConnection = {
        state: 'connecting',
        bind: vi.fn((event, handler) => {
            connectionListeners[event] = handler;
        }),
        unbind: vi.fn(),
        disconnect: vi.fn(() => {
            mockConnection.state = 'disconnected';
            connectionListeners.disconnected?.();
        }),
        connect: vi.fn(() => {
            mockConnection.state = 'connected';
            connectionListeners.connected?.();
        }),
    };

    const refreshDashboard = vi.fn().mockResolvedValue(undefined);
    const startFastPolling = vi.fn();
    const startHeartbeatPolling = vi.fn();
    const stopPolling = vi.fn();
    let destroyHandle = null;

    beforeEach(() => {
        vi.resetModules();
        resetHttpAuthSessionExpiredForTests();
        Object.keys(connectionListeners).forEach((key) => {
            delete connectionListeners[key];
        });
        mockConnection.state = 'connecting';
        mockConnection.bind.mockClear();
        mockConnection.unbind.mockClear();
        mockConnection.disconnect.mockClear();
        mockConnection.connect.mockClear();
        refreshDashboard.mockClear();
        startFastPolling.mockClear();
        startHeartbeatPolling.mockClear();
        stopPolling.mockClear();

        document.body.innerHTML = `
            <meta name="csrf-token" content="test-token">
            <div class="app-version-footer">
                <span class="app-version-footer__content">
                    <span class="app-version-footer__collapsed-line">
                        <span class="app-version-footer__short">v4.2.6</span>
                    </span>
                </span>
            </div>
            <div id="dashboard-page"
                 data-echo-key="test-key"
                 data-echo-broadcaster="reverb"
                 data-user-id="42"
                 data-live-url="/dashboard/live"
                 data-live-updates-enabled="1"
                 data-live-interval-active="20000"
                 data-realtime-connection-indicator="1"></div>
            <div id="notification-bell-root"></div>
        `;

        vi.doMock('laravel-echo', () => ({
            default: vi.fn().mockImplementation(() => ({
                private: vi.fn(() => ({
                    listen: vi.fn(),
                })),
                connector: {
                    pusher: {
                        connection: mockConnection,
                    },
                },
                disconnect: vi.fn(),
            })),
        }));

        vi.doMock('../../resources/js/live-dashboard', () => ({
            applyKpis: vi.fn(),
            applyPartialDashboardUpdate: vi.fn(),
            configureLiveDashboard: vi.fn(),
            refreshDashboard,
        }));

        vi.doMock('../../resources/js/live-dashboard-polling', () => ({
            destroyPolling: vi.fn(),
            startFastPolling,
            startHeartbeatPolling,
            stopPolling,
        }));
    });

    afterEach(() => {
        destroyHandle?.destroy?.();
        destroyHandle = null;
        resetHttpAuthSessionExpiredForTests();
        vi.doUnmock('laravel-echo');
        vi.doUnmock('../../resources/js/live-dashboard');
        vi.doUnmock('../../resources/js/live-dashboard-polling');
        vi.restoreAllMocks();
    });

    it('ignores websocket connected callback after HTTP auth session expiry', async () => {
        const { initLiveDashboardReverb, isHttpAuthSessionExpired: isAuthExpired } = await import('../../resources/js/live-dashboard-reverb');
        const pageRoot = document.getElementById('dashboard-page');

        destroyHandle = initLiveDashboardReverb({
            pageRoot,
            dashboardLiveUpdates: true,
        });

        connectionListeners.connected?.();
        expect(document.querySelector('.dashboard-realtime-connection-indicator--connected')).toBeTruthy();

        document.dispatchEvent(new CustomEvent(HTTP_AUTH_EXPIRED_EVENT));

        expect(isAuthExpired()).toBe(true);
        expect(mockConnection.disconnect).toHaveBeenCalled();
        expect(document.querySelector('.dashboard-realtime-connection-indicator--connected')).toBeFalsy();

        connectionListeners.connected?.();
        expect(document.querySelector('.dashboard-realtime-connection-indicator--connected')).toBeFalsy();
        expect(startFastPolling).not.toHaveBeenCalled();
    });

    it('does not full-refresh but starts membership heartbeat when Ably connects', async () => {
        const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');

        destroyHandle = initLiveDashboardReverb({
            pageRoot: document.getElementById('dashboard-page'),
            dashboardLiveUpdates: true,
        });

        connectionListeners.connected?.();

        expect(refreshDashboard).not.toHaveBeenCalled();
        expect(startHeartbeatPolling).toHaveBeenCalledWith(document.getElementById('dashboard-page'));
        expect(startFastPolling).not.toHaveBeenCalled();
        expect(stopPolling).toHaveBeenCalled();
    });

    it('does not full-refresh on Ably reconnect', async () => {
        const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');

        destroyHandle = initLiveDashboardReverb({
            pageRoot: document.getElementById('dashboard-page'),
            dashboardLiveUpdates: true,
        });

        connectionListeners.connected?.();
        refreshDashboard.mockClear();
        stopPolling.mockClear();
        startHeartbeatPolling.mockClear();

        connectionListeners.disconnected?.();
        connectionListeners.connected?.();

        expect(refreshDashboard).not.toHaveBeenCalled();
        expect(stopPolling).toHaveBeenCalled();
        expect(startHeartbeatPolling).toHaveBeenCalledWith(document.getElementById('dashboard-page'));
    });

    it('starts fast fallback polling when Ably disconnects', async () => {
        const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');

        destroyHandle = initLiveDashboardReverb({
            pageRoot: document.getElementById('dashboard-page'),
            dashboardLiveUpdates: true,
        });

        connectionListeners.connected?.();
        startFastPolling.mockClear();

        connectionListeners.disconnected?.();

        expect(startFastPolling).toHaveBeenCalledWith(document.getElementById('dashboard-page'));
    });

    it('keeps only one polling mode active across connect and disconnect churn', async () => {
        const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');

        destroyHandle = initLiveDashboardReverb({
            pageRoot: document.getElementById('dashboard-page'),
            dashboardLiveUpdates: true,
        });

        connectionListeners.connected?.();
        connectionListeners.disconnected?.();
        connectionListeners.connected?.();
        connectionListeners.disconnected?.();

        expect(startHeartbeatPolling).toHaveBeenCalledTimes(2);
        expect(startFastPolling).toHaveBeenCalledTimes(2);
        expect(stopPolling.mock.calls.length).toBeGreaterThanOrEqual(2);
    });

    it('ignores a 1–2s flap and catches up only after a real disconnect, then respects the cooldown', async () => {
        vi.useFakeTimers();

        try {
            const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');
            const pageRoot = document.getElementById('dashboard-page');

            destroyHandle = initLiveDashboardReverb({
                pageRoot,
                dashboardLiveUpdates: true,
            });

            connectionListeners.connected?.();
            refreshDashboard.mockClear();
            connectionListeners.disconnected?.();
            await vi.advanceTimersByTimeAsync(2_000);
            connectionListeners.connected?.();

            expect(refreshDashboard).not.toHaveBeenCalled();

            connectionListeners.disconnected?.();
            await vi.advanceTimersByTimeAsync(16_000);
            connectionListeners.connected?.();

            expect(refreshDashboard).toHaveBeenCalledTimes(1);
            expect(refreshDashboard).toHaveBeenCalledWith(pageRoot, 'reverb-reconnect-catchup');

            refreshDashboard.mockClear();
            connectionListeners.disconnected?.();
            await vi.advanceTimersByTimeAsync(16_000);
            connectionListeners.connected?.();

            expect(refreshDashboard).not.toHaveBeenCalled();
        } finally {
            destroyHandle?.destroy?.();
            destroyHandle = null;
            vi.useRealTimers();
        }
    });

    it('does not refresh while the socket flaps and switches to calm polling', async () => {
        vi.useFakeTimers();

        try {
            const {
                initLiveDashboardReverb,
                CALM_POLL_INTERVAL_MS,
                FLAP_BACKOFF_RETRY_MS,
            } = await import('../../resources/js/live-dashboard-reverb');
            const pageRoot = document.getElementById('dashboard-page');

            destroyHandle = initLiveDashboardReverb({
                pageRoot,
                dashboardLiveUpdates: true,
            });

            connectionListeners.connected?.();
            refreshDashboard.mockClear();
            startFastPolling.mockClear();
            mockConnection.connect.mockClear();
            mockConnection.disconnect.mockClear();

            for (let attempt = 0; attempt < 5; attempt += 1) {
                connectionListeners.state_change?.({ previous: 'connected', current: 'connecting' });
                connectionListeners.disconnected?.();
                connectionListeners.connected?.();
                await vi.advanceTimersByTimeAsync(2_000);
            }

            expect(refreshDashboard).not.toHaveBeenCalled();
            expect(startFastPolling).toHaveBeenCalledWith(pageRoot, CALM_POLL_INTERVAL_MS);
            expect(startFastPolling.mock.calls.filter((call) => call[1] === CALM_POLL_INTERVAL_MS)).toHaveLength(1);
            expect(mockConnection.connect).not.toHaveBeenCalled();

            const indicator = document.getElementById('dashboard-realtime-connection-indicator');
            expect(indicator?.getAttribute('aria-label')).toBe('Background sync');
            const steadyLabel = indicator?.getAttribute('aria-label');

            connectionListeners.state_change?.({ previous: 'connected', current: 'connecting' });
            connectionListeners.disconnected?.();
            connectionListeners.connected?.();

            expect(indicator?.getAttribute('aria-label')).toBe(steadyLabel);
            expect(startFastPolling.mock.calls.filter((call) => call[1] === CALM_POLL_INTERVAL_MS)).toHaveLength(1);
            expect(refreshDashboard).not.toHaveBeenCalled();

            await vi.advanceTimersByTimeAsync(FLAP_BACKOFF_RETRY_MS);

            expect(mockConnection.connect).toHaveBeenCalledTimes(1);
            expect(refreshDashboard).toHaveBeenCalledTimes(1);
        } finally {
            destroyHandle?.destroy?.();
            destroyHandle = null;
            vi.useRealTimers();
        }
    });
});

describe('live dashboard reverb lifecycle diagnostics', () => {
    const connectionListeners = {};
    const mockConnection = {
        state: 'connected',
        bind: vi.fn((event, handler) => {
            connectionListeners[event] = handler;
        }),
        unbind: vi.fn(),
        disconnect: vi.fn(() => {
            mockConnection.state = 'disconnected';
            connectionListeners.disconnected?.();
        }),
        connect: vi.fn(() => {
            mockConnection.state = 'connected';
            connectionListeners.connected?.();
        }),
    };

    const refreshDashboard = vi.fn().mockResolvedValue(undefined);
    const startFastPolling = vi.fn();
    const stopPolling = vi.fn();
    let warnSpy;

    beforeEach(() => {
        vi.resetModules();
        warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});
        Object.keys(connectionListeners).forEach((key) => {
            delete connectionListeners[key];
        });
        mockConnection.state = 'connected';
        mockConnection.bind.mockClear();
        mockConnection.unbind.mockClear();
        mockConnection.disconnect.mockClear();
        mockConnection.connect.mockClear();
        refreshDashboard.mockClear();
        startFastPolling.mockClear();
        stopPolling.mockClear();

        document.body.innerHTML = `
            <meta name="csrf-token" content="test-token">
            <div id="dashboard-page"
                 data-echo-key="test-key"
                 data-echo-broadcaster="reverb"
                 data-user-id="42"
                 data-live-url="/dashboard/live"
                 data-live-updates-enabled="1"
                 data-realtime-lifecycle-debug="1"></div>
            <div id="notification-bell-root"></div>
        `;

        vi.doMock('laravel-echo', () => ({
            default: vi.fn().mockImplementation(() => ({
                private: vi.fn(() => ({
                    listen: vi.fn(),
                })),
                connector: {
                    pusher: {
                        connection: mockConnection,
                    },
                },
                disconnect: vi.fn(),
            })),
        }));

        vi.doMock('../../resources/js/live-dashboard', () => ({
            applyKpis: vi.fn(),
            applyPartialDashboardUpdate: vi.fn(),
            configureLiveDashboard: vi.fn(),
            refreshDashboard,
        }));

        vi.doMock('../../resources/js/live-dashboard-polling', () => ({
            destroyPolling: vi.fn(),
            startFastPolling,
            stopPolling,
        }));
    });

    afterEach(() => {
        vi.doUnmock('laravel-echo');
        vi.doUnmock('../../resources/js/live-dashboard');
        vi.doUnmock('../../resources/js/live-dashboard-polling');
        warnSpy.mockRestore();
        vi.restoreAllMocks();
    });

    const lifecycleEvents = () => warnSpy.mock.calls
        .filter(([label]) => label === '[realtime-lifecycle]')
        .map(([, payload]) => payload.event);

    it('logs initialized and online handler noop when socket still reports connected', async () => {
        const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');

        initLiveDashboardReverb({ pageRoot: document.getElementById('dashboard-page') });
        warnSpy.mockClear();
        mockConnection.disconnect.mockClear();
        mockConnection.connect.mockClear();

        window.dispatchEvent(new Event('online'));

        expect(lifecycleEvents()).toContain('online_event_fired');
        expect(lifecycleEvents()).toContain('online_handler_action');
        expect(lifecycleEvents()).not.toContain('forceReconnect_entered');
        expect(mockConnection.disconnect).not.toHaveBeenCalled();
        expect(mockConnection.connect).not.toHaveBeenCalled();
    });

    it('logs offline event without tearing down transport', async () => {
        const { initLiveDashboardReverb } = await import('../../resources/js/live-dashboard-reverb');

        initLiveDashboardReverb({ pageRoot: document.getElementById('dashboard-page') });
        warnSpy.mockClear();
        mockConnection.disconnect.mockClear();
        startFastPolling.mockClear();

        window.dispatchEvent(new Event('offline'));

        expect(lifecycleEvents()).toContain('offline_event_fired');
        expect(mockConnection.disconnect).not.toHaveBeenCalled();
        expect(startFastPolling).not.toHaveBeenCalled();
    });
});

describe('dashboard realtime connection indicator', () => {
    const visibleIndicatorText = (indicator) => {
        if (!indicator) {
            return '';
        }

        const clone = indicator.cloneNode(true);
        clone.querySelectorAll('.visually-hidden').forEach((element) => element.remove());

        return clone.textContent?.trim() ?? '';
    };

    const mountFooter = () => {
        document.body.innerHTML = `
            <div class="app-version-footer">
                <button type="button" class="app-version-footer__button">
                    <span class="app-version-footer__content">
                        <span class="app-version-footer__collapsed-line">
                            <span class="app-version-footer__status-dot"></span>
                            <span class="app-version-footer__short">v4.2.3</span>
                        </span>
                        <span class="app-version-footer__expanded-block">
                            <span class="app-version-footer__title-row">
                                <span class="app-version-footer__status-dot"></span>
                                <span class="app-version-footer__name">Radium Desk v4.2.3</span>
                            </span>
                        </span>
                    </span>
                </button>
            </div>
            <div id="dashboard-page" data-realtime-connection-indicator="1" data-realtime-provider="reverb"></div>
        `;
    };

    beforeEach(() => {
        const style = document.createElement('style');
        style.textContent = `
            @keyframes dashboard-connection-glow-breathe {
                0%, 100% { box-shadow: 0 0 2px 1px rgba(34, 197, 94, 0.28); }
                50% { box-shadow: 0 0 5px 2px rgba(34, 197, 94, 0.38); }
            }
            @keyframes dashboard-connection-sync-spin {
                from { transform: rotate(0deg); }
                to { transform: rotate(360deg); }
            }
            .dashboard-realtime-connection-indicator__dot {
                width: 7px;
                height: 7px;
                background-color: #22c55e;
                animation: dashboard-connection-glow-breathe 2.6s ease-in-out infinite;
            }
            .dashboard-realtime-connection-indicator__icon--sync {
                animation: dashboard-connection-sync-spin 1.2s linear infinite;
            }
            @media (prefers-reduced-motion: reduce) {
                .dashboard-realtime-connection-indicator__dot,
                .dashboard-realtime-connection-indicator__icon--sync {
                    animation: none;
                }
            }
            html:not(.sidebar-expanded) .app-version-footer__expanded-block { display: none; }
            html:not(.sidebar-expanded) .app-version-footer__collapsed-line { display: inline-flex; }
            html.sidebar-expanded .app-version-footer__collapsed-line { display: none; }
            html.sidebar-expanded .app-version-footer__expanded-block { display: flex; flex-direction: column; }
            .app-version-footer__title-row { display: inline-flex; align-items: center; gap: 0.3rem; white-space: nowrap; }
            .app-version-footer__status-dot[hidden] { display: none; }
        `;
        document.head.appendChild(style);
        document.documentElement.classList.remove('sidebar-expanded');
        mountFooter();
    });

    it('renders the connected dot with tooltip and accessibility label', () => {
        document.documentElement.classList.add('sidebar-expanded');
        const pageRoot = document.getElementById('dashboard-page');
        updateConnectionIndicator(pageRoot, 'connected', {});

        const indicator = document.getElementById('dashboard-realtime-connection-indicator');
        const dot = indicator?.querySelector('.dashboard-realtime-connection-indicator__dot');

        expect(dot).not.toBeNull();
        expect(getComputedStyle(dot).width).toBe('7px');
        expect(getComputedStyle(dot).height).toBe('7px');
        expect(indicator?.title).toBe('Live · Connected');
        expect(indicator?.getAttribute('aria-label')).toBe('Live · Connected');
        expect(visibleIndicatorText(indicator)).toBe('');
    });

    it('renders a reconnecting sync icon without visible text', () => {
        const pageRoot = document.getElementById('dashboard-page');
        updateConnectionIndicator(pageRoot, 'connecting', {});

        const indicator = document.getElementById('dashboard-realtime-connection-indicator');
        const icon = indicator?.querySelector('.dashboard-realtime-connection-indicator__icon--sync');

        expect(icon).not.toBeNull();
        expect(icon?.getAttribute('width')).toBe('12');
        expect(icon?.getAttribute('height')).toBe('12');
        expect(icon?.getAttribute('aria-hidden')).toBe('true');
        expect(visibleIndicatorText(indicator)).toBe('');
        expect(indicator?.querySelector('.visually-hidden')?.textContent).toBe('Reconnecting...');
        expect(indicator?.title).toBe('Reconnecting...');
        expect(indicator?.getAttribute('aria-label')).toBe('Reconnecting...');
    });

    it('renders a disconnected offline icon without visible text', () => {
        const pageRoot = document.getElementById('dashboard-page');
        updateConnectionIndicator(pageRoot, 'offline', {});

        const indicator = document.getElementById('dashboard-realtime-connection-indicator');
        const icon = indicator?.querySelector('.dashboard-realtime-connection-indicator__icon--offline');

        expect(icon).not.toBeNull();
        expect(icon?.getAttribute('aria-hidden')).toBe('true');
        expect(visibleIndicatorText(indicator)).toBe('');
        expect(indicator?.querySelector('.visually-hidden')?.textContent).toBe('Disconnected');
        expect(indicator?.title).toBe('Disconnected');
        expect(indicator?.getAttribute('aria-label')).toBe('Disconnected');
    });

    it('mounts in collapsed and expanded hosts without duplication across state changes', () => {
        const pageRoot = document.getElementById('dashboard-page');

        updateConnectionIndicator(pageRoot, 'connected', {});
        expect(document.querySelector('.app-version-footer__collapsed-line')?.contains(
            document.getElementById('dashboard-realtime-connection-indicator'),
        )).toBe(true);

        document.documentElement.classList.add('sidebar-expanded');
        updateConnectionIndicator(pageRoot, 'connected', {});
        expect(document.querySelector('.app-version-footer__title-row')?.contains(
            document.getElementById('dashboard-realtime-connection-indicator'),
        )).toBe(true);
        expect(document.querySelectorAll('#dashboard-realtime-connection-indicator')).toHaveLength(1);
    });

    it('keeps one green status dot on the expanded version line without a build row', async () => {
        const pageRoot = document.getElementById('dashboard-page');
        updateConnectionIndicator(pageRoot, 'connected', {});

        document.documentElement.classList.add('sidebar-expanded');
        await Promise.resolve();

        const titleRow = document.querySelector('.app-version-footer__title-row');
        const indicator = document.getElementById('dashboard-realtime-connection-indicator');
        const staticDot = titleRow?.querySelector('.app-version-footer__status-dot');

        expect(titleRow?.contains(indicator)).toBe(true);
        expect(indicator?.querySelector('.dashboard-realtime-connection-indicator__dot')).not.toBeNull();
        expect(staticDot?.hidden).toBe(true);
        expect(titleRow?.textContent).toContain('Radium Desk v4.2.3');
        expect(titleRow?.textContent.match(/v4\.2\.3/g)).toHaveLength(1);
        expect(document.querySelector('.app-version-footer__build')).toBeNull();
        expect(document.querySelector('.app-version-footer__version-tag')).toBeNull();
        expect(document.querySelectorAll('#dashboard-realtime-connection-indicator')).toHaveLength(1);
    });

    it('clears stale dot markup when transitioning to reconnecting', () => {
        const pageRoot = document.getElementById('dashboard-page');

        updateConnectionIndicator(pageRoot, 'connected', {});
        updateConnectionIndicator(pageRoot, 'connecting', {});

        const indicator = document.getElementById('dashboard-realtime-connection-indicator');
        expect(indicator?.querySelector('.dashboard-realtime-connection-indicator__dot')).toBeNull();
        expect(indicator?.querySelector('.dashboard-realtime-connection-indicator__icon--sync')).not.toBeNull();
    });

    it('preserves reduced-motion rules for dot glow and sync spinner', () => {
        const styleRules = [...document.styleSheets]
            .flatMap((sheet) => {
                try {
                    return [...sheet.cssRules].map((rule) => rule.cssText);
                } catch {
                    return [];
                }
            })
            .join(' ');

        expect(styleRules).toContain('prefers-reduced-motion: reduce');
        expect(styleRules).toContain('.dashboard-realtime-connection-indicator__dot');
        expect(styleRules).toContain('.dashboard-realtime-connection-indicator__icon--sync');
    });
});
