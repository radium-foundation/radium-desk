import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { bindC360V2Cards } from '../../resources/js/customer-360-v2-cards';

const root = join(dirname(fileURLToPath(import.meta.url)), '../..');
const css = readFileSync(join(root, 'resources/css/app.css'), 'utf8');
const feed = readFileSync(join(root, 'resources/js/customer-360-v2-cards.js'), 'utf8');

describe('customer 360 final cleanup', () => {
    it('keeps the owner inline and the product card flat', () => {
        expect(css).toMatch(/\.c360-stitch-owner \{[^}]*flex-direction: row;[^}]*align-items: center;[^}]*margin-left: auto;/s);
        expect(css).toMatch(/\.c360-product-heading \{[^}]*display: flex;[^}]*align-items: center;[^}]*justify-content: space-between;/s);
        expect(css).toContain('.c360-stitch-card .c360-product-facts');
        expect(css).toMatch(/\.c360-stitch-card \.c360-v2-kv > span:last-child \{[^}]*font-size: 13px;/s);
    });

    it('clamps outbound previews and mutes the raw control', () => {
        expect(css).toMatch(/\.c360-stitch-card \.c360-feed-preview--compact \{[^}]*white-space: nowrap;[^}]*overflow: hidden;[^}]*text-overflow: ellipsis;/s);
        expect(css).toContain('.c360-stitch-card .c360-feed-preview--inbound');
        expect(css).toMatch(/\.c360-stitch-card \.c360-raw-control \{[^}]*color: #737686;/s);
        expect(css).toContain('.c360-stitch-card[data-c360-stitch-card="activity"] .c360-activity-panel-header {\n    display: none;');
        expect(feed).toContain("feedMore.textContent = collapsed ? 'more' : 'less'");
    });

    it('toggles a long inbound preview without changing outbound rows', () => {
        document.body.innerHTML = `
            <div data-c360-v2-feed>
                <p class="c360-feed-preview--inbound" data-c360-feed-inbound>Inbound</p>
                <button type="button" data-c360-feed-more aria-expanded="true">less</button>
            </div>
        `;
        bindC360V2Cards(document.body);
        const button = document.querySelector('[data-c360-feed-more]');
        const preview = document.querySelector('[data-c360-feed-inbound]');

        button.click();
        expect(preview.classList.contains('is-clamped')).toBe(true);
        expect(button.textContent).toBe('more');
        expect(button.getAttribute('aria-expanded')).toBe('false');

        button.click();
        expect(preview.classList.contains('is-clamped')).toBe(false);
        expect(button.textContent).toBe('less');
    });
});
