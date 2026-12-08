import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const css = fs.readFileSync(path.resolve(process.cwd(), 'resources/css/app.css'), 'utf8');

describe('hardware workspace UI polish css', () => {
    it('keeps hardware serial column compact with tabular numerals', () => {
        expect(css).toContain('.dashboard-hardware-table td.case-serial-cell');
        expect(css).toContain('min-width: 7.5rem');
        expect(css).toContain('font-variant-numeric: tabular-nums');
        expect(css).toContain('.dashboard-hardware-serial-compact');
    });

    it('renders compact shiprocket balance pill with tabular amount', () => {
        expect(css).toContain('.dashboard-shiprocket-balance--compact');
        expect(css).toContain('.dashboard-shiprocket-balance--compact .dashboard-shiprocket-balance__value');
    });

    it('ellipsizes desk timeline cells without widening model column', () => {
        expect(css).toContain('.dashboard-cases-table .dashboard-timeline-cell-wrap .dashboard-timeline-cell');
        expect(css).toMatch(/dashboard-timeline-cell-wrap[\s\S]*text-overflow:\s*ellipsis/);
    });

    it('keeps hardware status and action controls on one line', () => {
        expect(css).toContain('.dashboard-hardware-status-pill');
        expect(css).toContain('white-space: nowrap');
        expect(css).toContain('.dashboard-hardware-action-btn');
        expect(css).toContain('.dashboard-hardware-product-qty');
    });

    it('keeps the B2B mark inline beside an ellipsized customer name', () => {
        expect(css).toContain('.dashboard-hardware-customer-line');
        expect(css).toMatch(/\.dashboard-hardware-customer-line\s*\{[^}]*display:\s*flex/);
        expect(css).toMatch(/\.dashboard-hardware-customer-line\s*\{[^}]*white-space:\s*nowrap/);
        expect(css).toContain('.dashboard-hardware-b2b');
        expect(css).toMatch(/\.dashboard-hardware-b2b\s*\{[^}]*font-size:\s*0\.62rem/);
        expect(css).toMatch(/\.dashboard-hardware-b2b\s*\{[^}]*vertical-align:\s*super/);
        expect(css).toMatch(/\.dashboard-hardware-b2b\s*\{[^}]*margin-left:\s*2px/);
        expect(css).toMatch(/\.dashboard-hardware-customer\s*\{[^}]*text-overflow:\s*ellipsis/);
    });

    it('lifts the hardware orders card on the outer surface only', () => {
        expect(css).toMatch(/\.admin-hardware-stuck-kpi__nav:hover[\s\S]*box-shadow:\s*none/);
        expect(css).toMatch(/\.admin-hardware-stuck-kpi__nav:hover[\s\S]*transform:\s*none/);
        expect(css).toContain('.admin-hardware-stuck-kpi.dashboard-u-hover-lift:hover');
        expect(css).toMatch(/\.admin-hardware-stuck-kpi\.dashboard-u-hover-lift:hover[\s\S]*translateY\(-1px\)/);
    });

    it('keeps compact hardware row cells on one line with wider datetime column', () => {
        expect(css).toContain('.dashboard-hardware-table tbody tr.dashboard-hardware-row td');
        expect(css).toContain('.dashboard-hardware-customer');
        expect(css).toContain('.dashboard-hardware-product-sku');
        expect(css).toContain('.dashboard-hardware-datetime-cell');
        expect(css).toMatch(/dashboard-hardware-datetime-cell[\s\S]*min-width:\s*14\.5rem/);
        expect(css).toContain('.dashboard-hardware-action-cell');
        expect(css).toContain('.dashboard-hardware-serial-compact');
    });
});