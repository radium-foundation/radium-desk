import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { initCustomer360Drawer } from '../../resources/js/customer-360-drawer';
import { resetWorkspaceSession } from '../../resources/js/workspace/session';

const read = (relativePath) => readFileSync(resolve(process.cwd(), relativePath), 'utf8');

describe('customer 360 minimalist markup', () => {
    it('keeps the paid mark, invoice line, wallet copy, shipment actions, and review owner compact', () => {
        const payment = read('resources/views/customer-360/partials/payment-invoice-refund.blade.php');
        const invoice = read('resources/views/customer-360/partials/statutory-invoice.blade.php');
        const drawer = read('resources/views/customer-360/drawer-content.blade.php');
        const wallet = read('resources/views/customer-360/partials/wallet-tab.blade.php');
        const shipment = read('resources/views/customer-360/partials/hardware-fulfilment.blade.php');
        const review = read('resources/views/customer-360/partials/shipment-journey.blade.php');
        const stepper = read('app/Services/HardwareFulfilment/Data/HardwareFulfilmentStepper.php');
        const ledger = read('app/Services/Wallet/WalletLedgerReadService.php');

        expect(payment).toContain('class="c360-paid-mark" title="Paid" aria-label="Paid"');
        expect(payment).not.toContain('text-bg-success">Paid');
        expect(invoice).toContain('c360-invoice-number');
        expect(drawer).toContain('c360-radium-money-icon');
        expect(drawer).toContain('>Radium Money</span>');
        expect(drawer).toContain('aria-label="Radium Money"');
        expect(drawer).not.toContain('bi bi-wallet2');
        expect(wallet).toContain('Radium Money');
        expect(wallet).not.toContain('Central Wallet');
        expect(wallet).not.toContain('Central Wallet</p>');
        expect(wallet).not.toContain('One customer wallet');
        expect(wallet).toContain('c360-wallet-kicker');
        expect(wallet).toContain('c360-wallet-id__value');
        expect(wallet).not.toContain('c360-wallet-balance');
        expect(wallet).not.toContain('<code>{{ $wallet[\'masked_id\'] }}</code>');
        expect(wallet).toContain('$reservedAmount > 0');
        expect(wallet).toContain('$showWalletFilters');
        expect(ledger).toContain('No wallet transactions yet.');
        expect(ledger).not.toContain('No Central Wallet transactions recorded yet');
        expect(stepper).not.toContain("'Hardware cannot start yet.'");
        expect(shipment).toContain('data-c360-last-scan-toggle');
        expect(shipment).toContain('Shipment Timeline');
        expect(shipment).toContain('c360-shipment-action--review');
        expect(shipment).not.toContain('<details class="c360-last-scan-steps" open');
        expect(shipment).toContain('bi-chevron-down');
        expect(shipment).toContain('aria-label="Open Fulfilment">Fulfilment</a>');
        expect(shipment).toContain('aria-label="Send Review"');
        expect(shipment).toContain('>Review</button>');
        expect(shipment).not.toContain('Warehouse Steps');
        expect(review).toContain('Review Owner · {{ $ownerLabel }}');
        expect(review).toContain('aria-label="Mark Review Done">Done</summary>');
        expect(review).toContain('>Release</button>');
        expect(review).toContain('aria-label="Agent"');
        expect(review).toContain('>Reassign</button>');
        expect(review).not.toContain('c360-shipment-milestones-wrap');
    });
});

describe('customer 360 wallet summary', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        document.body.classList.remove('customer-360-drawer-open');
        resetWorkspaceSession();
        vi.restoreAllMocks();
    });

    it('replaces the wallet toggle with an icon and the balance', async () => {
        document.body.innerHTML = `
            <div id="dashboard-page" data-customer-360-url="http://localhost/dashboard/service-cases">
                <table>
                    <tbody>
                        <tr data-incident-id="42">
                            <td><a href="/incidents/42" class="case-reference-link">SC-001</a></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div data-customer-360-drawer aria-hidden="true">
                <div data-customer-360-backdrop></div>
                <aside data-customer-360-panel>
                    <button type="button" data-customer-360-close></button>
                    <span data-customer-360-subtitle></span>
                    <div data-customer-360-loading hidden></div>
                    <div data-customer-360-error class="d-none"></div>
                    <div class="customer-360-drawer-body" data-customer-360-body>
                        <div data-customer-360-content-host></div>
                    </div>
                </aside>
            </div>
        `;

        const drawerHtml = `
            <div data-customer-360-content>
                <details data-c360-stitch-wallet>
                    <summary class="c360-stitch-wallet-summary" data-c360-stitch-wallet-summary title="Radium Money" aria-label="Radium Money">
                        <svg class="c360-radium-money-icon" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"></svg>
                        <span>Radium Money</span>
                    </summary>
                    <div data-customer-360-wallet-tab data-wallet-tab-url="http://localhost/wallet"></div>
                </details>
            </div>
        `;

        global.fetch = vi.fn(async (url) => {
            if (String(url).includes('/wallet')) {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        html: '<div data-wallet-ledger-root><header class="c360-wallet-head"><p class="c360-wallet-meta"><span class="c360-wallet-kicker">Radium Money</span></p></header></div>',
                    }),
                };
            }

            return {
                ok: true,
                status: 200,
                text: async () => drawerHtml,
            };
        });

        initCustomer360Drawer({ pageRoot: document.getElementById('dashboard-page') });
        document.querySelector('tr[data-incident-id="42"]')
            ?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await vi.waitFor(() => {
            expect(document.querySelector('.c360-stitch-wallet-amount')?.textContent).toBe('₹0.00');
        });

        const summary = document.querySelector('[data-c360-stitch-wallet-summary]');
        expect(summary?.querySelector('.c360-radium-money-icon')).not.toBeNull();
        expect(summary?.getAttribute('title')).toBe('Radium Money');
        expect(summary?.getAttribute('aria-label')).toBe('Radium Money ₹0.00');
        expect(summary?.textContent).not.toContain('Wallet:');
        expect(summary?.textContent).not.toContain('Wallet ledger');
    });
});
