<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Models\ServiceCategory;
use App\Models\ServiceItem;
use App\Services\StatutoryInvoice\RdServiceStatutoryDisplayName;
use App\Services\StatutoryInvoice\StatutoryInvoiceScope;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RdServiceStatutoryDisplayNameTest extends TestCase
{
    public function test_canonical_name_and_sac_are_configured_separately(): void
    {
        $this->assertSame('IT Consulting & Support Service', RdServiceStatutoryDisplayName::canonical());
        $this->assertSame('998313', config('statutory_invoices.service_sac.rd_service.sac'));
    }

    public function test_legacy_channel_description_is_normalized_without_sac_suffix(): void
    {
        $legacy = 'Information technology (IT) consulting & support services (SAC - 998313) - (Sr. No. 10500255) - 1 Year Unlimited';

        $normalized = RdServiceStatutoryDisplayName::normalizeInvoiceDescription(
            $legacy,
            Carbon::parse(StatutoryInvoiceScope::STARTS_AT),
        );

        $this->assertSame(
            'IT Consulting & Support Service - (Sr. No. 10500255) - 1 Year Unlimited',
            $normalized,
        );
        $this->assertStringNotContainsString('SAC - 998313', $normalized);
        $this->assertStringNotContainsString('information technology', strtolower($normalized));
    }

    public function test_pre_september_commercial_date_preserves_legacy_description(): void
    {
        $legacy = 'Information technology (IT) consulting & support services (SAC - 998313) - 1 Year Unlimited';

        $this->assertSame(
            $legacy,
            RdServiceStatutoryDisplayName::normalizeInvoiceDescription(
                $legacy,
                Carbon::parse('2026-08-31 23:59:59'),
            ),
        );
    }

    public function test_missing_commercial_date_preserves_legacy_description(): void
    {
        $legacy = 'Information technology (IT) consulting & support services (SAC - 998313)';

        $this->assertSame($legacy, RdServiceStatutoryDisplayName::normalizeInvoiceDescription($legacy));
    }

    public function test_non_rd_service_description_is_unchanged(): void
    {
        $description = 'Future Service A';

        $this->assertSame(
            $description,
            RdServiceStatutoryDisplayName::normalizeInvoiceDescription(
                $description,
                Carbon::parse('2026-09-02 10:00:00'),
            ),
        );
    }

    public function test_empty_serial_placeholder_is_stripped_from_normalized_description(): void
    {
        $legacy = 'IT Consulting & Support Service - (Sr. No. ) - 2 Years Unlimited';

        $normalized = RdServiceStatutoryDisplayName::normalizeInvoiceDescription(
            $legacy,
            Carbon::parse(StatutoryInvoiceScope::STARTS_AT),
        );

        $this->assertSame('IT Consulting & Support Service - 2 Years Unlimited', $normalized);
    }

    public function test_apply_desk_order_serial_replaces_empty_placeholder_and_inserts_when_missing(): void
    {
        $withEmpty = 'IT Consulting & Support Service - (Sr. No. ) - 2 Years Unlimited';
        $this->assertSame(
            'IT Consulting & Support Service - (Sr. No. 9009099) - 2 Years Unlimited',
            RdServiceStatutoryDisplayName::applyDeskOrderSerial($withEmpty, '9009099'),
        );

        $without = 'IT Consulting & Support Service - 2 Years Unlimited';
        $this->assertSame(
            'IT Consulting & Support Service - (Sr. No. 9009099) - 2 Years Unlimited',
            RdServiceStatutoryDisplayName::applyDeskOrderSerial($without, '9009099'),
        );

        $this->assertStringContainsString(
            '(Sr. No. 10500255)',
            RdServiceStatutoryDisplayName::applyDeskOrderSerial(
                'IT Consulting & Support Service - (Sr. No. 10500255) - 1 Year Unlimited',
                '10500255',
            ),
        );
    }

    public function test_rd_service_catalog_item_uses_canonical_display_name(): void
    {
        $category = new ServiceCategory([
            'code' => 'rd_service',
            'name' => 'RD Service',
        ]);

        $item = new ServiceItem([
            'name' => 'Information technology (IT) consulting & support services (SAC - 998313)',
            'sac_code' => '998313',
        ]);
        $item->setRelation('category', $category);

        $this->assertSame('IT Consulting & Support Service', RdServiceStatutoryDisplayName::catalogName($item));
    }
}
