<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Models\CommerceOrderItem;
use App\Support\HardwareFulfilment\HardwareConfigurableVariantDisplay;
use Tests\TestCase;

class HardwareConfigurableVariantDisplayTest extends TestCase
{
    public function test_format_is_deterministic_for_mantra_mfs(): void
    {
        $this->assertSame(
            'Mantra MFS 110 1R 1W U',
            HardwareConfigurableVariantDisplay::format('Mantra MFS', '110', 1, 1, 'U'),
        );
        $this->assertSame(
            'Mantra MFS 110 2R 3W C',
            HardwareConfigurableVariantDisplay::format('Mantra MFS', '110', 2, 3, 'C'),
        );
        $this->assertSame(
            'Mantra MFS 100 1R 2W U',
            HardwareConfigurableVariantDisplay::format('Mantra MFS', '100', 1, 2, 'U'),
        );
    }

    public function test_item_110_1_1_u_uses_stored_fks(): void
    {
        $item = $this->item(946, 1119, 1120, 1126, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertSame('Mantra MFS 110 1R 1W U', HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame('Mantra MFS 110 1R 1W U', HardwareConfigurableVariantDisplay::label($item));
        $this->assertSame(
            'Mantra MFS 110 L1 Fingerprint Scanner (1 Year RD Service, 1 Year Warranty, USB OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true),
        );
        $this->assertStringNotContainsString('#1119', HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true));
    }

    public function test_item_110_2_3_c_uses_stored_fks(): void
    {
        $item = $this->item(946, 1121, 1125, 1724, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertSame('Mantra MFS 110 2R 3W C', HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame(
            'Mantra MFS 110 L1 Fingerprint Scanner (2 Years RD Service, 3 Years Warranty, Type-C OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item),
        );
    }

    public function test_item_100_1_2_u_uses_stored_fks(): void
    {
        $item = $this->item(945, 989, 993, 995, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertSame('Mantra MFS 100 1R 2W U', HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame(
            'Mantra MFS 100 L1 Fingerprint Scanner (1 Year RD Service, 2 Years Warranty, USB OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item),
        );
    }

    public function test_rbp3164_usb_plus_type_c_resolves_operator_and_invoice_labels(): void
    {
        $item = $this->item(946, 1124, 1125, 1127, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertSame('Mantra MFS 110 3R 3W U+C', HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame('Mantra MFS 110 3R 3W U+C', HardwareConfigurableVariantDisplay::operatorLabel($item));
        $this->assertSame(
            'Mantra MFS 110 L1 Fingerprint Scanner (3 Years RD Service, 3 Years Warranty, USB+Type-C OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true),
        );
        $this->assertStringNotContainsString('#1124', HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true));
        $this->assertStringNotContainsString('bundled RD', HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true));
    }

    public function test_usb_plus_type_c_option_996_resolves_for_mantra_mfs_100(): void
    {
        $item = $this->item(945, 989, 992, 996, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertSame('Mantra MFS 100 1R 1W U+C', HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame(
            'Mantra MFS 100 L1 Fingerprint Scanner (1 Year RD Service, 1 Year Warranty, USB+Type-C OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item),
        );
    }

    public function test_partial_attributes_keep_known_rd_and_warranty_when_otg_is_unknown(): void
    {
        $item = $this->item(946, 1124, 1125, 9999, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertNull(HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame(
            'Mantra MFS 110 L1 Fingerprint Scanner (3 Years RD Service, 3 Years Warranty)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true),
        );
    }

    public function test_incomplete_variant_keeps_existing_description_for_operator_label(): void
    {
        $item = $this->item(946, 1119, null, null, 'Mantra MFS 100 / 110 L1 Fingerprint Scanner');

        $this->assertNull(HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame(
            'Mantra MFS 100 / 110 L1 Fingerprint Scanner',
            HardwareConfigurableVariantDisplay::label($item),
        );
        $this->assertSame(
            'Mantra MFS 110 L1 Fingerprint Scanner (1 Year RD Service)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true),
        );
    }

    public function test_unknown_bundled_rd_uses_plain_english_when_annotated(): void
    {
        $item = $this->item(951, 88, null, null, 'MSO1300');

        $this->assertSame(
            'MSO1300 (Bundled RD Service)',
            HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true),
        );
        $this->assertSame(
            'MSO1300',
            HardwareConfigurableVariantDisplay::invoiceDescription($item),
        );
        $this->assertStringNotContainsString('#88', HardwareConfigurableVariantDisplay::invoiceDescription($item, annotateBundledRd: true));
    }

    public function test_non_mantra_bundled_devices_display_rd_warranty_and_otg(): void
    {
        $morpho = $this->item(951, 962, 965, 967, 'Morpho MSO 1300 E3 L1 Fingerprint Scanner');
        $startek = $this->item(970, 982, 985, 987, 'StarTek FM220 L1 Fingerprint Scanner');

        $this->assertSame(
            'Morpho MSO 1300 E3 L1 Fingerprint Scanner (3 Years RD Service, 3 Years Warranty, USB+Type-C OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($morpho, annotateBundledRd: true),
        );
        $this->assertSame(
            'StarTek FM220 L1 Fingerprint Scanner (3 Years RD Service, 3 Years Warranty, USB+Type-C OTG)',
            HardwareConfigurableVariantDisplay::invoiceDescription($startek, annotateBundledRd: true),
        );
        $this->assertNull(HardwareConfigurableVariantDisplay::forItem($morpho));
        $this->assertSame('Morpho MSO 1300 E3 L1 Fingerprint Scanner', HardwareConfigurableVariantDisplay::label($morpho));
    }

    public function test_non_mfs_model_is_unchanged(): void
    {
        $item = $this->item(951, 88, null, null, 'MSO1300');

        $this->assertNull(HardwareConfigurableVariantDisplay::forItem($item));
        $this->assertSame('MSO1300', HardwareConfigurableVariantDisplay::label($item));
    }

    public function test_replacement_cable_model_ids_use_verified_static_labels(): void
    {
        $labels = [
            1409 => 'Mantra MFS110 Type-C',
            1410 => 'Mantra MFS110 USB',
            1419 => 'Morpho Type-C',
            1420 => 'Morpho USB',
            1421 => 'Access FM220 Type-C',
            1422 => 'Access FM220 USB',
        ];

        foreach ($labels as $modelId => $label) {
            $item = $this->item($modelId, null, null, null, 'Biometric Replacement Cable');

            $this->assertSame($label, HardwareConfigurableVariantDisplay::label($item), "model {$modelId}");
            $this->assertSame($label.' Cable', HardwareConfigurableVariantDisplay::operatorLabel($item), "model {$modelId}");
            $this->assertSame($label, HardwareConfigurableVariantDisplay::invoiceDescription($item), "model {$modelId}");
        }
    }

    public function test_operator_label_appends_cable_designation_for_replacement_cables(): void
    {
        $typeC = $this->item(1409, null, null, null, 'Biometric Replacement Cable');
        $usb = $this->item(1410, null, null, null, 'Biometric Replacement Cable');

        $this->assertSame('Mantra MFS110 Type-C Cable', HardwareConfigurableVariantDisplay::operatorLabel($typeC));
        $this->assertSame('Mantra MFS110 USB Cable', HardwareConfigurableVariantDisplay::operatorLabel($usb));
    }

    public function test_replacement_cable_invoice_description_remains_without_cable_suffix(): void
    {
        $typeC = $this->item(1409, null, null, null, 'Biometric Replacement Cable');
        $usb = $this->item(1410, null, null, null, 'Biometric Replacement Cable');

        $this->assertSame('Mantra MFS110 Type-C', HardwareConfigurableVariantDisplay::invoiceDescription($typeC));
        $this->assertSame('Mantra MFS110 USB', HardwareConfigurableVariantDisplay::invoiceDescription($usb));
    }

    public function test_replacement_cable_operator_designation_is_idempotent(): void
    {
        $item = $this->item(1409, null, null, null, 'Biometric Replacement Cable');
        $item->variant = 'Mantra MFS110 Type-C Cable';

        $this->assertSame('Mantra MFS110 Type-C Cable', HardwareConfigurableVariantDisplay::operatorLabel($item));
    }

    public function test_wm112_mouse_label_is_unchanged_without_cable_suffix(): void
    {
        $this->assertSame(
            'Dell WM112 Wireless Optical Mouse (Black)',
            HardwareConfigurableVariantDisplay::label($this->item(340, null, null, null, 'Biometric Replacement Cable')),
        );
    }

    public function test_generic_replacement_cable_without_model_id_is_ambiguous(): void
    {
        $item = $this->item(0, null, null, null, 'Biometric Replacement Cable');
        $item->model_id = null;

        $this->assertSame('Exact variant unavailable', HardwareConfigurableVariantDisplay::label($item));
    }

    public function test_handoff_variant_field_is_preferred_over_generic_description(): void
    {
        $item = $this->item(1410, null, null, null, 'Biometric Replacement Cable');
        $item->variant = 'Mantra MFS110 USB';

        $this->assertSame('Mantra MFS110 USB', HardwareConfigurableVariantDisplay::label($item));
        $this->assertSame('Mantra MFS110 USB Cable', HardwareConfigurableVariantDisplay::operatorLabel($item));
    }

    public function test_verified_token_and_camera_model_ids(): void
    {
        $this->assertSame(
            'Feitian ePass HYP2003 Auto USB Token',
            HardwareConfigurableVariantDisplay::label($this->item(347, null, null, null, 'USB Token')),
        );
        $this->assertSame(
            'BioEnable C600 Face Camera · C600',
            HardwareConfigurableVariantDisplay::label($this->item(1749, null, null, null, 'BioEnable C600')),
        );
    }

    private function item(
        int $modelId,
        ?int $rdserviceid,
        ?int $amcid,
        ?int $otgid,
        string $description,
    ): CommerceOrderItem {
        $item = new CommerceOrderItem;
        $item->model_id = $modelId;
        $item->rdserviceid = $rdserviceid;
        $item->amcid = $amcid;
        $item->otgid = $otgid;
        $item->description = $description;

        return $item;
    }
}
