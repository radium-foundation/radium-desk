import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import {
    syncHardwareQueueEmptyState,
    visibleHardwareDataRowCount,
} from '../../resources/js/hardware-workspace-empty-state';

const emptyRow = '<tr data-hardware-empty-state><td class="dashboard-cases-empty">No hardware orders in this queue.</td></tr>';

const dataRow = (order, queue = 'needs_action') => (
    `<tr class="dashboard-hardware-row" data-hardware-order="${order}" data-hardware-queue="${queue}"><td>${order}</td></tr>`
);

describe('hardware workspace queue empty state', () => {
    it('shows the empty state when the active queue has zero rendered rows', () => {
        const tbody = document.createElement('tbody');
        tbody.innerHTML = emptyRow;

        expect(syncHardwareQueueEmptyState(tbody)).toBe(0);
        expect(tbody.textContent).toContain('No hardware orders in this queue.');
        expect(tbody.querySelectorAll('[data-hardware-empty-state]')).toHaveLength(1);
    });

    it('hides the empty state when one data row is rendered', () => {
        const tbody = document.createElement('tbody');
        tbody.innerHTML = `${dataRow('RDE-1')}${emptyRow}`;

        expect(syncHardwareQueueEmptyState(tbody)).toBe(1);
        expect(tbody.querySelector('[data-hardware-order]')).not.toBeNull();
        expect(tbody.textContent).not.toContain('No hardware orders in this queue.');
    });

    it('hides the empty state when multiple data rows are rendered', () => {
        const tbody = document.createElement('tbody');
        tbody.innerHTML = `${dataRow('RDE-1')}${dataRow('RDE-2')}${emptyRow}`;

        expect(visibleHardwareDataRowCount(tbody)).toBe(2);
        expect(syncHardwareQueueEmptyState(tbody)).toBe(2);
        expect(tbody.querySelector('[data-hardware-empty-state]')).toBeNull();
    });

    it('updates visibility when the active queue or filtered rows change', () => {
        const tbody = document.createElement('tbody');
        tbody.innerHTML = `${dataRow('RDE-1', 'needs_action')}${emptyRow}`;
        syncHardwareQueueEmptyState(tbody);
        expect(tbody.textContent).not.toContain('No hardware orders in this queue.');

        tbody.innerHTML = emptyRow.replace('data-hardware-empty-state', 'data-hardware-empty-state data-hardware-queue="pickup"');
        expect(syncHardwareQueueEmptyState(tbody)).toBe(0);
        expect(tbody.textContent).toContain('No hardware orders in this queue.');

        tbody.innerHTML = `${dataRow('RDE-9', 'shipping')}${dataRow('RDE-8', 'shipping')}${emptyRow}`;
        expect(syncHardwareQueueEmptyState(tbody)).toBe(2);
        expect(tbody.textContent).not.toContain('No hardware orders in this queue.');
    });

    it('ignores hidden rows when deciding whether the queue is empty', () => {
        const tbody = document.createElement('tbody');
        tbody.innerHTML = `<tr data-hardware-order="RDE-1" class="d-none"></tr>${emptyRow}`;

        expect(syncHardwareQueueEmptyState(tbody)).toBe(0);
        expect(tbody.textContent).toContain('No hardware orders in this queue.');
    });

    it('drops an empty-state row appended under an existing chunk of rows', () => {
        const tbody = document.createElement('tbody');
        tbody.innerHTML = dataRow('RDE-1');
        tbody.insertAdjacentHTML('beforeend', emptyRow);

        syncHardwareQueueEmptyState(tbody);

        expect(tbody.querySelectorAll('[data-hardware-order]')).toHaveLength(1);
        expect(tbody.querySelector('[data-hardware-empty-state]')).toBeNull();
    });
});

describe('hardware workspace sku pill', () => {
    it('stays compact and single-line', () => {
        const css = fs.readFileSync(path.resolve(process.cwd(), 'resources/css/app.css'), 'utf8');
        const start = css.indexOf('.dashboard-hardware-product-sku {');
        const pill = css.slice(start, css.indexOf('}', start));

        expect(pill).toContain('max-width: 5.5rem');
        expect(pill).toContain('overflow: hidden');
        expect(pill).toContain('text-overflow: ellipsis');
        expect(pill).toContain('white-space: nowrap');
    });
});
