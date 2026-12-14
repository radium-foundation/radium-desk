<?php

namespace App\Services\Oem\Startek;

use App\Services\Oem\Startek\Data\StartekActivationResultData;
use DOMDocument;
use DOMXPath;
use RuntimeException;

final class StartekDeviceActivationParser
{
    public function parseActivationResponse(string $html, string $serial, bool $dryRun = false): StartekActivationResultData
    {
        $redactedMessage = StartekLogRedactor::redactString($this->visibleText($html));
        $lower = strtolower($redactedMessage);

        if (str_contains($lower, 'insufficient') && (str_contains($lower, 'credit') || str_contains($lower, 'balance'))) {
            return $this->result($serial, StartekActivationResultData::STATUS_INSUFFICIENT_BALANCE, $dryRun, message: 'Insufficient ACPL wallet balance.');
        }

        if (str_contains($lower, 'already') && str_contains($lower, 'activ')) {
            return $this->result($serial, StartekActivationResultData::STATUS_ALREADY_ACTIVE, $dryRun, message: 'Device is already activated.');
        }

        if (str_contains($lower, 'successfully activated') || str_contains($lower, 'activation successful')) {
            return $this->result(
                $serial,
                StartekActivationResultData::STATUS_SUCCESS,
                $dryRun,
                oemReference: $this->extractOemReference($html),
                validityDate: $this->extractValidityDate($html),
                message: 'Device activated successfully.',
            );
        }

        $xpath = $this->xpath($html);
        $invalidCount = (int) ($this->label($xpath, 'lblInvalidCount') ?? '0');
        $validCount = (int) ($this->label($xpath, 'lblValidCount') ?? '0');

        if ($invalidCount > 0 && $validCount === 0) {
            return $this->result($serial, StartekActivationResultData::STATUS_INVALID_SERIAL, $dryRun, message: 'Serial is not eligible for activation.');
        }

        if (str_contains($lower, 'blocked')) {
            return $this->result($serial, StartekActivationResultData::STATUS_BLOCKED, $dryRun, message: 'Device is blocked on ACPL.');
        }

        if ($this->label($xpath, 'lstValid') !== null && $validCount > 0 && str_contains($html, 'btnActivate')) {
            return $this->result(
                $serial,
                StartekActivationResultData::STATUS_PREVIEW,
                true,
                message: 'Review activation on ACPL before confirming.',
            );
        }

        return $this->result(
            $serial,
            StartekActivationResultData::STATUS_ERROR,
            $dryRun,
            message: $redactedMessage !== '' ? mb_substr($redactedMessage, 0, 500) : 'ACPL activation returned an unexpected response.',
        );
    }

    private function result(
        string $serial,
        string $status,
        bool $dryRun,
        ?string $oemReference = null,
        ?string $validityDate = null,
        ?string $message = null,
    ): StartekActivationResultData {
        return new StartekActivationResultData(
            serial: $serial,
            status: $status,
            oemReference: $oemReference,
            validityDate: $validityDate,
            message: $message,
            dryRun: $dryRun,
        );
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

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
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

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            throw new RuntimeException('Unable to parse ACPL device activation HTML.');
        }

        return new DOMXPath($document);
    }
}