<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Enums\EInvoiceIssuancePolicyMode;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceDocumentType;
use App\Enums\StatutoryInvoiceSourceType;
use App\Enums\StatutoryInvoiceStatus;
use App\Models\StatutoryInvoice;
use App\Models\StatutoryInvoiceItem;
use App\Services\StatutoryInvoice\EInvoiceEligibility;
use App\Services\StatutoryInvoice\EInvoiceInputReadiness;
use App\Services\StatutoryInvoice\EInvoiceIrnPayloadMapper;
use App\Services\StatutoryInvoice\EInvoiceIssuancePolicy;
use App\Services\StatutoryInvoice\RdServiceStatutoryDisplayName;
use App\Services\StatutoryInvoice\ServiceSacResolver;
use App\Services\StatutoryInvoice\ServiceStatutoryClassification;
use App\Services\StatutoryInvoice\Whitebooks\WhitebooksNicPayloadFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeskServiceSac998529And998313ClassificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'statutory_invoices.einvoice.issuance_policy' => EInvoiceIssuancePolicyMode::AllEligibleB2b->value,
            'statutory_invoices.legal_name' => 'Phil Technologies (P) Limited',
            'statutory_invoices.location_series.locations.delhi.gstin' => '07AAICP1128M1Z9',
            'statutory_invoices.location_series.locations.delhi.pin' => '110019',
            'statutory_invoices.location_series.locations.delhi.loc' => 'New Delhi',
        ]);
        $this->app->forgetInstance(EInvoiceIssuancePolicy::class);
        $this->app->forgetInstance(EInvoiceEligibility::class);
    }

    public function test_desk_service_sac_998529_passes_readiness_and_keeps_issued_sac_on_irp_payload(): void
    {
        $this->assertDeskServiceSacClassifiesForIrn(
            '998529',
            'desk_it_consulting_issued_998529',
            'INV-07671179',
        );
    }

    public function test_desk_service_sac_998313_passes_readiness_and_uses_oth_on_irp_payload(): void
    {
        $this->assertDeskServiceSacClassifiesForIrn(
            '998313',
            'desk_it_consulting',
            'INV-DESK-998313',
        );
    }

    public function test_issued_998529_description_is_not_rewritten_to_998313(): void
    {
        $description = 'IT Consulting & Support Service - MFS110 RD 1YR';

        $this->assertSame('998529', (new ServiceSacResolver)->resolve(
            'desk_service',
            null,
            $description,
            '998529',
        ));

        $profile = (new ServiceStatutoryClassification)->profileForCommerceLine(
            'desk_service',
            null,
            $description,
            '998529',
        );

        $this->assertNotNull($profile);
        $this->assertSame('998529', $profile->sac);
        $this->assertSame('desk_it_consulting_issued_998529', $profile->serviceKey);
        $this->assertSame('Y', $profile->isServc);
        $this->assertSame('OTH', $profile->uqc);
    }

    public function test_unmapped_sac_999999_with_null_sku_and_uqc_fails_closed(): void
    {
        $invoice = $this->makeDeskServiceInvoice('999999', 'INV-UNMAPPED-999999');

        $payload = app(EInvoiceIrnPayloadMapper::class)->map($invoice);
        $readiness = app(EInvoiceInputReadiness::class)->evaluate($invoice->fresh(['items']));

        $this->assertContains('missing_uqc', $payload->gaps);
        $this->assertContains('missing_is_servc', $payload->gaps);
        $this->assertNull($payload->items[0]['unit']);
        $this->assertNull($payload->items[0]['is_servc']);
        $this->assertSame('999999', $payload->items[0]['hsn_sac']);
        $this->assertFalse($payload->isSubmittable());
        $this->assertFalse($readiness->ready);
        $this->assertContains('missing_uqc', $readiness->blockedReasons);
        $this->assertContains('missing_is_servc', $readiness->blockedReasons);
        $this->assertNull((new WhitebooksNicPayloadFactory)->generateBody($payload));
        $this->assertSame('999999', $invoice->fresh('items')->items->first()?->hsn_sac);
    }

    public function test_storefront_rd_service_sac_normalization_is_unchanged(): void
    {
        $this->assertSame('998313', config('statutory_invoices.service_sac.rd_service.sac'));
        $this->assertSame(
            ['rdservice_in', 'rdservice_net', 'radiumbox_com'],
            config('statutory_invoices.service_sac.rd_service.channels'),
        );
        $this->assertNotContains(
            'desk_service',
            config('statutory_invoices.service_sac.rd_service.channels'),
        );
        $this->assertSame('IT Consulting & Support Service', RdServiceStatutoryDisplayName::canonical());

        $this->assertSame('998313', (new ServiceSacResolver)->resolve(
            'rdservice_in',
            null,
            'Information technology (IT) consulting & support services (SAC - 998313) - 1 Year Unlimited',
            '998314',
        ));
        $this->assertSame('84716050', (new ServiceSacResolver)->resolve(
            'desk_service',
            'RBMFS110L1',
            'IT Consulting & Support Service - MFS110 RD 1YR',
            '84716050',
        ));
    }

    private function assertDeskServiceSacClassifiesForIrn(string $sac, string $serviceKey, string $invoiceNumber): void
    {
        $description = 'IT Consulting & Support Service - MFS110 RD 1YR';
        $invoice = $this->makeDeskServiceInvoice($sac, $invoiceNumber, $description);

        $profile = (new ServiceStatutoryClassification)->profileForInvoiceItem(
            $invoice,
            $invoice->items->first(),
        );
        $this->assertNotNull($profile);
        $this->assertSame($sac, $profile->sac);
        $this->assertSame($serviceKey, $profile->serviceKey);
        $this->assertSame('Y', $profile->isServc);
        $this->assertSame('OTH', $profile->uqc);

        $payload = app(EInvoiceIrnPayloadMapper::class)->map($invoice->fresh(['items']));
        $readiness = app(EInvoiceInputReadiness::class)->evaluate($invoice->fresh(['items']));

        $this->assertTrue($readiness->ready, implode(',', $readiness->blockedReasons));
        $this->assertSame([], $readiness->blockedReasons);
        $this->assertTrue($payload->isSubmittable(), implode(',', $payload->gaps));
        $this->assertSame($sac, $payload->items[0]['hsn_sac']);
        $this->assertSame('Y', $payload->items[0]['is_servc']);
        $this->assertSame('OTH', $payload->items[0]['unit']);
        $this->assertNotContains('missing_uqc', $payload->gaps);
        $this->assertNotContains('missing_is_servc', $payload->gaps);

        $body = (new WhitebooksNicPayloadFactory)->generateBody($payload);
        $this->assertIsArray($body);
        $this->assertSame($sac, $body['ItemList'][0]['HsnCd'] ?? null);
        $this->assertSame('Y', $body['ItemList'][0]['IsServc'] ?? null);
        $this->assertSame('OTH', $body['ItemList'][0]['Unit'] ?? null);
        $this->assertSame($sac, $invoice->fresh('items')->items->first()?->hsn_sac);
        $this->assertNull($invoice->fresh('items')->items->first()?->uqc);
    }

    private function makeDeskServiceInvoice(
        string $sac,
        string $invoiceNumber,
        string $description = 'IT Consulting & Support Service - MFS110 RD 1YR',
    ): StatutoryInvoice {
        $invoice = StatutoryInvoice::query()->create([
            'invoice_number' => $invoiceNumber,
            'document_type' => StatutoryInvoiceDocumentType::TaxInvoice,
            'status' => StatutoryInvoiceStatus::Issued,
            'channel' => StatutoryInvoiceChannel::DeskService,
            'source_type' => StatutoryInvoiceSourceType::ServiceOrder,
            'source_id' => 'SVC-'.$sac,
            'idempotency_key' => 'statutory:desk-service:'.$sac.':'.$invoiceNumber,
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'Phil Technologies (P) Limited',
            'buyer_name' => 'Buyer Industries',
            'buyer_gstin' => '27AAAAA0000A1Z5',
            'billing_address' => 'Pune address',
            'billing_address_structured' => [
                'line1' => 'Line 1',
                'city' => 'Pune',
                'state' => 'Maharashtra',
                'pincode' => '411001',
            ],
            'place_of_supply_state' => 'Maharashtra',
            'taxable_value' => '100.00',
            'discount' => '0.00',
            'tax_total' => '18.00',
            'cgst' => '0.00',
            'sgst' => '0.00',
            'igst' => '18.00',
            'rounding' => '0.00',
            'invoice_value' => '118.00',
            'issued_at' => '2026-12-05 12:00:00',
        ]);

        StatutoryInvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'line_no' => 1,
            'sku' => null,
            'description' => $description,
            'hsn_sac' => $sac,
            'uqc' => null,
            'qty' => 1,
            'unit_price' => '100.00',
            'discount' => '0.00',
            'gst_percentage' => '18.00',
            'taxable_value' => '100.00',
            'tax_total' => '18.00',
            'cgst' => '0.00',
            'sgst' => '0.00',
            'igst' => '18.00',
            'line_total' => '118.00',
        ]);

        return $invoice->fresh(['items']);
    }
}
