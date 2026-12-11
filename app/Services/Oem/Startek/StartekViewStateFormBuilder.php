<?php

namespace App\Services\Oem\Startek;

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class StartekViewStateFormBuilder
{
    private const HIDDEN_NAMES = [
        '__VIEWSTATE',
        '__VIEWSTATEGENERATOR',
        '__EVENTVALIDATION',
        '__EVENTTARGET',
        '__EVENTARGUMENT',
        '__SCROLLPOSITIONX',
        '__SCROLLPOSITIONY',
    ];

    /**
     * @return array<string, string>
     */
    public function extractHiddenFields(string $html): array
    {
        $xpath = $this->xpath($html);
        $fields = [];

        foreach (self::HIDDEN_NAMES as $name) {
            $node = $xpath->query(sprintf('//input[@type="hidden" and @name="%s"]', $name))?->item(0);
            if ($node !== null && $node->hasAttribute('value')) {
                $fields[$name] = $node->getAttribute('value');
            }
        }

        $fields['__EVENTTARGET'] ??= '';
        $fields['__EVENTARGUMENT'] ??= '';
        $fields['__SCROLLPOSITIONX'] ??= '0';
        $fields['__SCROLLPOSITIONY'] ??= '0';

        if (! isset($fields['__VIEWSTATE'], $fields['__VIEWSTATEGENERATOR'], $fields['__EVENTVALIDATION'])) {
            throw new RuntimeException('ACPL WebForms hidden fields are missing from the page.');
        }

        return $fields;
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    public function buildFreshSubmission(string $html, array $overrides): array
    {
        $hidden = $this->extractHiddenFields($html);

        foreach ($overrides as $key => $value) {
            $hidden[$key] = $value;
        }

        return $hidden;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            throw new RuntimeException('Unable to parse ACPL HTML.');
        }

        return new DOMXPath($document);
    }
}