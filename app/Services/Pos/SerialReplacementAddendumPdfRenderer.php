<?php

namespace App\Services\Pos;

use App\Enums\PosSerialSwapReturnedCondition;
use App\Models\InventorySale;
use App\Models\InventorySaleLine;
use App\Models\PosCustomerRequestedSerialExchange;
use App\Services\StatutoryInvoice\StatutoryInvoicePdfAssetException;
use App\Services\StatutoryInvoice\StatutoryLocationSeries;
use App\Services\StatutoryInvoice\StatutorySellerIdentity;

/**
 * One-page serial replacement addendum. Does not read or write statutory invoice rows.
 */
class SerialReplacementAddendumPdfRenderer
{
    public const TITLE = 'SERIAL REPLACEMENT ADDENDUM';

    public const RETURNED_MARK = 'Returned / Warranty Closed for this Order';

    public const REPLACEMENT_MARK = 'Active / Warranty Transferred';

    public const STATUTORY_FOOTNOTE = 'Equal-value 1-for-1 unit serial replacement (₹0 value / GST change). Original Tax Invoice remains unchanged for GST records. Returned serial is no longer associated with this order.';

    private const PAGE_WIDTH = 595.0;

    private const PAGE_HEIGHT = 842.0;

    private const MARGIN = 36.0;

    private const CONTENT_RIGHT = 559.0;

    private const NAVY_R = 0.145;

    private const NAVY_G = 0.227;

    private const NAVY_B = 0.373;

    private const LOGO_MAX_WIDTH = 132.0;

    private const LOGO_MAX_HEIGHT = 36.0;

    private const STAMP_MAX_WIDTH = 84.0;

    private const STAMP_MAX_HEIGHT = 48.0;

    /** @var array<string, array{width: int, height: int, data: string}> */
    private array $embeddedImages = [];

    public function __construct(
        private readonly StatutorySellerIdentity $sellers,
        private readonly StatutoryLocationSeries $locations,
    ) {}

    public function render(InventorySale $sale, PosCustomerRequestedSerialExchange $exchange): string
    {
        $this->embeddedImages = [];
        $this->prepareEmbeddedImages();
        $stream = $this->page($sale, $exchange).$this->pageFooter();

        return $this->assemble([$stream]);
    }

    private function page(InventorySale $sale, PosCustomerRequestedSerialExchange $exchange): string
    {
        $sale->loadMissing(['branch', 'customer', 'statutoryInvoice', 'serials.serial']);
        $exchange->loadMissing([
            'originalSerial.product',
            'replacementSerial',
            'performedBy',
            'saleSerialAssignment.line.product',
            'saleSerialAssignment.line.variant',
        ]);

        $ops = [];
        $y = $this->letterhead($ops, $sale);
        $y = $this->referenceBox($ops, $sale, $exchange, $y);
        $y = $this->buyerBox($ops, $sale, $y);
        $y = $this->replacementTable($ops, $exchange, $y);
        $y = $this->activeSerials($ops, $sale, $y);
        $y = $this->footnote($ops, $y);
        $this->signature($ops, $sale, $y);

        return implode('', $ops);
    }

    /**
     * @param  list<string>  $ops
     */
    private function letterhead(array &$ops, InventorySale $sale): float
    {
        $seller = $this->seller($sale);
        $ops[] = $this->logoMark(self::MARGIN, 816.0);
        $ops[] = $this->rightText(self::CONTENT_RIGHT, 796.0, self::TITLE, 11, true, self::NAVY_R, self::NAVY_G, self::NAVY_B);
        $ops[] = $this->rightText(self::CONTENT_RIGHT, 782.0, 'Not a tax invoice', 8, false, 0.32, 0.32, 0.32);

        $y = 756.0;
        $ops[] = $this->text(self::MARGIN, $y, $seller['legal_name'], 10, true, self::NAVY_R, self::NAVY_G, self::NAVY_B);
        $y -= 14;
        foreach (array_slice($this->wrap($seller['address'], 340, 8), 0, 2) as $line) {
            if ($line === '-') {
                continue;
            }
            $ops[] = $this->text(self::MARGIN, $y, $line, 8, false, 0.22, 0.22, 0.22);
            $y -= 11;
        }

        $contact = implode('  |  ', array_filter([
            $this->nullable(config('statutory_invoices.contact_email')),
            $this->nullable(config('statutory_invoices.contact_phone')),
        ]));
        if ($contact !== '') {
            $ops[] = $this->text(self::MARGIN, $y, $contact, 8, false, 0.22, 0.22, 0.22);
            $y -= 11;
        }
        if ($seller['gstin'] !== '') {
            $ops[] = $this->text(self::MARGIN, $y, 'GSTIN '.$seller['gstin'], 8, false, 0.18, 0.18, 0.18);
            $y -= 11;
        }
        if ($seller['cin'] !== '') {
            $ops[] = $this->text(self::MARGIN, $y, 'CIN: '.$seller['cin'], 8, false, 0.18, 0.18, 0.18);
            $y -= 11;
        }

        $y -= 2;
        $ops[] = $this->hairline(self::MARGIN, $y, self::CONTENT_RIGHT, 0.82);

        return $y - 14;
    }

    /**
     * @param  list<string>  $ops
     */
    private function referenceBox(array &$ops, InventorySale $sale, PosCustomerRequestedSerialExchange $exchange, float $top): float
    {
        $height = 88.0;
        $bottom = $top - $height;
        $mid = self::MARGIN + 250;
        $ops[] = $this->card(self::MARGIN, $bottom, self::CONTENT_RIGHT - self::MARGIN, $height);
        $ops[] = $this->text(self::MARGIN + 8, $top - 14, 'Reference', 8, true, self::NAVY_R, self::NAVY_G, self::NAVY_B);

        $left = [
            ['Original Tax Invoice No. & Date', $this->invoiceReference($sale)],
            ['Order ID', (string) ($sale->sale_no ?: '-')],
        ];
        $right = [
            ['Replacement Date (IST)', $exchange->executed_at?->timezone('Asia/Kolkata')->format('d M Y, H:i') ?: '-'],
            ['Approved By', $this->actorName($exchange)],
        ];
        $this->pairColumn($ops, self::MARGIN + 8, $top - 30, $left);
        $this->pairColumn($ops, $mid, $top - 30, $right);

        return $bottom - 10;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs
     * @param  list<string>  $ops
     */
    private function pairColumn(array &$ops, float $x, float $y, array $pairs): void
    {
        foreach ($pairs as [$label, $value]) {
            $ops[] = $this->text($x, $y, $label, 7, false, 0.38, 0.38, 0.38);
            $ops[] = $this->text($x, $y - 12, $value, 9, true, 0.12, 0.12, 0.12);
            $y -= 28;
        }
    }

    /**
     * @param  list<string>  $ops
     */
    private function buyerBox(array &$ops, InventorySale $sale, float $top): float
    {
        $addressLines = array_slice($this->wrap((string) ($sale->billing_address ?: '-'), 470, 8), 0, 2);
        $height = 36 + (12 * count($addressLines)) + 24;
        $bottom = $top - $height;
        $ops[] = $this->card(self::MARGIN, $bottom, self::CONTENT_RIGHT - self::MARGIN, $height);
        $y = $top - 14;
        $ops[] = $this->text(self::MARGIN + 8, $y, 'Buyer Details', 8, true, self::NAVY_R, self::NAVY_G, self::NAVY_B);
        $y -= 14;
        $ops[] = $this->text(self::MARGIN + 8, $y, $sale->displayBuyerName(), 9, true);
        $y -= 12;
        foreach ($addressLines as $line) {
            $ops[] = $this->text(self::MARGIN + 8, $y, $line, 8, false, 0.2, 0.2, 0.2);
            $y -= 11;
        }
        $phone = trim((string) ($sale->customer?->phone ?: '-'));
        $gstin = trim((string) ($sale->buyer_gstin ?: '-'));
        $ops[] = $this->text(self::MARGIN + 8, $y, 'Phone '.$phone.'    GSTIN '.$gstin, 8, false, 0.2, 0.2, 0.2);

        return $bottom - 10;
    }

    /**
     * @param  list<string>  $ops
     */
    private function replacementTable(array &$ops, PosCustomerRequestedSerialExchange $exchange, float $top): float
    {
        $rows = [
            ['Product / SKU', $this->productLabel($exchange)],
            ['Returned Serial', trim((string) ($exchange->originalSerial?->serial_number ?: '-'))],
            ['', self::RETURNED_MARK],
            ['Replacement Serial', trim((string) ($exchange->replacementSerial?->serial_number ?: '-'))],
            ['', self::REPLACEMENT_MARK],
            ['Condition', $this->conditionLabel($exchange)],
            ['Reason', trim((string) ($exchange->exchange_reason ?: '-'))],
        ];

        $prepared = [];
        $rowHeights = [];
        foreach ($rows as [$label, $value]) {
            $lines = $this->wrap($value, 340, 8);
            $prepared[] = [$label, $lines];
            $rowHeights[] = max(16.0, (11.0 * count($lines)) + 6);
        }
        $height = 40.0 + array_sum($rowHeights);
        $bottom = $top - $height;
        $ops[] = $this->card(self::MARGIN, $bottom, self::CONTENT_RIGHT - self::MARGIN, $height);
        $ops[] = $this->fill(self::MARGIN, $top - 18, self::CONTENT_RIGHT - self::MARGIN, 18, self::NAVY_R, self::NAVY_G, self::NAVY_B);
        $ops[] = $this->text(self::MARGIN + 8, $top - 13, 'Replacement', 8, true, 1, 1, 1);

        $y = $top - 34;
        $labelX = self::MARGIN + 8;
        $valueX = self::MARGIN + 150;
        foreach ($prepared as $index => [$label, $lines]) {
            if ($label !== '') {
                $ops[] = $this->text($labelX, $y, $label, 8, true, 0.28, 0.28, 0.28);
            }
            $lineY = $y;
            foreach ($lines as $line) {
                $muted = $line === self::RETURNED_MARK || $line === self::REPLACEMENT_MARK;
                $ops[] = $this->text($valueX, $lineY, $line, 8, ! $muted, $muted ? 0.32 : 0.1, $muted ? 0.32 : 0.1, $muted ? 0.32 : 0.1);
                $lineY -= 11;
            }
            $y -= $rowHeights[$index];
        }

        return $bottom - 12;
    }

    /**
     * @param  list<string>  $ops
     */
    private function activeSerials(array &$ops, InventorySale $sale, float $top): float
    {
        $serials = $this->activeSerialNumbers($sale);
        $lines = $serials === []
            ? ['-']
            : array_map(
                static fn (string $serial, int $index): string => ($index + 1).'. '.$serial,
                $serials,
                array_keys($serials),
            );
        $columns = count($lines) > 16 ? 4 : (count($lines) > 6 ? 2 : 1);
        $rows = (int) ceil(count($lines) / $columns);
        $height = 28 + (12 * $rows);
        $bottom = $top - $height;
        $ops[] = $this->card(self::MARGIN, $bottom, self::CONTENT_RIGHT - self::MARGIN, $height);
        $ops[] = $this->text(self::MARGIN + 8, $top - 14, 'Active Serials on Order After Swap', 8, true, self::NAVY_R, self::NAVY_G, self::NAVY_B);
        $colWidth = (self::CONTENT_RIGHT - self::MARGIN - 16) / $columns;
        foreach ($lines as $index => $line) {
            $column = $index % $columns;
            $row = intdiv($index, $columns);
            $ops[] = $this->text(self::MARGIN + 8 + ($column * $colWidth), $top - 28 - ($row * 12), $line, 9, true);
        }

        return $bottom - 12;
    }

    /**
     * @param  list<string>  $ops
     */
    private function footnote(array &$ops, float $top): float
    {
        $lines = [];
        foreach (preg_split('/(?<=\.)\s+/', $this->ascii(self::STATUTORY_FOOTNOTE)) ?: [] as $sentence) {
            foreach ($this->wrap($sentence, 500, 8) as $line) {
                $lines[] = $line;
            }
        }
        $height = 16 + (11 * count($lines));
        $bottom = $top - $height;
        $ops[] = $this->card(self::MARGIN, $bottom, self::CONTENT_RIGHT - self::MARGIN, $height);
        $y = $top - 14;
        foreach ($lines as $line) {
            $ops[] = $this->text(self::MARGIN + 8, $y, $line, 8, false, 0.2, 0.2, 0.2);
            $y -= 11;
        }

        return $bottom - 8;
    }

    /**
     * @param  list<string>  $ops
     */
    private function signature(array &$ops, InventorySale $sale, float $top): void
    {
        $signX = 400.0;
        $closingTop = $top;
        $legal = $this->seller($sale)['legal_name'];
        $ops[] = $this->text($signX, $closingTop, 'For '.$legal, 7, true, self::NAVY_R, self::NAVY_G, self::NAVY_B);
        $stampTop = $closingTop - 8;
        $ops[] = $this->stampMark($signX, $stampTop);
        $ops[] = $this->text($signX, $stampTop - self::STAMP_MAX_HEIGHT - 6, 'Authorized Signatory', 7, true, 0.22, 0.22, 0.22);
    }

    /**
     * @return list<string>
     */
    private function activeSerialNumbers(InventorySale $sale): array
    {
        return $sale->serials()
            ->with('serial')
            ->orderBy('id')
            ->get()
            ->map(fn ($assignment): string => trim((string) ($assignment->serial?->serial_number ?? '')))
            ->filter(fn (string $serial): bool => $serial !== '')
            ->values()
            ->all();
    }

    private function invoiceReference(InventorySale $sale): string
    {
        $invoice = $sale->statutoryInvoice;
        $number = trim((string) ($invoice?->invoice_number ?? ''));
        if ($invoice === null || $number === '') {
            return 'Internal Receipt';
        }

        $issued = $invoice->issued_at?->timezone('Asia/Kolkata')->format('d M Y');

        return $issued ? $number.' · '.$issued : $number;
    }

    private function actorName(PosCustomerRequestedSerialExchange $exchange): string
    {
        $name = trim((string) ($exchange->performedBy?->name ?? ''));

        return $name !== '' ? $name : 'Admin';
    }

    private function productLabel(PosCustomerRequestedSerialExchange $exchange): string
    {
        $line = $exchange->saleSerialAssignment?->line;
        if ($line instanceof InventorySaleLine) {
            $line->loadMissing(['product', 'variant']);

            return $line->catalogLabel();
        }

        $product = $exchange->originalSerial?->product;
        $sku = trim((string) ($product?->sku ?? ''));
        $name = trim((string) ($product?->name ?? ''));

        return trim($sku.($sku !== '' && $name !== '' ? ' — ' : '').$name) ?: '-';
    }

    private function conditionLabel(PosCustomerRequestedSerialExchange $exchange): string
    {
        return match ($exchange->returned_unit_condition) {
            PosSerialSwapReturnedCondition::Resaleable => 'Resaleable',
            PosSerialSwapReturnedCondition::Defective => 'Defective',
            default => '-',
        };
    }

    /**
     * @return array{legal_name: string, gstin: string, address: string, cin: string}
     */
    private function seller(InventorySale $sale): array
    {
        $location = $this->locations->resolveFromBranchCode($sale->branch?->code);
        $profile = $this->sellers->tryForLocation($location);
        $configured = $location !== null ? ($this->locations->locations()[$location] ?? null) : null;
        $configuredGstin = is_array($configured) ? $this->nullable($configured['gstin'] ?? null) : null;
        $configuredAddress = is_array($configured) ? $this->nullable($configured['address'] ?? null) : null;

        return [
            'legal_name' => $profile?->legalName
                ?: $this->nullable(config('statutory_invoices.legal_name'))
                ?: $this->nullable($sale->statutoryInvoice?->seller_name)
                ?: 'Phil Technologies (P) Limited',
            'gstin' => $profile?->gstin
                ?: $configuredGstin
                ?: $this->nullable($sale->statutoryInvoice?->seller_gstin)
                ?: $this->nullable($sale->branch?->gstin)
                ?: '',
            'address' => $profile?->address
                ?: $configuredAddress
                ?: $this->nullable($sale->branch?->name)
                ?: '',
            'cin' => strtoupper((string) ($this->nullable(config('branding.cin')) ?? '')),
        ];
    }

    private function pageFooter(): string
    {
        $ops = [];
        $ops[] = $this->hairline(self::MARGIN, 40, self::CONTENT_RIGHT, 0.82);
        $ops[] = $this->text(self::MARGIN, 28, 'This addendum does not amend the original tax invoice.', 7, false, 0.42, 0.42, 0.42);
        $ops[] = $this->rightText(self::CONTENT_RIGHT, 28, 'Page 1 of 1', 7, false, 0.38, 0.38, 0.38);

        return implode('', $ops);
    }

    /**
     * @param  list<string>  $contents
     */
    private function assemble(array $contents): string
    {
        $pageCount = count($contents);
        $regularFont = 3 + ($pageCount * 2);
        $boldFont = $regularFont + 1;
        $imageObjectIds = [];
        $nextObjectId = $boldFont + 1;
        foreach (array_keys($this->embeddedImages) as $name) {
            $imageObjectIds[$name] = $nextObjectId++;
        }

        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) {
            $kids[] = (3 + ($i * 2)).' 0 R';
        }

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pageCount.' >>',
        ];

        $xobjectResource = '';
        if ($imageObjectIds !== []) {
            $pairs = [];
            foreach ($imageObjectIds as $name => $objectId) {
                $pairs[] = '/'.$name.' '.$objectId.' 0 R';
            }
            $xobjectResource = ' /XObject << '.implode(' ', $pairs).' >>';
        }

        for ($i = 0; $i < $pageCount; $i++) {
            $contentObject = 4 + ($i * 2);
            $resources = sprintf(
                '/Font << /F1 %d 0 R /F2 %d 0 R >>%s',
                $regularFont,
                $boldFont,
                $xobjectResource,
            );
            $objects[] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.0F %.0F] /Contents %d 0 R /Resources << %s >> >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $contentObject,
                $resources,
            );
            $objects[] = '<< /Length '.strlen($contents[$i])." >>\nstream\n".$contents[$i].'endstream';
        }

        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        foreach ($this->embeddedImages as $image) {
            $objects[] = '<< /Type /XObject /Subtype /Image /Width '.$image['width']
                .' /Height '.$image['height']
                .' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '
                .strlen($image['data'])
                ." >>\nstream\n".$image['data']."\nendstream";
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n".$xref."\n%%EOF\n";

        return $pdf;
    }

    private function logoMark(float $x, float $topY): string
    {
        return $this->imageDraw('Logo', $x, $topY, self::LOGO_MAX_WIDTH, self::LOGO_MAX_HEIGHT);
    }

    private function stampMark(float $x, float $topY): string
    {
        return $this->imageDraw('Stamp', $x, $topY, self::STAMP_MAX_WIDTH, self::STAMP_MAX_HEIGHT);
    }

    private function imageDraw(string $name, float $x, float $topY, float $maxWidth, float $maxHeight): string
    {
        $image = $this->embeddedImages[$name] ?? null;
        if ($image === null) {
            throw new StatutoryInvoicePdfAssetException('Embedded invoice image missing: '.$name);
        }

        $scale = min($maxWidth / $image['width'], $maxHeight / $image['height']);
        $drawW = $image['width'] * $scale;
        $drawH = $image['height'] * $scale;

        return sprintf("q\n%.3F 0 0 %.3F %.3F %.3F cm\n/%s Do\nQ\n", $drawW, $drawH, $x, $topY - $drawH, $name);
    }

    private function prepareEmbeddedImages(): void
    {
        $this->embeddedImages['Logo'] = $this->rasterBrandAsset($this->brandAssetPath('logo', 'brand/logo.png'), 480);
        $this->embeddedImages['Stamp'] = $this->rasterBrandAsset($this->brandAssetPath('stamp', 'brand/stamp-bgr.png'), 360);
    }

    private function brandAssetPath(string $key, string $defaultRelative): string
    {
        $configured = config('branding.'.$key);
        $relative = is_string($configured) && $configured !== '' ? $configured : $defaultRelative;
        $path = public_path($relative);
        if (! is_file($path)) {
            throw new StatutoryInvoicePdfAssetException('Authoritative invoice asset missing: '.$relative);
        }

        return $path;
    }

    /**
     * @return array{width: int, height: int, data: string}
     */
    private function rasterBrandAsset(string $path, int $maxRasterWidth): array
    {
        if (! extension_loaded('imagick') || ! class_exists(\Imagick::class)) {
            throw new StatutoryInvoicePdfAssetException('Imagick extension is required to render invoice brand assets.');
        }

        try {
            $image = new \Imagick;
            $image->setBackgroundColor(new \ImagickPixel('white'));
            $image->readImage($path);
            if ($image->getImageWidth() > $maxRasterWidth) {
                $image->resizeImage($maxRasterWidth, 0, \Imagick::FILTER_LANCZOS, 1);
            }
            $flattened = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            $image->destroy();
            $image = $flattened;
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(95);
            $result = [
                'width' => $image->getImageWidth(),
                'height' => $image->getImageHeight(),
                'data' => $image->getImageBlob(),
            ];
            $image->destroy();
        } catch (\Throwable $exception) {
            throw new StatutoryInvoicePdfAssetException(
                'Unable to rasterize invoice asset at '.$path.': '.$exception->getMessage(),
                previous: $exception,
            );
        }

        return $result;
    }

    private function text(
        float $x,
        float $y,
        string $text,
        int $size,
        bool $bold = false,
        float $r = 0,
        float $g = 0,
        float $b = 0,
    ): string {
        return sprintf(
            "BT\n/%s %d Tf\n%.3F %.3F %.3F rg\n1 0 0 1 %.2F %.2F Tm (%s) Tj\n0 0 0 rg\nET\n",
            $bold ? 'F2' : 'F1',
            $size,
            $r,
            $g,
            $b,
            $x,
            $y,
            $this->escape($text),
        );
    }

    private function rightText(
        float $right,
        float $y,
        string $text,
        int $size,
        bool $bold = false,
        float $r = 0,
        float $g = 0,
        float $b = 0,
    ): string {
        return $this->text($right - $this->textWidth($this->ascii($text), $size), $y, $text, $size, $bold, $r, $g, $b);
    }

    private function hairline(float $x1, float $y, float $x2, float $gray = 0.72): string
    {
        return sprintf(
            "q\n0.3 w\n%.3F %.3F %.3F RG\n%.2F %.2F m\n%.2F %.2F l\nS\nQ\n",
            $gray,
            $gray,
            $gray,
            $x1,
            $y,
            $x2,
            $y,
        );
    }

    private function card(float $x, float $y, float $w, float $h): string
    {
        return sprintf(
            "q\n0.5 w\n0.550 0.550 0.550 RG\n%.2F %.2F %.2F %.2F re\nS\nQ\n",
            $x,
            $y,
            $w,
            $h,
        );
    }

    private function fill(float $x, float $y, float $w, float $h, float $r, float $g, float $b): string
    {
        return sprintf("q\n%.3F %.3F %.3F rg\n%.2F %.2F %.2F %.2F re\nf\nQ\n", $r, $g, $b, $x, $y, $w, $h);
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, float $maxWidth, int $size): array
    {
        $clean = trim($this->ascii($text));
        if ($clean === '') {
            return ['-'];
        }

        $words = preg_split('/\s+/', $clean) ?: [$clean];
        $lines = [];
        $current = '';
        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;
            if ($this->textWidth($candidate, $size) <= $maxWidth) {
                $current = $candidate;

                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
            }
            $current = $word;
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? ['-'] : $lines;
    }

    private function textWidth(string $text, int $size): float
    {
        $widths = [
            ' ' => 278, '!' => 278, '"' => 355, '#' => 556, '$' => 556, '%' => 889, '&' => 667, '\'' => 191,
            '(' => 333, ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
            '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556,
            '8' => 556, '9' => 556, ':' => 278, ';' => 278, '<' => 584, '=' => 584, '>' => 584, '?' => 556,
            '@' => 1015, 'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778,
            'H' => 722, 'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556, 'M' => 833, 'N' => 722, 'O' => 778,
            'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944,
            'X' => 667, 'Y' => 667, 'Z' => 611,
            'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556, 'h' => 556,
            'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556, 'p' => 556,
            'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722, 'x' => 500,
            'y' => 500, 'z' => 500,
        ];
        $units = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $units += $widths[$text[$i]] ?? 556;
        }

        return ($units * $size) / 1000;
    }

    private function ascii(string $text): string
    {
        $mapped = strtr($text, [
            '—' => '-',
            '–' => '-',
            '−' => '-',
            '‘' => "'",
            '’' => "'",
            '“' => '"',
            '”' => '"',
            '₹' => 'Rs.',
            '×' => 'x',
            '•' => '-',
            '·' => '|',
            "\u{00A0}" => ' ',
        ]);
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $mapped) ?? $mapped;

        return preg_replace('/\s+/', ' ', $ascii) ?? $ascii;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->ascii($text));
    }

    private function nullable(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
