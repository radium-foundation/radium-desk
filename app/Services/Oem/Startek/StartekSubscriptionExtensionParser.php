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
        $showMessage = $this->extractShowMessage($html);
        $visible = $this->visibleText($html);
        $oemReference = $this->extractOemReference($html, $showMessage);
        $newValidityDate = $this->extractValidityDate($showMessage, $visible);
        $successHaystack = strtolower(trim(($showMessage ?? '').' '.$visible));
        $fallback = sprintf('RD service validity extended successfully for %s (%s).', $serial, $plan);

        $extended = str_contains($successHaystack, 'subscription done successfully')
            || str_contains($successHaystack, 'subscription extended')
            || str_contains($successHaystack, 'validity extended')
            || str_contains($successHaystack, 'renewal successful')
            || (str_contains($successHaystack, 'successfully') && (str_contains($successHaystack, 'extend') || str_contains($successHaystack, 'renew')));

        if ($extended) {
            return [
                'status' => StartekRenewalResultData::STATUS_RENEWED,
                'oem_reference' => $oemReference,
                'new_validity_date' => $newValidityDate,
                'message' => $this->statusSentence($showMessage, $visible, [
                    'subscription done successfully',
                    'subscription extended',
                    'validity extended',
                    'renewal successful',
                    'successfully',
                ], $fallback),
            ];
        }

        $failureHaystack = strtolower($showMessage ?? $visible);
        $failed = str_contains($failureHaystack, 'insufficient')
            || str_contains($failureHaystack, 'not eligible')
            || str_contains($failureHaystack, 'blocked')
            || str_contains($failureHaystack, 'failed')
            || str_contains($failureHaystack, 'error')
            || str_contains($failureHaystack, 'declined');

        if ($failed) {
            $failureMessage = $this->statusSentence($showMessage, $visible, [
                'insufficient',
                'not eligible',
                'blocked',
                'failed',
                'error',
                'declined',
            ], 'ACPL renewal failed.');

            return [
                'status' => StartekRenewalResultData::STATUS_FAILED,
                'oem_reference' => $oemReference,
                'new_validity_date' => $newValidityDate,
                'message' => $failureMessage,
            ];
        }

        $uncertain = $this->statusSentence(
            $showMessage,
            $visible,
            [],
            'ACPL renewal returned an uncertain response. Verify the device before retrying.',
        );

        return [
            'status' => StartekRenewalResultData::STATUS_UNCERTAIN,
            'oem_reference' => $oemReference,
            'new_validity_date' => $newValidityDate,
            'message' => $uncertain,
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

    private function extractOemReference(string $html, ?string $showMessage = null): ?string
    {
        $showMessage ??= $this->extractShowMessage($html);
        $haystacks = array_values(array_filter(
            [$showMessage, $html],
            fn (?string $value): bool => is_string($value) && $value !== '',
        ));

        $patterns = [
            '/\bREF(?:E)?RENCE\s*(?:NO|NUM|NUMBER)?\s*[:#\-]?\s*([A-Z0-9][A-Z0-9\-\/]{3,31})\b/i',
            '/(?:transaction|receipt)\s*(?:no\.?|number|#)\s*[:\-]\s*([A-Z0-9][A-Z0-9\-\/]{3,31})\b/i',
        ];

        foreach ($patterns as $pattern) {
            foreach ($haystacks as $haystack) {
                if (preg_match($pattern, $haystack, $match) === 1) {
                    return $match[1];
                }
            }
        }

        return null;
    }

    private function extractValidityDate(?string $showMessage, string $visible): ?string
    {
        foreach ([$showMessage, $visible] as $haystack) {
            if (! is_string($haystack) || $haystack === '') {
                continue;
            }

            if (preg_match('/valid(?:ity)?\s*(?:until|till|date)?\s*[:\-]?\s*(\d{2}-\d{2}-\d{4})/i', $haystack, $match) === 1) {
                return $this->normalizeDate($match[1]);
            }
        }

        return null;
    }

    private function extractShowMessage(string $html): ?string
    {
        $matches = [];
        $count = preg_match_all('/showMessage\s*\(\s*([\'"])(.*?)\1\s*\)/is', $html, $matches, PREG_SET_ORDER);
        if ($count === false || $count === 0) {
            return null;
        }

        $payloads = [];
        foreach ($matches as $match) {
            $text = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);
            $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
            if ($text !== '') {
                $payloads[] = $text;
            }
        }

        foreach ($payloads as $text) {
            $lower = strtolower($text);
            if (str_contains($lower, 'subscription done successfully') || preg_match('/\bREF(?:E)?RENCE\b/i', $text) === 1) {
                return $text;
            }
        }

        return $payloads[0] ?? null;
    }

    /**
     * @param  list<string>  $needles
     */
    private function statusSentence(?string $showMessage, string $visible, array $needles, string $fallback): string
    {
        $modalText = $this->cleanStatusText($showMessage ?? '');
        if ($modalText !== '' && ($needles === [] || $this->containsAny($modalText, $needles))) {
            return mb_substr($modalText, 0, 500);
        }

        $visibleText = $this->cleanStatusText($visible);
        if ($needles !== [] && $visibleText !== '') {
            $sentence = $this->sentenceContaining($visibleText, $needles);
            if ($sentence !== null) {
                return mb_substr($sentence, 0, 500);
            }
        }

        if ($visibleText !== '') {
            return mb_substr($visibleText, 0, 500);
        }

        return $fallback;
    }

    private function cleanStatusText(string $text): string
    {
        $redacted = StartekLogRedactor::redactString($text);

        return trim(preg_replace('/\s+/', ' ', $redacted) ?? '');
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $text, array $needles): bool
    {
        $lower = strtolower($text);
        foreach ($needles as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $needles
     */
    private function sentenceContaining(string $text, array $needles): ?string
    {
        $parts = preg_split('/(?<=[.!?])\s+/', $text) ?: [];
        foreach ($parts as $part) {
            $sentence = trim($part);
            if ($sentence === '') {
                continue;
            }

            $lower = strtolower($sentence);
            foreach ($needles as $needle) {
                if (str_contains($lower, $needle)) {
                    return $sentence;
                }
            }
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
        $withoutEmbedded = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html) ?? $html;
        $withoutEmbedded = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $withoutEmbedded) ?? $withoutEmbedded;
        $text = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $withoutEmbedded));
        $text = html_entity_decode($text);
        $redacted = StartekLogRedactor::redactString($text);

        return trim(preg_replace('/\s+/', ' ', $redacted) ?? '');
    }
}
