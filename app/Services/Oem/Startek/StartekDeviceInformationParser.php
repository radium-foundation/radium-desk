<?php

namespace App\Services\Oem\Startek;

use App\Services\Oem\Startek\Data\StartekDeviceInfoData;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Str;
use RuntimeException;

final class StartekDeviceInformationParser
{
    /**
     * @return list<StartekDeviceInfoData>
     */
    public function parseCsv(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        if ($lines === []) {
            return [];
        }

        $header = str_getcsv(array_shift($lines) ?? '');
        $normalizedHeader = array_map(fn (string $h): string => Str::lower(trim($h)), $header);
        $rows = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            $map = [];
            foreach ($normalizedHeader as $index => $name) {
                $map[$name] = $cells[$index] ?? '';
            }
            $rows[] = $this->mapRow(
                serial: trim((string) ($map['serial number'] ?? '')),
                deviceCode: $this->nullIfEmpty($map['device code'] ?? null),
                firmware: $this->nullIfEmpty($map['device firmware'] ?? null),
                validityRaw: $this->nullIfEmpty($map['validity'] ?? null),
                warrantyRaw: $this->nullIfEmpty($map['warranty'] ?? null),
                blockStatus: $this->nullIfEmpty($map['block status'] ?? null),
                lastReg: $this->nullIfEmpty($map['last registration'] ?? null),
            );
        }

        return $rows;
    }

    public function parseSingleSearchHtml(string $html, string $expectedSerial): StartekDeviceInfoData
    {
        $xpath = $this->xpath($html);
        $serial = $this->label($xpath, 'lblDeviceSrNo') ?? $expectedSerial;

        return $this->mapRow(
            serial: $serial,
            deviceCode: $this->label($xpath, 'lblDeviceCode'),
            firmware: $this->label($xpath, 'lblDeviceFirmare'),
            validityRaw: $this->label($xpath, 'lblValidity'),
            warrantyRaw: $this->label($xpath, 'lblWarranty'),
            blockStatus: $this->label($xpath, 'lblBlock'),
            lastReg: $this->label($xpath, 'lblLastReg'),
        );
    }

    private function mapRow(
        string $serial,
        ?string $deviceCode,
        ?string $firmware,
        ?string $validityRaw,
        ?string $warrantyRaw,
        ?string $blockStatus,
        ?string $lastReg,
    ): StartekDeviceInfoData {
        return new StartekDeviceInfoData(
            serial: $serial,
            deviceCode: $deviceCode,
            firmware: $firmware,
            validityRaw: $validityRaw,
            validityDate: $this->parseDeskDate($validityRaw),
            warrantyRaw: $warrantyRaw,
            warrantyDate: $this->parseDeskDate($warrantyRaw),
            isBlocked: $this->parseBlocked($blockStatus),
            lastRegistration: $lastReg,
        );
    }

    private function label(DOMXPath $xpath, string $id): ?string
    {
        $node = $xpath->query(sprintf('//*[@id="%s"]', $id))?->item(0);

        if ($node === null) {
            return null;
        }

        return $this->nullIfEmpty(trim($node->textContent ?? ''));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            throw new RuntimeException('Unable to parse ACPL device information HTML.');
        }

        return new DOMXPath($document);
    }

    private function parseBlocked(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return Str::upper(trim($value)) === 'YES';
    }

    private function parseDeskDate(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('d-m-Y', trim($value))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function nullIfEmpty(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}