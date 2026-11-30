import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const css = fs.readFileSync(path.resolve(process.cwd(), 'resources/css/app.css'), 'utf8');

describe('hardware workspace UI polish css', () => {
    it('keeps hardware serial column wide enough with tabular numerals', () => {
        expect(css).toContain('.dashboard-hardware-table td.case-serial-cell');
        expect(css).toContain('min-width: 9.25rem');
        expect(css).toContain('font-variant-numeric: tabular-nums');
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
});