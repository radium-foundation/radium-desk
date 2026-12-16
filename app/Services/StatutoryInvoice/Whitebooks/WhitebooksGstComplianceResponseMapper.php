<?php

namespace App\Services\StatutoryInvoice\Whitebooks;

/**
 * Maps WhiteBooks GST API JSON into the small shapes the cockpit renders.
 * Unknown extra fields are dropped so tokens and raw payloads never reach the browser.
 */
final class WhitebooksGstComplianceResponseMapper
{
    public function txn(array $body): ?string
    {
        $candidates = [
            $body['header']['txn'] ?? null,
            $body['txn'] ?? null,
            is_array($body['data'] ?? null) ? ($body['data']['txn'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    public function authToken(array $body): ?string
    {
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $candidates = [
            $body['auth_token'] ?? null,
            $body['authToken'] ?? null,
            $data['auth_token'] ?? null,
            $data['authToken'] ?? null,
            $data['AuthToken'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    public function expiryMinutes(array $body): int
    {
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $raw = $body['expiry'] ?? $data['expiry'] ?? $data['expires_in'] ?? 360;
        $minutes = is_numeric($raw) ? (int) $raw : 360;

        return max(5, min($minutes, 60 * 24 * 30));
    }

    /**
     * @return list<array{ref_id: string, issued_date: string, due_date: string, demand: ?float, status: string}>
     */
    public function notices(array $body): array
    {
        $rows = [];
        foreach ($this->noticeRows($body) as $row) {
            $refId = $this->text($row, ['refId', 'refid', 'ref_id', 'noticeOrderId', 'id']);
            if ($refId === '') {
                continue;
            }

            $rows[] = [
                'ref_id' => $refId,
                'issued_date' => $this->text($row, ['issuedOn', 'issuedDate', 'issueDt', 'dtOfIssue', 'isdt']),
                'due_date' => $this->text($row, ['dueDate', 'dueDt', 'replyDueDt', 'duedt']),
                'demand' => $this->nullableAmount($row, ['amount', 'demand', 'taxDemand', 'dmdAmt', 'totalDemand', 'tot_amt']),
                'status' => $this->text($row, ['status', 'sts']),
            ];
        }

        return $rows;
    }

    /**
     * @return array{ref_id: string, issued_date: string, due_date: string, demand: ?float, status: string, type: string, section: string, description: string, igst: ?float, cgst: ?float, sgst: ?float}
     */
    public function noticeDetails(array $body, string $refId): array
    {
        $row = $this->unwrapNotice($this->payload($body));
        $mappedRef = $this->text($row, ['refId', 'refid', 'ref_id', 'noticeOrderId', 'id']);

        return [
            'ref_id' => $mappedRef !== '' ? $mappedRef : $refId,
            'issued_date' => $this->text($row, ['issuedOn', 'issuedDate', 'issueDt', 'dtOfIssue', 'isdt']),
            'due_date' => $this->text($row, ['dueDate', 'dueDt', 'replyDueDt', 'duedt']),
            'demand' => $this->nullableAmount($row, ['amount', 'demand', 'taxDemand', 'dmdAmt', 'totalDemand', 'tot_amt']),
            'status' => $this->text($row, ['status', 'sts']),
            'type' => $this->text($row, ['type', 'noticeType', 'ntctp']),
            'section' => $this->text($row, ['section', 'sec', 'scn']),
            'description' => $this->text($row, ['descr', 'desc', 'description', 'reason']),
            'igst' => $this->nullableAmount($row, ['igst', 'iamt']),
            'cgst' => $this->nullableAmount($row, ['cgst', 'camt']),
            'sgst' => $this->nullableAmount($row, ['sgst', 'samt']),
        ];
    }

    /**
     * @return array{period: string, cash: float, itc: float, liability: ?float, blocked: ?float, heads: list<array{head: string, cash: float, itc: float, liability: ?float, blocked: ?float}>, warnings: list<string>}
     */
    public function balances(array $balanceBody, ?array $liabilityBody, ?array $blockedBody, string $period): array
    {
        $balance = $this->payload($balanceBody);
        $cash = $this->cashHeads(is_array($balance['cash_bal'] ?? null) ? $balance['cash_bal'] : (is_array($balance['cashbal'] ?? null) ? $balance['cashbal'] : []));
        $itc = $this->itcHeads(is_array($balance['itc_bal'] ?? null) ? $balance['itc_bal'] : (is_array($balance['itcbal'] ?? null) ? $balance['itcbal'] : []));
        $liability = $liabilityBody === null ? null : $this->liabilityHeads($this->payload($liabilityBody));
        $blocked = $blockedBody === null ? null : $this->blockedHeads($this->payload($blockedBody));

        $warnings = [];
        if ($liability === null) {
            $warnings[] = 'Tax liability was not available for this period.';
        }
        if ($blocked === null) {
            $warnings[] = 'Blocked credit was not available for this period.';
        }

        $heads = [];
        foreach (['IGST' => 'igst', 'CGST' => 'cgst', 'SGST' => 'sgst'] as $label => $key) {
            $heads[] = [
                'head' => $label,
                'cash' => $cash[$key],
                'itc' => $itc[$key],
                'liability' => $liability[$key] ?? null,
                'blocked' => $blocked[$key] ?? null,
            ];
        }

        return [
            'period' => $period,
            'cash' => $this->sumHeads($cash),
            'itc' => $this->sumHeads($itc),
            'liability' => $liability === null ? null : $this->sumHeads($liability),
            'blocked' => $blocked === null ? null : $this->sumHeads($blocked),
            'heads' => $heads,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{period: string, supplier_count: int, invoice_count: int, taxable_value: float, igst: float, cgst: float, sgst: float, suppliers: list<array{gstin: string, invoice_count: int, taxable_value: float, igst: float, cgst: float, sgst: float}>}
     */
    public function gstr2b(array $body, string $period): array
    {
        $payload = $this->payload($body);
        $docdata = $payload['docdata'] ?? $payload['doc_data'] ?? $payload;
        if (! is_array($docdata)) {
            $docdata = [];
        }

        /** @var array<string, array{gstin: string, invoice_count: int, taxable_value: float, igst: float, cgst: float, sgst: float}> $suppliers */
        $suppliers = [];
        foreach (['b2b' => 1, 'b2ba' => 1, 'isd' => 1, 'impg' => 1, 'impgsez' => 1, 'cdnr' => -1, 'cdnra' => -1] as $bucket => $sign) {
            $rows = $docdata[$bucket] ?? [];
            if (! is_array($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $gstin = strtoupper($this->text($row, ['ctin', 'gstin', 'sgstin', 'stin']));
                if ($gstin === '') {
                    $gstin = $bucket === 'impg' || $bucket === 'impgsez' ? 'IMPORTS' : 'UNREGISTERED';
                }

                if (! isset($suppliers[$gstin])) {
                    $suppliers[$gstin] = [
                        'gstin' => $gstin,
                        'invoice_count' => 0,
                        'taxable_value' => 0.0,
                        'igst' => 0.0,
                        'cgst' => 0.0,
                        'sgst' => 0.0,
                    ];
                }

                foreach ($this->documents($row) as $document) {
                    $amounts = $this->documentAmounts($document);
                    $suppliers[$gstin]['invoice_count']++;
                    $suppliers[$gstin]['taxable_value'] = round($suppliers[$gstin]['taxable_value'] + ($sign * $amounts['taxable']), 2);
                    $suppliers[$gstin]['igst'] = round($suppliers[$gstin]['igst'] + ($sign * $amounts['igst']), 2);
                    $suppliers[$gstin]['cgst'] = round($suppliers[$gstin]['cgst'] + ($sign * $amounts['cgst']), 2);
                    $suppliers[$gstin]['sgst'] = round($suppliers[$gstin]['sgst'] + ($sign * $amounts['sgst']), 2);
                }
            }
        }

        ksort($suppliers);
        $list = array_values($suppliers);

        return [
            'period' => $period,
            'supplier_count' => count($list),
            'invoice_count' => array_sum(array_column($list, 'invoice_count')),
            'taxable_value' => round(array_sum(array_column($list, 'taxable_value')), 2),
            'igst' => round(array_sum(array_column($list, 'igst')), 2),
            'cgst' => round(array_sum(array_column($list, 'cgst')), 2),
            'sgst' => round(array_sum(array_column($list, 'sgst')), 2),
            'suppliers' => $list,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function noticeRows(array $body): array
    {
        $data = $this->payload($body);
        foreach (['notices', 'noticeList', 'noticeDtls', 'list'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                return array_values(array_filter($data[$key], 'is_array'));
            }
        }

        if (function_exists('array_is_list') && array_is_list($data)) {
            return array_values(array_filter($data, 'is_array'));
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function unwrapNotice(array $row): array
    {
        foreach (['notice', 'noticeDetails', 'data'] as $key) {
            if (isset($row[$key]) && is_array($row[$key]) && ! array_is_list($row[$key])) {
                return $row[$key];
            }
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $body): array
    {
        $data = $body['data'] ?? $body;
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($data)) {
            return [];
        }

        if (isset($data['data'])) {
            $inner = $data['data'];
            if (is_string($inner)) {
                $decoded = json_decode($inner, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
            if (is_array($inner) && ! array_is_list($inner)) {
                return $inner;
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function documents(array $row): array
    {
        foreach (['inv', 'nt', 'boe', 'doclist'] as $key) {
            if (isset($row[$key]) && is_array($row[$key])) {
                return array_values(array_filter($row[$key], 'is_array'));
            }
        }

        if (isset($row['txval']) || isset($row['igst']) || isset($row['cgst']) || isset($row['sgst'])) {
            return [$row];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array{taxable: float, igst: float, cgst: float, sgst: float}
     */
    private function documentAmounts(array $document): array
    {
        if (! isset($document['txval']) && isset($document['itms']) && is_array($document['itms'])) {
            $taxable = 0.0;
            $igst = 0.0;
            $cgst = 0.0;
            $sgst = 0.0;
            foreach ($document['itms'] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $detail = is_array($item['itm_det'] ?? null) ? $item['itm_det'] : $item;
                $taxable += $this->amount($detail['txval'] ?? 0);
                $igst += $this->amount($detail['igst'] ?? $detail['iamt'] ?? 0);
                $cgst += $this->amount($detail['cgst'] ?? $detail['camt'] ?? 0);
                $sgst += $this->amount($detail['sgst'] ?? $detail['samt'] ?? 0);
            }

            return [
                'taxable' => round($taxable, 2),
                'igst' => round($igst, 2),
                'cgst' => round($cgst, 2),
                'sgst' => round($sgst, 2),
            ];
        }

        return [
            'taxable' => $this->amount($document['txval'] ?? $document['taxable'] ?? 0),
            'igst' => $this->amount($document['igst'] ?? $document['iamt'] ?? 0),
            'cgst' => $this->amount($document['cgst'] ?? $document['camt'] ?? 0),
            'sgst' => $this->amount($document['sgst'] ?? $document['samt'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $cash
     * @return array{igst: float, cgst: float, sgst: float, cess: float}
     */
    private function cashHeads(array $cash): array
    {
        return [
            'igst' => $this->headAmount($cash['igst'] ?? 0),
            'cgst' => $this->headAmount($cash['cgst'] ?? 0),
            'sgst' => $this->headAmount($cash['sgst'] ?? 0),
            'cess' => $this->headAmount($cash['cess'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $itc
     * @return array{igst: float, cgst: float, sgst: float, cess: float}
     */
    private function itcHeads(array $itc): array
    {
        return [
            'igst' => $this->amount($itc['igst_bal'] ?? $itc['igst'] ?? 0),
            'cgst' => $this->amount($itc['cgst_bal'] ?? $itc['cgst'] ?? 0),
            'sgst' => $this->amount($itc['sgst_bal'] ?? $itc['sgst'] ?? 0),
            'cess' => $this->amount($itc['cess_bal'] ?? $itc['cess'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{igst: float, cgst: float, sgst: float, cess: float}
     */
    private function liabilityHeads(array $payload): array
    {
        $node = $payload['liab'] ?? $payload['liability'] ?? $payload['tax_pay'] ?? $payload;
        if (is_array($node) && array_is_list($node)) {
            $totals = ['igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'cess' => 0.0];
            foreach ($node as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $heads = $this->namedHeads($row);
                foreach ($totals as $key => $value) {
                    $totals[$key] = round($value + $heads[$key], 2);
                }
            }

            return $totals;
        }

        return $this->namedHeads(is_array($node) ? $node : []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{igst: float, cgst: float, sgst: float, cess: float}
     */
    private function blockedHeads(array $payload): array
    {
        $balance = $payload['blk_bal'] ?? $payload['totblk'] ?? null;
        if (is_array($balance)) {
            return $this->namedHeads($balance);
        }

        $rows = $payload['itcblk'] ?? $payload['itc_blk'] ?? $payload['transactions'] ?? $payload['dtls'] ?? [];
        $totals = ['igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'cess' => 0.0];
        if (! is_array($rows)) {
            return $totals;
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $action = strtoupper($this->text($row, ['action', 'act', 'status']));
            $sign = in_array($action, ['UNB', 'UNBLK', 'UNBLOCK', 'U'], true) ? -1 : 1;
            $heads = $this->namedHeads($row);
            foreach ($totals as $key => $value) {
                $totals[$key] = round($value + ($sign * $heads[$key]), 2);
            }
        }

        return $totals;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array{igst: float, cgst: float, sgst: float, cess: float}
     */
    private function namedHeads(array $node): array
    {
        return [
            'igst' => $this->headAmount($node['igst'] ?? $node['igst_bal'] ?? $node['iamt'] ?? 0),
            'cgst' => $this->headAmount($node['cgst'] ?? $node['cgst_bal'] ?? $node['camt'] ?? 0),
            'sgst' => $this->headAmount($node['sgst'] ?? $node['sgst_bal'] ?? $node['samt'] ?? 0),
            'cess' => $this->headAmount($node['cess'] ?? $node['cess_bal'] ?? 0),
        ];
    }

    private function headAmount(mixed $value): float
    {
        if (is_array($value)) {
            if (array_key_exists('tot', $value)) {
                return $this->amount($value['tot']);
            }

            $sum = 0.0;
            foreach (['tx', 'intr', 'pen', 'fee', 'oth'] as $key) {
                $sum += $this->amount($value[$key] ?? 0);
            }

            return round($sum, 2);
        }

        return $this->amount($value);
    }

    /**
     * @param  array{igst: float, cgst: float, sgst: float, cess: float}  $heads
     */
    private function sumHeads(array $heads): float
    {
        return round($heads['igst'] + $heads['cgst'] + $heads['sgst'] + $heads['cess'], 2);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     */
    private function text(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;
            if (is_string($value) || is_numeric($value)) {
                $text = trim((string) $value);
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     */
    private function nullableAmount(array $row, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
                continue;
            }

            return $this->amount($row[$key]);
        }

        return null;
    }

    private function amount(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 2);
        }

        if (is_string($value)) {
            $clean = str_replace([',', ' '], '', trim($value));
            if ($clean !== '' && is_numeric($clean)) {
                return round((float) $clean, 2);
            }
        }

        return 0.0;
    }
}
