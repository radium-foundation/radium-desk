<?php

namespace App\Services\Oem\Startek;

use App\Services\Oem\Startek\Data\StartekRenewalQuoteData;
use App\Services\Oem\Startek\Data\StartekWalletSummaryData;
use DOMDocument;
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
}