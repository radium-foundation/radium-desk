<?php

namespace App\Services\StatutoryInvoice\Whitebooks;

use App\Services\StatutoryInvoice\BuyerGstin;
use App\Services\StatutoryInvoice\Whitebooks\Data\PublicGstLookupResult;
use App\Support\Finance\GstStateCodes;

/**
 * Maps WhiteBooks public GST JSON into staff-facing records.
 * GET /public/search, /public/searchbypan, and /public/rettrack.
 */
final class WhitebooksPublicGstResponseMapper
{
    public const ITC_UP_TO_DATE = 'up_to_date';

    public const ITC_PENDING_RETURNS = 'pending_returns';

    public const ITC_UNKNOWN = 'unknown';

    /**
     * @param  array<string, mixed>  $body
     */
    public function mapTaxpayer(string $requestedGstin, array $body): PublicGstLookupResult
    {
        $rejected = $this->rejected($body);
        if ($rejected !== null) {
            return $rejected;
        }

        $payload = $this->objectPayload($body);
        if ($payload === null) {
            return $this->malformed();
        }

        $gstin = BuyerGstin::normalize($this->string($payload['gstin'] ?? null) ?? $requestedGstin) ?? $requestedGstin;
        $legalName = $this->string($payload['lgnm'] ?? null);
        $tradeName = $this->string($payload['tradeNam'] ?? $payload['tradename'] ?? null);
        $status = $this->string($payload['sts'] ?? null);
        $taxpayerType = $this->string($payload['dty'] ?? null);
        $registrationDate = $this->string($payload['rgdt'] ?? null);
        $cancellationDate = $this->string($payload['cxdt'] ?? null);

        if ($legalName === null && $tradeName === null && $status === null && $taxpayerType === null) {
            return $this->malformed();
        }

        $type = $taxpayerType ?? '';

        return PublicGstLookupResult::success('GST registration loaded.', [
            'gstin' => $gstin,
            'legal_name' => $legalName,
            'trade_name' => $tradeName,
            'status' => $status,
            'taxpayer_type' => $taxpayerType,
            'registration_date' => $registrationDate,
            'cancellation_date' => $cancellationDate,
            'composition_warning' => str_contains(strtolower($type), 'composition'),
            'address' => $this->address($payload),
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function mapPan(string $pan, ?string $financialYear, array $body): PublicGstLookupResult
    {
        $rejected = $this->rejected($body);
        if ($rejected !== null) {
            return $rejected;
        }

        $payload = $this->objectPayload($body);
        if ($payload === null) {
            return $this->malformed();
        }

        $rows = $this->list($payload, ['gstinResList', 'gstins', 'list']);
        $gstins = [];
        foreach ($rows as $row) {
            $mapped = $this->panRow($row);
            if ($mapped !== null) {
                $gstins[] = $mapped;
            }
        }

        $message = $gstins === []
            ? 'No GSTINs are registered under this PAN.'
            : 'GSTINs registered under this PAN loaded.';

        return PublicGstLookupResult::success($message, [
            'pan' => $pan,
            'financial_year' => $financialYear,
            'gstins' => $gstins,
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function mapReturns(string $gstin, string $financialYear, array $body): PublicGstLookupResult
    {
        $rejected = $this->rejected($body);
        if ($rejected !== null) {
            return $rejected;
        }

        $payload = $this->objectPayload($body);
        if ($payload === null) {
            return $this->malformed();
        }

        $rows = $this->list($payload, ['EFiledlist', 'efiledlist', 'filingStatus']);
        $filings = [];
        foreach ($rows as $row) {
            $mapped = $this->filingRow($row);
            if ($mapped !== null) {
                $filings[] = $mapped;
            }
        }

        $gstr1 = $this->latestFiling($filings, 'GSTR-1');
        $gstr3b = $this->latestFiling($filings, 'GSTR-3B');

        return PublicGstLookupResult::success('GST filing status loaded.', [
            'gstin' => $gstin,
            'financial_year' => $financialYear,
            'gstr1' => $this->publicFiling($gstr1),
            'gstr3b' => $this->publicFiling($gstr3b),
            'filings' => array_map(fn (array $filing): array => $this->publicFiling($filing), $filings),
            'itc_risk' => $this->itcRisk($gstr1, $gstr3b),
        ]);
    }

    /**
     * Latest GSTR-1 and GSTR-3B in the financial year.
     * Both filed → up_to_date. Neither present → unknown. Anything else → pending_returns.
     *
     * @param  array<string, mixed>|null  $gstr1
     * @param  array<string, mixed>|null  $gstr3b
     */
    public function itcRisk(?array $gstr1, ?array $gstr3b): string
    {
        if ($gstr1 === null && $gstr3b === null) {
            return self::ITC_UNKNOWN;
        }

        if ($gstr1 !== null && $gstr3b !== null && ($gstr1['filed'] ?? false) === true && ($gstr3b['filed'] ?? false) === true) {
            return self::ITC_UP_TO_DATE;
        }

        return self::ITC_PENDING_RETURNS;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function rejected(array $body): ?PublicGstLookupResult
    {
        $code = $body['status_cd'] ?? null;
        if ($code === 0 || $code === '0') {
            return PublicGstLookupResult::failure(
                'not_found',
                'No GST record was returned.',
            );
        }

        return null;
    }

    private function malformed(): PublicGstLookupResult
    {
        return PublicGstLookupResult::failure(
            'malformed',
            'WhiteBooks returned a response Desk could not read.',
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function objectPayload(array $body): ?array
    {
        if (! array_key_exists('data', $body)) {
            return $body;
        }

        $data = $body['data'];
        if (is_string($data)) {
            $decoded = json_decode($data, true);

            return is_array($decoded) ? $decoded : null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     * @return list<mixed>
     */
    private function list(array $payload, array $keys): array
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            if (is_array($value) && array_is_list($value)) {
                return $value;
            }
        }

        if (array_is_list($payload)) {
            return $payload;
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function panRow(mixed $row): ?array
    {
        if (is_string($row)) {
            $gstin = BuyerGstin::normalize($row);
            if ($gstin === null || ! BuyerGstin::isValid($gstin)) {
                return null;
            }

            return [
                'gstin' => $gstin,
                'state_code' => BuyerGstin::stateCode($gstin),
                'state_name' => GstStateCodes::nameForCode(BuyerGstin::stateCode($gstin)),
                'status' => null,
            ];
        }

        if (! is_array($row)) {
            return null;
        }

        $gstin = BuyerGstin::normalize($this->string($row['gstin'] ?? null));
        if ($gstin === null || ! BuyerGstin::isValid($gstin)) {
            return null;
        }

        $stateCode = $this->string($row['stateCd'] ?? $row['state_cd'] ?? null) ?? BuyerGstin::stateCode($gstin);

        return [
            'gstin' => $gstin,
            'state_code' => $stateCode,
            'state_name' => GstStateCodes::nameForCode($stateCode),
            'status' => $this->string($row['authStatus'] ?? $row['sts'] ?? $row['status'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function filingRow(mixed $row): ?array
    {
        if (! is_array($row)) {
            return null;
        }

        $returnType = $this->canonicalReturnType($this->string($row['rtntype'] ?? $row['return_type'] ?? $row['type'] ?? null));
        if ($returnType === null) {
            return null;
        }

        $status = $this->string($row['status'] ?? null);
        $valid = $this->string($row['valid'] ?? null);
        $period = $this->string($row['ret_prd'] ?? $row['period'] ?? null);

        return [
            'return_type' => $returnType,
            'period' => $period,
            'status' => $status,
            'filed_on' => $this->string($row['dof'] ?? $row['filed_on'] ?? null),
            'arn' => $this->string($row['arn'] ?? null),
            'filed' => $this->isFiled($status, $valid),
            'period_sort' => $this->periodSort($period),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $filings
     * @return array<string, mixed>|null
     */
    private function latestFiling(array $filings, string $returnType): ?array
    {
        $latest = null;
        foreach ($filings as $filing) {
            if (($filing['return_type'] ?? null) !== $returnType) {
                continue;
            }

            if ($latest === null || (int) $filing['period_sort'] >= (int) $latest['period_sort']) {
                $latest = $filing;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>|null  $filing
     * @return array<string, mixed>|null
     */
    private function publicFiling(?array $filing): ?array
    {
        if ($filing === null) {
            return null;
        }

        return [
            'return_type' => $filing['return_type'],
            'period' => $filing['period'],
            'status' => $filing['status'],
            'filed_on' => $filing['filed_on'],
            'arn' => $filing['arn'],
            'filed' => $filing['filed'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string|null>|null
     */
    private function address(array $payload): ?array
    {
        $pradr = is_array($payload['pradr'] ?? null) ? $payload['pradr'] : null;
        $addr = is_array($pradr['addr'] ?? null) ? $pradr['addr'] : null;
        if ($addr === null) {
            return null;
        }

        $parts = [
            'building_number' => $this->string($addr['bno'] ?? null),
            'building_name' => $this->string($addr['bnm'] ?? null),
            'floor' => $this->string($addr['flno'] ?? null),
            'street' => $this->string($addr['st'] ?? null),
            'locality' => $this->string($addr['loc'] ?? null),
            'district' => $this->string($addr['dst'] ?? null),
            'state' => $this->string($addr['stcd'] ?? null),
            'pincode' => $this->string($addr['pncd'] ?? null),
        ];

        $formatted = implode(', ', array_values(array_filter(
            $parts,
            static fn (?string $part): bool => $part !== null && $part !== '',
        )));

        if ($formatted === '') {
            return null;
        }

        $parts['formatted'] = $formatted;

        return $parts;
    }

    private function canonicalReturnType(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $token = strtoupper(str_replace(['-', ' ', '_'], '', $raw));

        return match ($token) {
            'GSTR1', 'R1' => 'GSTR-1',
            'GSTR3B', 'R3B' => 'GSTR-3B',
            default => null,
        };
    }

    private function isFiled(?string $status, ?string $valid): bool
    {
        if ($status !== null && strcasecmp($status, 'Filed') === 0) {
            return true;
        }

        return $status === null && $valid !== null && strcasecmp($valid, 'Y') === 0;
    }

    private function periodSort(?string $period): int
    {
        if ($period === null || preg_match('/^(\d{2})(\d{4})$/', $period, $matches) !== 1) {
            return 0;
        }

        $month = (int) $matches[1];
        $year = (int) $matches[2];
        if ($month < 1 || $month > 12) {
            return 0;
        }

        return ($year * 100) + $month;
    }

    private function string(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
