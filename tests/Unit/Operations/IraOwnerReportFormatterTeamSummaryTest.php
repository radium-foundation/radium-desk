<?php

namespace Tests\Unit\Operations;

use App\Data\Operations\IraOperationalSnapshotData;
use App\Data\Operations\IraOwnerReportData;
use App\Services\Operations\IraOwnerReportFormatter;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class IraOwnerReportFormatterTeamSummaryTest extends TestCase
{
    public function test_evening_team_summary_block_left_aligns_names_and_right_aligns_metrics(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 20:00:00', 'Asia/Kolkata'));

        $report = new IraOwnerReportData(
            date: '2026-12-20',
            period: 'evening',
            team: [
                'present' => [],
                'absent' => [],
                'on_leave' => ['Shubhanshi Patel', 'Sushant Rao'],
                'late_arrivals' => [],
                'pending_leave_approvals' => 0,
                'pending_leave_requesters' => [],
            ],
            operations: [
                'open_cases' => 0,
                'sla_overdue' => 0,
                'sla_warning' => 0,
                'overdue_cases' => 0,
                'escalations_pending' => 0,
                'unassigned_important' => 0,
                'waiting_customers' => 0,
                'cases_created' => 0,
                'cases_closed' => 0,
                'escalated_today' => 0,
                'awo_count' => 0,
                'awoc_count' => 0,
            ],
            previousDay: ['unresolved_carry_forward' => 0, 'critical_events' => []],
            attendance: [
                'on_time_logins' => 0,
                'late_logins' => 0,
                'manual_logouts' => 0,
                'timeout_events' => 0,
                'extra_working_members' => [
                    ['name' => 'Avinash Kumar', 'overtime_label' => '20m'],
                ],
                'away_timeout_members' => [],
            ],
            people: [
                'highlights' => [
                    ['name' => 'Avinash Kumar', 'metric' => 'activity', 'value' => 100],
                    ['name' => 'Shipra Singh', 'metric' => 'activity', 'value' => 79],
                ],
                'bottlenecks' => [
                    ['name' => 'Sumit Das', 'metric' => 'overdue', 'value' => 62],
                ],
            ],
            snapshot: new IraOperationalSnapshotData(
                date: '2026-12-20',
                operations: ['open_cases' => 0],
                team: ['available' => 0, 'leave' => 0],
                performance: ['completed_cases' => 0],
            ),
            systemHealth: [
                'uptime_percent' => 100,
                'downtime_incidents' => 0,
                'webhook_health' => [],
                'queue_health' => ['status' => 'Healthy', 'actionable_failed' => 0, 'archived_dead_letter' => 0, 'window_hours' => 48],
                'automation_executions' => ['total' => 0, 'success' => 0, 'failed' => 0],
                'cashfree_reconciliation' => ['successful_payments' => 0, 'desk_orders' => 0, 'missing_orders' => 0],
                'bonvoice_calls' => ['total' => 0, 'inbound' => 0, 'missed' => 0],
                'whatsapp_delivery' => ['sent' => 0, 'delivered' => 0, 'failed' => 0],
                'radiumbox' => ['failed_syncs' => 0, 'historical_failed_syncs' => 0, 'success_rate_24h' => 100],
            ],
        );

        $body = implode("\n", app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi'));
        $teamLines = $this->teamPreLinesFromEveningBody($body);

        $this->assertContains('TEAM   NAME           VALUE', $teamLines);
        $this->assertContains('Top    Avinash      100 act', $teamLines);
        $this->assertContains('       Shipra        79 act', $teamLines);
        $this->assertContains('Watch  Sumit          62 od', $teamLines);
        $this->assertContains('L      Shubhanshi', $teamLines);
        $this->assertContains('       Sushant', $teamLines);
        $this->assertContains('Extra  Avinash          20m', $teamLines);

        foreach ($teamLines as $line) {
            $this->assertLessThanOrEqual(27, mb_strlen($line), "Line exceeds 27 chars: {$line}");
        }
    }

    public function test_evening_team_summary_empty_section_shows_none_left_aligned(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 20:00:00', 'Asia/Kolkata'));

        $report = new IraOwnerReportData(
            date: '2026-12-20',
            period: 'evening',
            team: [
                'present' => [],
                'absent' => [],
                'on_leave' => [],
                'late_arrivals' => [],
                'pending_leave_approvals' => 0,
                'pending_leave_requesters' => [],
            ],
            operations: [
                'open_cases' => 0,
                'sla_overdue' => 0,
                'sla_warning' => 0,
                'overdue_cases' => 0,
                'escalations_pending' => 0,
                'unassigned_important' => 0,
                'waiting_customers' => 0,
                'cases_created' => 0,
                'cases_closed' => 0,
                'escalated_today' => 0,
                'awo_count' => 0,
                'awoc_count' => 0,
            ],
            previousDay: ['unresolved_carry_forward' => 0, 'critical_events' => []],
            attendance: [
                'on_time_logins' => 0,
                'late_logins' => 0,
                'manual_logouts' => 0,
                'timeout_events' => 0,
                'extra_working_members' => [],
                'away_timeout_members' => [],
            ],
            people: ['highlights' => [], 'bottlenecks' => []],
            snapshot: new IraOperationalSnapshotData(
                date: '2026-12-20',
                operations: ['open_cases' => 0],
                team: ['available' => 0, 'leave' => 0],
                performance: ['completed_cases' => 0],
            ),
        );

        $body = implode("\n", app(IraOwnerReportFormatter::class)->formatTelegramMessages($report, 'Ravi'));
        $teamLines = $this->teamPreLinesFromEveningBody($body);

        $this->assertContains('Top    none', $teamLines);
        $this->assertContains('Watch  none', $teamLines);
        $this->assertContains('L      none', $teamLines);
    }

    /**
     * @return list<string>
     */
    private function teamPreLinesFromEveningBody(string $body): array
    {
        if (! preg_match('/<pre>\s*\n(.*?)TEAM   NAME/s', $body, $match)) {
            $this->fail('TEAM block not found in evening brief output.');
        }

        $lines = [];
        $collect = false;

        foreach (preg_split("/\r\n|\n|\r/", $body) ?: [] as $line) {
            if (str_contains($line, 'TEAM   NAME')) {
                $collect = true;
            }

            if (! $collect) {
                continue;
            }

            if (preg_match('/^([^<]*)<\/pre>/', $line, $end)) {
                $plain = html_entity_decode(rtrim($end[1]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if ($plain !== '') {
                    $lines[] = $plain;
                }
                break;
            }

            if (str_starts_with($line, '<pre>')) {
                continue;
            }

            $plain = html_entity_decode(rtrim($line), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if ($plain !== '') {
                $lines[] = $plain;
            }
        }

        return $lines;
    }
}
