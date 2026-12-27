<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Enums\PosHistoricalPaymentMethod;
use App\Models\StatutoryInvoice;
use App\Services\StatutoryInvoice\StatutoryInvoicePaymentReconciliationService;
use PHPUnit\Framework\TestCase;

class StatutoryInvoicePaymentIdempotencyKeyTest extends TestCase
{
    public function test_short_reference_uses_legacy_key_format(): void
    {
        $invoice = new StatutoryInvoice;
        $invoice->id = 42;
        $service = new StatutoryInvoicePaymentReconciliationService;

        $key = $service->paymentInstallmentIdempotencyKey(
            invoice: $invoice,
            paymentDate: '2026-09-16',
            amount: 118.00,
            method: PosHistoricalPaymentMethod::HdfcM,
            reference: 'UTR-HDFC-M-0916',
        );

        $this->assertSame(
            'historical-pos-backfill:42:payment:UTR-HDFC-M-0916:118.00:2026-09-16',
            $key,
        );
    }

    public function test_long_reference_uses_bounded_hash_and_fits_prefixed_columns(): void
    {
        $invoice = new StatutoryInvoice;
        $invoice->id = 7;
        $service = new StatutoryInvoicePaymentReconciliationService;
        $reference = 'IMPS/NEFT/UTR '.str_repeat('9', 96).' HDFC';

        $key = $service->paymentInstallmentIdempotencyKey(
            invoice: $invoice,
            paymentDate: '2026-09-16',
            amount: 118.00,
            method: PosHistoricalPaymentMethod::HdfcM,
            reference: $reference,
        );

        $this->assertStringStartsWith('historical-pos-backfill:7:h:', $key);
        $this->assertLessThanOrEqual(120, strlen($key));
        $this->assertLessThanOrEqual(120, strlen('payment:'.$key));
        $this->assertLessThanOrEqual(120, strlen('alloc:'.$key));
    }

    public function test_long_reference_hash_is_deterministic(): void
    {
        $invoice = new StatutoryInvoice;
        $invoice->id = 7;
        $service = new StatutoryInvoicePaymentReconciliationService;
        $reference = str_repeat('B', 110);

        $first = $service->paymentInstallmentIdempotencyKey(
            invoice: $invoice,
            paymentDate: '2026-09-16',
            amount: 118.00,
            method: PosHistoricalPaymentMethod::HdfcM,
            reference: $reference,
        );
        $second = $service->paymentInstallmentIdempotencyKey(
            invoice: $invoice,
            paymentDate: '2026-09-16',
            amount: 118.00,
            method: PosHistoricalPaymentMethod::HdfcM,
            reference: $reference,
        );

        $this->assertSame($first, $second);
    }
}
