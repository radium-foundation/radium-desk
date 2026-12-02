import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { setC360CardExpanded, toggleC360Card } from '../../resources/js/customer-360-v2-cards';

const cockpitPath = join(
    dirname(fileURLToPath(import.meta.url)),
    '../../resources/js/customer-360-cockpit.js',
);

function card(title, expanded) {
    const element = document.createElement('section');
    element.innerHTML = `
        <h3 class="c360-v2-card-title">${title}</h3>
        <button type="button" data-c360-v2-card-toggle aria-expanded="${expanded ? 'true' : 'false'}"></button>
        <div data-c360-v2-card-panel ${expanded ? '' : 'hidden'}></div>
    `;
    element.dataset.c360V2Card = title;

    return element;
}

describe('customer 360 v2 cards', () => {
    it('toggles one card without changing another', () => {
        const product = card('Product', true);
        const payment = card('Payment', false);
        document.body.append(product, payment);

        toggleC360Card(product);
        setC360CardExpanded(payment, false);

        expect(product.querySelector('[data-c360-v2-card-toggle]').getAttribute('aria-expanded')).toBe('false');
        expect(product.querySelector('[data-c360-v2-card-panel]').hidden).toBe(true);
        expect(payment.querySelector('[data-c360-v2-card-toggle]').getAttribute('aria-expanded')).toBe('false');
        expect(payment.querySelector('[data-c360-v2-card-panel]').hidden).toBe(true);

        toggleC360Card(payment);

        expect(product.querySelector('[data-c360-v2-card-panel]').hidden).toBe(true);
        expect(payment.querySelector('[data-c360-v2-card-panel]').hidden).toBe(false);
    });

    it('leaves cmd and ctrl c to the browser', () => {
        const source = readFileSync(cockpitPath, 'utf8');
        const guard = source.indexOf('if (event.metaKey || event.ctrlKey || event.altKey)');
        const shortcuts = source.indexOf('const shortcutMap');

        expect(guard).toBeGreaterThan(-1);
        expect(guard).toBeLessThan(shortcuts);
        expect(source).not.toMatch(/c:\s*'call'/);
        expect(source).not.toContain("shortcut-action=\"call\"");
    });
});
