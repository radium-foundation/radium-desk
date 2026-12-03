<?php

namespace App\Services\Operations\AgentPerformance;

use App\Data\TeamActivityCallMetrics;

/**
 * Call Champion uses Team Activity inbound metrics without reinterpreting them.
 *
 * totalCount is inbound bonvoice_call_events matched to the agent extension.
 * talkDurationSeconds sums payload CallDuration for ANSWERED and COMPLETED.
 * agentDisconnectedCount is call_type 2 or 2.0 with payload HangupBy=agent.
 *
 * Eligible agents have totalCount > 0. Scoring order:
 * 1. Higher inbound call count.
 * 2. Higher talk time.
 * 3. Lower Agent DC rate, compared as dcA * callsB <=> dcB * callsA so the
 *    rate is never divided and a zero call count cannot be scored.
 * 4. Lower Agent DC count.
 * 5. Name, then user id.
 */
final class TeamCallChampionRanker
{
    /**
     * @param  list<AgentPerformanceStaffRow>  $staff
     * @param  array<int, TeamActivityCallMetrics>  $callsByUserId
     * @param  list<int>  $eligibleUserIds
     * @return list<array{userId: int, name: string, calls: int, talk: int, dc: int}>
     */
    public function ranked(array $staff, array $callsByUserId, array $eligibleUserIds): array
    {
        $allowed = array_fill_keys($eligibleUserIds, true);
        $rows = [];

        foreach ($staff as $row) {
            if (! isset($allowed[$row->userId])) {
                continue;
            }

            $metrics = $callsByUserId[$row->userId] ?? null;

            if (! $metrics instanceof TeamActivityCallMetrics || $metrics->totalCount <= 0) {
                continue;
            }

            $rows[] = [
                'userId' => $row->userId,
                'name' => $row->name,
                'calls' => $metrics->totalCount,
                'talk' => $metrics->talkDurationSeconds,
                'dc' => $metrics->agentDisconnectedCount,
            ];
        }

        usort($rows, function (array $left, array $right): int {
            return [
                $right['calls'],
                $right['talk'],
                $left['dc'] * $right['calls'],
                $left['dc'],
                $left['name'],
                $left['userId'],
            ] <=> [
                $left['calls'],
                $left['talk'],
                $right['dc'] * $left['calls'],
                $right['dc'],
                $right['name'],
                $right['userId'],
            ];
        });

        return $rows;
    }
}
