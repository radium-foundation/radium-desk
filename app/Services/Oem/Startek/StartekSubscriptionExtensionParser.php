<?php

namespace App\Services\Oem\Startek;

use App\Services\Oem\Startek\Data\StartekRenewalQuoteData;
use App\Services\Oem\Startek\Data\StartekRenewalResultData;
use App\Services\Oem\Startek\Data\StartekWalletSummaryData;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

final class StartekSubscriptionExtensionParser
{
    public function parseWalletPage(string $html, bool $fromCache = false): StartekWalletSummaryData
    {
        $xpath = $this->xpath($html);

        return new StartekWalletSummaryData(
            availableCredit: $this->money($xpath, 'lblDealerCredit') ?? 0.0,
            listPrices: [
                '1Y' => $this->money($xpath, 'lblOriginalPrice1Year'),
                '2Y' => $this->money($xpath, 'lblOriginalPrice2Years'),
                '1W' => $this->money($xpath, 'lblOriginalWarrantyPrice'),
            ],
            discountedPrices: [
                '1Y' => $this->money($xpath, 'lblPrice1Year'),
                '2Y' => $this->money($xpath, 'lblPrice2Years'),
                '1W' => $this->money($xpath, 'lblWarrantyPrice'),
            ],
            selfDiscountPercent: $this->label($xpath, 'lblSelfDiscountPercent'),
            otherDiscountPercent: $this->label($xpath, 'lblOtherDiscountPercent'),
            fromCache: $fromCache,
        );
    }

    /**
     * @param  list<string>  $serials
     */
    public function parseQuoteSummary(string $html, array $serials, string $plan): StartekRenewalQuoteData
    {
        $xpath = $this->xpath($html);

        return new StartekRenewalQuoteData(
            serials: $serials,
            plan: $plan,
            selfCount: (int) ($this->label($xpath, 'lblSelfCount') ?? '0'),
            otherCount: (int) ($this->label($xpath, 'lblOtherCount') ?? '0'),
            subscriptionTypeLabel: $this->label($xpath, 'lblSubscriptionType'),
            selfPrice: $this->money($xpath, 'lblSelfPrice') ?? 0.0,
            otherPrice: $this->money($xpath, 'lblOtherPrice') ?? 0.0,
            discountSelf: $this->money($xpath, 'lblDiscountSelf') ?? 0.0,
            discountOther: $this->money($xpath, 'lblDiscountOther') ?? 0.0,
            gst: $this->money($xpath, 'lblGst') ?? 0.0,
            totalPayable: $this->money($xpath, 'lblTotalAmount') ?? 0.0,
        );
    }

    /**
     * @return array{name: string, value: string}|null
     */
    public function extractConfirmButton(string $summaryHtml): ?array
    {
        $xpath = $this->xpath($summaryHtml);
        $node = $xpath->query('//input[@name="btnConfirm"] | //button[@name="btnConfirm"]')?->item(0);
        if (! $node instanceof DOMElement || ! $node->hasAttribute('value')) {
            return null;
        }

        $value = $node->getAttribute('value');
        if ($value === '') {
            return null;
        }

        return [
            'name' => 'btnConfirm',
            'value' => $value,
        ];
    }

    /**
     * @return array{status: string, oem_reference: ?string, new_validity_date: ?string, message: string}
     */
    public function parseRenewalResponse(string $html, string $serial, string $plan): array
    {
        $redactedMessage = StartekLogRedactor::redactString($this->visibleText($html));
        $lower = strtolower($redactedMessage);
        $oemReference = $this->extractOemReference($html);
        $newValidityDate = $this->extractValidityDate($html);

        $extended = str_contains($lower, 'subscription extended')
            || str_contains($lower, 'validity extended')
            || str_contains($lower, 'renewal successful')
            || (str_contains($lower, 'successfully') && (str_contains($lower, 'extend') || str_contains($lower, 'renew')));

        if ($extended) {
            return [
                'status' => StartekRenewalResultData::STATUS_RENEWED,
                'oem_reference' => $oemReference,
                'new_validity_date' => $newValidityDate,
                'message' => sprintf('RD service validity extended successfully for %s (%s).', $serial, $plan),
            ];
        }

        $failed = str_contains($lower, 'insufficient')
            || str_contains($lower, 'not eligible')
            || str_contains($lower, 'blocked')
            || str_contains($lower, 'failed')
            || str_contains($lower, 'error')
            || str_contains($lower, 'declined');

        if ($failed) {
            return [
                'status' => StartekRenewalResultData::STATUS_FAILED,
                'oem_reference' => $oemReference,
                'new_validity_date' => $newValidityDate,
                'message' => $redactedMessage !== '' ? mb_substr($redactedMessage, 0, 500) : 'ACPL renewal failed.',
            ];
        }

        return [
            'status' => StartekRenewalResultData::STATUS_UNCERTAIN,
            'oem_reference' => $oemReference,
            'new_validity_date' => $newValidityDate,
            'message' => $redactedMessage !== ''
                ? mb_substr($redactedMessage, 0, 500)
                : 'ACPL renewal returned an uncertain response. Verify the device before retrying.',
        ];
    }

    private function label(DOMXPath $xpath, string $id): ?string
    {
        $node = $xpath->query(sprintf('//*[@id="%s"]', $id))?->item(0);
        if ($node === null) {
            return null;
        }

        $text = trim($node->textContent ?? '');

        return $text === '' ? null : $text;
    }

    private function money(DOMXPath $xpath, string $id): ?float
    {
        $text = $this->label($xpath, $id);
        if ($text === null) {
            return null;
        }

        $normalized = str_replace([',', '₹', 'Rs.', 'Rs'], '', $text);
        if (! is_numeric($normalized)) {
            return null;
        }

        return (float) $normalized;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            throw new RuntimeException('Unable to parse ACPL subscription extension HTML.');
        }

        return new DOMXPath($document);
    }

    private function extractOemReference(string $html): ?string
    {
        if (preg_match('/(?:reference|transaction|receipt)\s*(?:no\.?|number|#)\s*[:\-]?\s*([A-Z0-9\-]{6,})/i', $html, $match)) {
            return $match[1];
        }

        return null;
    }

    private function extractValidityDate(string $html): ?string
    {
        if (preg_match('/valid(?:ity)?\s*(?:until|till|date)?\s*[:\-]?\s*(\d{2}-\d{2}-\d{4})/i', $html, $match)) {
            return $this->normalizeDate($match[1]);
        }

        return null;
    }

    private function normalizeDate(string $raw): ?string
    {
        $parts = explode('-', $raw);
        if (count($parts) !== 3) {
            return null;
        }

        return sprintf('%s-%s-%s', $parts[2], $parts[1], $parts[0]);
    }

    private function visibleText(string $html): string
    {
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $html));
        $text = html_entity_decode($text);
        $redacted = StartekLogRedactor::redactString($text);

        return trim(preg_replace('/\s+/', ' ', $redacted) ?? '');
    }
}
