import { describe, expect, it } from 'vitest';
import {
    buildLegacyPreviewSections,
    buildLegacyPreviewSummaryHtml,
    renderLegacyPaymentStatusHtml,
} from '../../resources/js/intake-search-flow';

describe('legacy preview sections', () => {
    const preview = {
        order_id: 'RDE177816',
        legacy_order_date: '16 Jan 2026, 09:27 PM',
        legacy_order_status: 'Shipped',
        purchase_year: '2026',
        customer_name: 'Pallab Mukherjee',
        mobile: '9874773752',
        email: 'ejobfacts2@gmail.com',
        delivery_address_display: 'Sukanta Sarani R.K.Pally, Sonarpur\nSouth 24 Parganas\nWest Bengal\nPIN 700150 (order checkout; customer profile PIN differs)',
        product_model: 'Mantra MFS 100 / 110 L1 Fingerprint Scanner',
        serial_number: '10024774',
        product_variant: 'MFS 110',
        product_sku: 'PMTMFS110Z',
        order_type: 'hardware',
        order_type_label: 'Hardware Order',
        payment_status: 'Paid',
        payment_status_presentation: {
            label: 'PAID',
            tone: 'paid',
            icon: 'check',
        },
        payment_method: 'cashfree',
        payment_amount_display: '₹2735',
        invoice_number: 'IND568704',
        invoice_date: '17 Jan 2026, 10:20 AM',
        shipment_status: 'Shipped',
        awb: '19041860689453',
    };

    it('shows customer and cashfree order ids when they differ from the search id', () => {
        const sections = buildLegacyPreviewSections({
            order_id: 'RD3379180',
            customer_order_id: 'RD218593',
            cashfree_order_id: 'RD3379180',
            payment_method: 'cashfree',
            payment_status: 'Paid',
        });

        const orderFields = sections.find((section) => section.title === 'Order')?.fields ?? [];
        const paymentFields = sections.find((section) => section.title === 'Payment')?.fields ?? [];

        expect(orderFields.slice(0, 2)).toEqual([
            ['Order ID', 'RD3379180'],
            ['Customer Order ID', 'RD218593'],
        ]);
        expect(paymentFields).toContainEqual(['Cashfree Order ID', 'RD3379180']);
    });

    it('builds grouped preview sections for rde hardware orders', () => {
        const sections = buildLegacyPreviewSections(preview);

        expect(sections.map((section) => section.title)).toEqual([
            'Order',
            'Customer',
            'Delivery Address',
            'Product / Hardware',
            'Payment',
            'Invoice',
            'Shipment',
        ]);

        const paymentFields = sections.find((section) => section.title === 'Payment')?.fields ?? [];

        expect(paymentFields[0]?.[0]).toBe('Payment status');
        expect(paymentFields[0]?.[1]).toBe('Paid');
        expect(paymentFields[0]?.[2]?.payment_status_presentation?.label).toBe('PAID');
        expect(paymentFields.slice(1)).toEqual([
            ['Payment method', 'cashfree'],
            ['Amount paid', '₹2735'],
        ]);
    });

    it('renders grouped html for dashboard legacy preview card', () => {
        const html = buildLegacyPreviewSummaryHtml(preview);

        expect(html).toContain('dashboard-order-type--hardware');
        expect(html).toContain('Hardware Order');
        expect(html).toContain('dashboard-payment-status--paid');
        expect(html).toContain('PAID');
        expect(html).toContain('role="status"');
        expect(html).toContain('Delivery Address');
        expect(html).toContain('PIN 700150 (order checkout; customer profile PIN differs)');
        expect(html).toContain('AWB / tracking');
        expect(html).toContain('19041860689453');
        expect(html).not.toContain('payment_reference');
    });

    it('renders failed and unknown payment badges without implying paid', () => {
        const failedHtml = renderLegacyPaymentStatusHtml({
            label: 'FAILED',
            tone: 'failed',
            icon: 'x',
        });

        expect(failedHtml).toContain('dashboard-payment-status--failed');
        expect(failedHtml).not.toContain('dashboard-payment-status--paid');

        const unknownHtml = buildLegacyPreviewSummaryHtml({
            ...preview,
            payment_status: null,
            payment_status_presentation: {
                label: 'STATUS UNKNOWN',
                tone: 'unknown',
                icon: 'question',
            },
        });

        expect(unknownHtml).toContain('STATUS UNKNOWN');
        expect(unknownHtml).not.toContain('dashboard-payment-status--paid');
    });

    it('renders a service order badge and a red unpaid warning', () => {
        const html = buildLegacyPreviewSummaryHtml({
            ...preview,
            order_id: 'RD153099',
            order_type: 'service',
            order_type_label: 'Service Order',
            payment_status: 'unpaid',
            payment_status_presentation: {
                label: 'UNPAID',
                tone: 'unpaid',
                icon: 'x',
            },
            blocks_paid_legacy_import: true,
        });

        expect(html).toContain('dashboard-order-type--service');
        expect(html).toContain('Service Order');
        expect(html).toContain('dashboard-payment-status--unpaid');
        expect(html).toContain('dashboard-payment-status--alert');
        expect(html).toContain('data-legacy-payment-warning');
        expect(html).toContain('Payment Failed / Unpaid — Do not assign Ref. No. until payment is received');
        expect(html).not.toContain('dashboard-payment-status--paid');
    });
});
