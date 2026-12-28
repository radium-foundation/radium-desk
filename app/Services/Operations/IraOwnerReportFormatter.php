<?php

namespace App\Services\Operations;

use App\Data\Operations\IraOwnerReportData;
use Illuminate\Support\Carbon;

class IraOwnerReportFormatter
{
    public const TELEGRAM_MAX_LENGTH = 3800;

    private const PRE_LINE_WIDTH = 27;

    private const TEAM_LABEL_WIDTH = 7;

    public function __construct(
        private readonly IraBriefingFormatter $briefingFormatter,
    ) {}

    /**
     * @return list<string>
     */
    public function formatTelegramMessages(
        IraOwnerReportData $report,
        ?string $recipientFirstName = null,
        ?Carbon $at = null,
    ): array {
        $at = ($at ?? now())->timezone(config('app.timezone'));

        $body = $report->period === 'evening'
            ? $this->renderEvening($report, $at)
            : $this->renderMorning($report, $at);

        return $this->chunkHtmlMessage($body);
    }

    private function renderMorning(IraOwnerReportData $report, Carbon $at): string
    {
        $team = $report->team;
        $operations = $report->operations;
        $previousDay = $report->previousDay;
        $dateLabel = $at->format('j M');

        $opsRows = [
            $this->preRow('OPS & ORDERS', 'VALUE', true),
            $this->preRow('Open', (string) (int) ($operations['open_cases'] ?? 0)),
            $this->preRow('SLA', (string) (int) ($operations['sla_overdue'] ?? 0)),
            $this->preRow('Waiting', (string) (int) ($operations['waiting_customers'] ?? 0)),
            $this->preRow(
                'Esc / Unassigned',
                (int) ($operations['escalations_pending'] ?? 0).' / '.(int) ($operations['unassigned_important'] ?? 0),
            ),
            $this->preRow(
                'Refunds (A/E)',
                (int) ($operations['refunds_pending_approval'] ?? 0).' / '.(int) ($operations['refunds_pending_execution'] ?? 0),
            ),
            $this->preRow(
                'CF',
                (string) (int) ($previousDay['unresolved_carry_forward'] ?? 0),
            ),
            $this->preRow(
                'AWO',
                (string) (int) ($operations['awo_count'] ?? 0),
            ),
            $this->preRow(
                'AWOC',
                (string) (int) ($operations['awoc_count'] ?? 0),
            ),
        ];

        $teamRows = [
            $this->preRow('TEAM', 'COUNT', true),
            $this->preRow('Present', (string) count($team['present'] ?? [])),
            $this->preRow('Absent', (string) count($team['absent'] ?? [])),
            $this->preRow('On leave', (string) count($team['on_leave'] ?? [])),
            $this->preRow('Late arrivals', (string) count($team['late_arrivals'] ?? [])),
            $this->preRow('Pending leave', (string) (int) ($team['pending_leave_approvals'] ?? 0)),
        ];

        $footer = [];
        $present = $team['present'] ?? [];
        if (count($present) > 0 && count($present) <= 3) {
            $this->appendNameLine($footer, 'W', $present);
        }
        $this->appendNameLine($footer, 'L', $team['on_leave'] ?? []);
        $this->appendNameLine($footer, 'A', $team['absent'] ?? []);
        $this->appendNameLine($footer, 'Late', $team['late_arrivals'] ?? [], cap: 3);

        $loadFlag = trim((string) ($operations['load_flag'] ?? ''));
        if ($loadFlag !== '') {
            $footer[] = 'Flag: '.$this->escape($loadFlag);
        }

        return $this->composeHtml(
            header: "Morning Brief · {$dateLabel}",
            preBlocks: [$opsRows, $teamRows],
            footer: $footer,
        );
    }

    private function renderEvening(IraOwnerReportData $report, Carbon $at): string
    {
        $team = $report->team;
        $operations = $report->operations;
        $attendance = $report->attendance;
        $people = $report->people;
        $dateLabel = $at->format('j M');

        $opsRows = [
            $this->preRow('TODAY\'S OPS', 'VALUE', true),
            $this->preRow(
                'Cases (N/C)',
                (int) ($operations['cases_created'] ?? 0).' / '.(int) ($operations['cases_closed'] ?? 0),
            ),
            $this->preRow(
                'Pending / SLA',
                (int) ($operations['open_cases'] ?? 0).' / '.(int) ($operations['sla_overdue'] ?? 0),
            ),
            $this->preRow('Waiting', (string) (int) ($operations['waiting_customers'] ?? 0)),
            $this->preRow(
                'Refunds (A/E/N)',
                (int) ($operations['refunds_pending_approval'] ?? 0).'/'
                .(int) ($operations['refunds_pending_execution'] ?? 0).'/'
                .(int) ($operations['refunds_submitted_today'] ?? 0),
            ),
            $this->preRow(
                'AWO',
                (string) (int) ($operations['awo_count'] ?? 0),
            ),
            $this->preRow(
                'AWOC',
                (string) (int) ($operations['awoc_count'] ?? 0),
            ),
            $this->preRow(
                'Team (On/Late)',
                (int) ($attendance['on_time_logins'] ?? 0).' / '.(int) ($attendance['late_logins'] ?? 0),
            ),
        ];

        $healthRows = $this->systemHealthRows($report->systemHealth);
        $orderPrefixRows = $this->eveningOrderPrefixRows($operations);

        $teamSummaryRows = $this->eveningTeamSummaryRows(
            $people,
            $team['on_leave'] ?? [],
            $attendance['extra_working_members'] ?? [],
        );

        $preBlocks = $orderPrefixRows === []
            ? [$opsRows, $healthRows, $teamSummaryRows]
            : [$opsRows, $orderPrefixRows, $healthRows, $teamSummaryRows];

        return $this->composeHtml(
            header: "Evening Brief · {$dateLabel}",
            preBlocks: $preBlocks,
            footer: ['R Recv · M Missed · H Healthy · L Leave'],
        );
    }

    /**
     * @param  array<string, mixed>  $operations
     * @return list<string>
     */
    private function eveningOrderPrefixRows(array $operations): array
    {
        $breakdown = $operations['order_prefix_breakdown'] ?? null;
        if (! is_array($breakdown)) {
            return [];
        }

        return [
            $this->preRow('ORDERS (TODAY)', 'COUNT', true),
            $this->preRow('RDS', (string) (int) ($breakdown['rds'] ?? 0)),
            $this->preRow('RBP', (string) (int) ($breakdown['rbp'] ?? 0)),
            $this->preRow('RB', (string) (int) ($breakdown['rb'] ?? 0)),
            $this->preRow('RDP', (string) (int) ($breakdown['rdp'] ?? 0)),
            $this->preRow('RN', (string) (int) ($breakdown['rn'] ?? 0)),
            $this->preRow('RNP', (string) (int) ($breakdown['rnp'] ?? 0)),
            $this->preRow('Others', (string) (int) ($breakdown['other'] ?? 0)),
            $this->preRow('Total', (string) (int) ($breakdown['to'] ?? 0)),
        ];
    }

    /**
     * @param  array<string, mixed>  $systemHealth
     * @return list<string>
     */
    private function systemHealthRows(array $systemHealth): array
    {
        if ($systemHealth === []) {
            return [
                $this->preRow('SYSTEM HEALTH', 'STATUS', true),
                $this->preRow('Uptime', '—'),
            ];
        }

        $webhooks = is_array($systemHealth['webhook_health'] ?? null) ? $systemHealth['webhook_health'] : [];
        $queue = is_array($systemHealth['queue_health'] ?? null) ? $systemHealth['queue_health'] : [];
        $cashfree = is_array($systemHealth['cashfree_reconciliation'] ?? null) ? $systemHealth['cashfree_reconciliation'] : [];
        $bonvoice = is_array($systemHealth['bonvoice_calls'] ?? null) ? $systemHealth['bonvoice_calls'] : [];
        $whatsapp = is_array($systemHealth['whatsapp_delivery'] ?? null) ? $systemHealth['whatsapp_delivery'] : [];
        $radiumbox = is_array($systemHealth['radiumbox'] ?? null) ? $systemHealth['radiumbox'] : [];

        $cfFail = (int) ($webhooks['cashfree_failed'] ?? 0);
        $bvFail = (int) ($webhooks['bonvoice_failed'] ?? 0);
        $webhookLine = "CF {$cfFail}f·BV {$bvFail}f";

        $queueFailed = (int) ($queue['actionable_failed'] ?? 0);
        $queueStatus = (string) ($queue['status'] ?? 'Unknown');
        $queueLine = $queueStatus === 'Healthy' && $queueFailed === 0
            ? 'H'
            : ($queueStatus === 'Healthy'
                ? 'H ('.$queueFailed.'f)'
                : $queueStatus.' ('.$queueFailed.'f)');

        $paid = (int) ($cashfree['successful_payments'] ?? 0);
        $missing = (int) ($cashfree['missing_orders'] ?? 0);

        $iraReplies = (int) ($whatsapp['ira_replies'] ?? 0);
        $waSent = (int) ($whatsapp['sent'] ?? 0);

        $rbRate = (float) ($radiumbox['success_rate_24h'] ?? 0);

        return [
            $this->preRow('SYSTEM HEALTH', 'STATUS', true),
            $this->preRow('Uptime', sprintf('%.1f%%', (float) ($systemHealth['uptime_percent'] ?? 100))),
            $this->preRow('Cashfree', "{$paid}p / {$missing}miss"),
            $this->preRow('Webhooks', $webhookLine),
            $this->preRow(
                'BonVoice',
                (int) ($bonvoice['inbound'] ?? 0).'R·'.(int) ($bonvoice['missed'] ?? 0).'M',
            ),
            $this->preRow('WhatsApp', "{$waSent}s·{$iraReplies} Ira"),
            $this->preRow('Order Sync', sprintf('%.0f%%', $rbRate)),
            $this->preRow('Queue', $queueLine),
        ];
    }

    /**
     * @param  array<string, mixed>  $people
     * @param  list<string>  $onLeave
     * @param  list<array{name: string, overtime_label: string}>  $extraWorking
     * @return list<string>
     */
    private function eveningTeamSummaryRows(array $people, array $onLeave, array $extraWorking): array
    {
        $rows = [$this->teamSummaryRow('TEAM', 'NAME', 'VALUE')];

        foreach ($this->teamSummaryRowsForLabel('Top', $this->peopleTeamItems($people['highlights'] ?? [], highlight: true)) as $row) {
            $rows[] = $row;
        }

        foreach ($this->teamSummaryRowsForLabel('Watch', $this->peopleTeamItems($people['bottlenecks'] ?? [], highlight: false)) as $row) {
            $rows[] = $row;
        }

        foreach ($this->teamSummaryRowsForLabel('L', array_map(
            fn (string $name): array => ['name' => $name, 'metric' => null],
            $this->firstNames($onLeave),
        )) as $row) {
            $rows[] = $row;
        }

        $extraItems = $this->extraWorkingTeamItems($extraWorking);
        if ($extraItems !== []) {
            foreach ($this->teamSummaryRowsForLabel('Extra', $extraItems) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  list<array{name: string, metric: ?string}>  $items
     * @return list<string>
     */
    private function teamSummaryRowsForLabel(string $label, array $items): array
    {
        if ($items === []) {
            return [$this->teamSummaryRow($label, 'none')];
        }

        $rows = [];
        foreach ($items as $index => $item) {
            $rows[] = $this->teamSummaryRow(
                $index === 0 ? $label : '',
                (string) ($item['name'] ?? ''),
                isset($item['metric']) && $item['metric'] !== null && $item['metric'] !== ''
                    ? (string) $item['metric']
                    : null,
            );
        }

        return $rows;
    }

    private function teamSummaryRow(string $label, string $name, ?string $metric = null): string
    {
        $labelCol = $this->teamLabelColumn($label);
        $innerWidth = self::PRE_LINE_WIDTH - self::TEAM_LABEL_WIDTH;

        if ($metric === null || $metric === '') {
            $name = $this->clip($name, $innerWidth);

            return $this->escape($labelCol.$name);
        }

        $metric = $this->clip($metric, $innerWidth);
        $metricLen = mb_strlen($metric);
        $maxNameLen = max(1, $innerWidth - $metricLen - 1);
        $name = $this->clip($name, $maxNameLen);
        $gap = max(1, $innerWidth - mb_strlen($name) - $metricLen);

        return $this->escape($labelCol.$name.str_repeat(' ', $gap).$metric);
    }

    private function teamLabelColumn(string $label): string
    {
        $label = $this->clip($label, self::TEAM_LABEL_WIDTH);

        return mb_str_pad($label, self::TEAM_LABEL_WIDTH, ' ', STR_PAD_RIGHT);
    }

    /**
     * @param  list<array{name: string, metric: string, value: int|string}>  $items
     * @return list<array{name: string, metric: string}>
     */
    private function peopleTeamItems(array $items, bool $highlight): array
    {
        if ($items === []) {
            return [];
        }

        $out = [];

        foreach (array_slice($items, 0, 3) as $item) {
            $name = explode(' ', trim((string) ($item['name'] ?? 'Unknown')))[0] ?? 'Unknown';
            $value = (int) ($item['value'] ?? 0);
            $suffix = $this->peopleMetricSuffix((string) ($item['metric'] ?? ''), $highlight);
            $out[] = [
                'name' => $name,
                'metric' => "{$value} {$suffix}",
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{name: string, overtime_label: string}>  $members
     * @return list<array{name: string, metric: ?string}>
     */
    private function extraWorkingTeamItems(array $members): array
    {
        if ($members === []) {
            return [];
        }

        $out = [];

        foreach (array_slice($members, 0, 2) as $member) {
            $name = explode(' ', trim((string) ($member['name'] ?? 'Unknown')))[0] ?? 'Unknown';
            $label = trim((string) ($member['overtime_label'] ?? ''));
            $out[] = [
                'name' => $name,
                'metric' => $label !== '' ? $label : null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<list<string>>  $preBlocks
     * @param  list<string>  $footer
     */
    private function composeHtml(string $header, array $preBlocks, array $footer): string
    {
        $parts = [$this->escape($header)];

        foreach ($preBlocks as $rows) {
            $filteredRows = array_values(array_filter($rows, static fn (string $row): bool => $row !== ''));
            $parts[] = '<pre>'."\n".implode("\n", $filteredRows)."\n".'</pre>';
        }

        $footerLines = array_values(array_filter(
            $footer,
            static fn (string $line): bool => trim($line) !== '',
        ));
        if ($footerLines !== []) {
            $parts[] = implode("\n", $footerLines);
        }

        return implode("\n\n", $parts);
    }

    /**
     * @return list<string>
     */
    private function chunkHtmlMessage(string $message): array
    {
        if (strlen($message) <= self::TELEGRAM_MAX_LENGTH) {
            return [$message];
        }

        $segments = preg_split('/(<pre>.*?<\/pre>)/s', $message, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$message];
        $chunks = [];
        $current = '';

        foreach ($segments as $segment) {
            if ($this->appendSegment($current, $segment, $chunks)) {
                $current = '';
            } elseif (strlen($segment) > self::TELEGRAM_MAX_LENGTH && ! str_contains($segment, '<pre>')) {
                foreach ($this->chunkPlainLines($segment) as $lineChunk) {
                    if ($this->appendSegment($current, $lineChunk, $chunks)) {
                        $current = '';
                    } else {
                        $current = $lineChunk;
                    }
                }
            } else {
                $current = $segment;
            }
        }

        if ($current !== '') {
            if (strlen($current) <= self::TELEGRAM_MAX_LENGTH) {
                $chunks[] = $current;
            } else {
                $chunks = [...$chunks, ...$this->chunkPlainLines($current)];
            }
        }

        return $chunks === [] ? [''] : $chunks;
    }

    /**
     * @param  list<string>  $chunks
     */
    private function appendSegment(string $current, string $segment, array &$chunks): bool
    {
        $candidate = $current === '' ? $segment : $current."\n\n".$segment;

        if (strlen($candidate) <= self::TELEGRAM_MAX_LENGTH && $this->preTagsBalanced($candidate)) {
            if ($current !== '') {
                $chunks[] = $current;
            }
            $chunks[] = $segment;

            return true;
        }

        if ($current !== '' && strlen($current) <= self::TELEGRAM_MAX_LENGTH) {
            $chunks[] = $current;

            return false;
        }

        if ($current !== '') {
            $chunks = [...$chunks, ...$this->chunkPlainLines($current)];

            return false;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function chunkPlainLines(string $text): array
    {
        $parts = [];
        $current = '';

        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            $trial = $current === '' ? $line : $current."\n".$line;

            if (strlen($trial) <= self::TELEGRAM_MAX_LENGTH) {
                $current = $trial;

                continue;
            }

            if ($current !== '') {
                $parts[] = $current;
            }

            if (strlen($line) <= self::TELEGRAM_MAX_LENGTH) {
                $current = $line;

                continue;
            }

            $offset = 0;
            $lineLength = strlen($line);

            while ($offset < $lineLength) {
                $parts[] = substr($line, $offset, self::TELEGRAM_MAX_LENGTH);
                $offset += self::TELEGRAM_MAX_LENGTH;
            }

            $current = '';
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts === [] ? [''] : $parts;
    }

    private function preTagsBalanced(string $text): bool
    {
        return substr_count($text, '<pre>') === substr_count($text, '</pre>');
    }

    private function preRow(string $label, string $value, bool $header = false): string
    {
        $label = $this->clip($label, self::PRE_LINE_WIDTH);
        $value = $this->clip($value, self::PRE_LINE_WIDTH);

        if ($header) {
            $gap = max(1, self::PRE_LINE_WIDTH - mb_strlen($label) - mb_strlen($value));

            return $this->escape($label.str_repeat(' ', $gap).$value);
        }

        $gap = max(1, self::PRE_LINE_WIDTH - mb_strlen($label) - mb_strlen($value));

        return $this->escape($label.str_repeat(' ', $gap).$value);
    }

    /**
     * @param  list<string>  $names
     */
    private function appendNameLine(array &$footer, string $prefix, array $names, int $cap = 0): void
    {
        $labels = $this->firstNames($names);
        if ($labels === []) {
            return;
        }

        if ($cap > 0 && count($labels) > $cap) {
            $extra = count($labels) - $cap;
            $labels = array_slice($labels, 0, $cap);
            $footer[] = $prefix.': '.implode(', ', array_map($this->escape(...), $labels)).' +'.$extra;
        } else {
            $footer[] = $prefix.': '.implode(', ', array_map($this->escape(...), $labels));
        }
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function firstNames(array $names): array
    {
        $out = [];

        foreach ($names as $name) {
            $parts = preg_split('/\s+/u', trim((string) $name)) ?: [];
            $first = $parts[0] ?? trim((string) $name);
            if ($first !== '') {
                $out[] = $first;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{name: string, metric: string, value: int|string}>  $items
     */
    /**
     * @param  list<array{name: string, metric: string, value: int|string}>  $items
     */
    private function peopleCompact(array $items, bool $highlight): string
    {
        if ($items === []) {
            return 'none';
        }

        $parts = [];

        foreach (array_slice($items, 0, 3) as $item) {
            $name = explode(' ', trim((string) ($item['name'] ?? 'Unknown')))[0] ?? 'Unknown';
            $value = (int) ($item['value'] ?? 0);
            $suffix = $this->peopleMetricSuffix((string) ($item['metric'] ?? ''), $highlight);
            $parts[] = $this->escape("{$name} ({$value} {$suffix})");
        }

        return implode(', ', $parts);
    }

    private function peopleMetricSuffix(string $metric, bool $highlight): string
    {
        $metric = strtolower($metric);

        if (str_contains($metric, 'overdue')) {
            return 'od';
        }

        if (str_contains($metric, 'workload') || str_contains($metric, 'open')) {
            return 'open';
        }

        return $highlight ? 'act' : 'od';
    }

    /**
     * @param  list<array{name: string, overtime_label: string}>  $members
     */
    private function extraWorkingCompact(array $members): ?string
    {
        $plain = $this->extraWorkingPlain($members);
        if ($plain === null) {
            return null;
        }

        return $this->escape($plain);
    }

    /**
     * @param  list<array{name: string, overtime_label: string}>  $members
     */
    private function extraWorkingPlain(array $members): ?string
    {
        $lines = $this->extraWorkingLines($members);

        return $lines === [] ? null : implode(', ', $lines);
    }

    /**
     * @param  list<array{name: string, overtime_label: string}>  $members
     * @return list<string>
     */
    private function extraWorkingLines(array $members): array
    {
        if ($members === []) {
            return [];
        }

        $lines = [];

        foreach (array_slice($members, 0, 2) as $member) {
            $name = explode(' ', trim((string) ($member['name'] ?? 'Unknown')))[0] ?? 'Unknown';
            $label = trim((string) ($member['overtime_label'] ?? ''));
            $lines[] = $label !== '' ? "{$name} {$label}" : $name;
        }

        return $lines;
    }

    private function clip(string $value, int $width): string
    {
        if (mb_strlen($value) <= $width) {
            return $value;
        }

        return mb_substr($value, 0, $width);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
