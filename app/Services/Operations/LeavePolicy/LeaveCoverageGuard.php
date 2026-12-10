<?php

namespace App\Services\Operations\LeavePolicy;

use App\Enums\LeaveRequestStatus;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class LeaveCoverageGuard
{
    /**
     * @return array{triad_configured: bool, admin_pair_configured: bool}
     */
    public function configurationStatus(): array
    {
        $triadEmails = $this->configuredTriadEmails();

        return [
            'triad_configured' => count($triadEmails) === 3 && count($this->resolveTriadUserIds()) === 3,
            'triad_email_count' => count($triadEmails),
            'admin_pair_configured' => count($this->resolveAdminPairUserIds()) === 2,
        ];
    }

    /**
     * @param  list<int>  $excludeLeaveRequestIds
     */
    public function assertCoverageAllows(
        User $requester,
        Carbon $effectiveStart,
        Carbon $effectiveEnd,
        array $excludeLeaveRequestIds = [],
        bool $countPendingPeerLeaves = true,
    ): void {
        $this->assertTriadGroupReadyForMember($requester);
        $this->assertTriadCoverage($requester, $effectiveStart, $effectiveEnd, $excludeLeaveRequestIds, $countPendingPeerLeaves);
        $this->assertAdminPairCoverage($requester, $effectiveStart, $effectiveEnd, $excludeLeaveRequestIds, $countPendingPeerLeaves);
        $this->assertMaxOneGroupCoverage(
            config('leave_policy.coverage.support_max_one_emails', []),
            'Support team',
            $requester,
            $effectiveStart,
            $effectiveEnd,
            $excludeLeaveRequestIds,
            $countPendingPeerLeaves,
        );
        $this->assertMaxOneGroupCoverage(
            config('leave_policy.coverage.mumbai_pair_emails', []),
            'Mumbai office',
            $requester,
            $effectiveStart,
            $effectiveEnd,
            $excludeLeaveRequestIds,
            $countPendingPeerLeaves,
        );
    }

    /**
     * @param  list<string>  $groupEmails
     * @param  list<int>  $excludeLeaveRequestIds
     */
    public function assertMaxOneGroupCoverage(
        array $groupEmails,
        string $groupLabel,
        User $requester,
        Carbon $effectiveStart,
        Carbon $effectiveEnd,
        array $excludeLeaveRequestIds,
        bool $countPendingPeerLeaves,
    ): void {
        if ($groupEmails === []) {
            return;
        }

        $groupIds = $this->resolveUserIdsFromEmails($groupEmails);
        if (count($groupIds) < 2) {
            return;
        }

        if (! in_array((int) $requester->id, $groupIds, true)) {
            return;
        }

        $cursor = $effectiveStart->copy()->startOfDay();
        $end = $effectiveEnd->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $dayKey = $cursor->toDateString();

            foreach ($groupIds as $peerId) {
                if ((int) $peerId === (int) $requester->id) {
                    continue;
                }

                if ($this->userHasActiveLeaveCovering(
                    $peerId,
                    $dayKey,
                    $excludeLeaveRequestIds,
                    $countPendingPeerLeaves,
                    (int) $requester->id,
                )) {
                    throw ValidationException::withMessages([
                        'start_date' => "{$groupLabel} coverage rule: only 1 team member can be on leave on "
                            .$dayKey.'. Submit a manual exception for Management review.',
                    ]);
                }
            }

            $cursor->addDay();
        }
    }

    /**
     * Fail closed when a triad-listed employee submits leave but the group is not fully configured.
     */
    public function assertTriadGroupReadyForMember(User $requester): void
    {
        $configuredEmails = $this->configuredTriadEmails();
        if ($configuredEmails === []) {
            return;
        }

        $requesterEmail = strtolower(trim((string) $requester->email));
        if (! in_array($requesterEmail, $configuredEmails, true)) {
            return;
        }

        $resolvedIds = $this->resolveTriadUserIds();
        if (count($configuredEmails) !== 3 || count($resolvedIds) !== 3) {
            throw ValidationException::withMessages([
                'start_date' => 'Operational coverage group is not fully configured (need three active matching accounts). '
                    .'Leave cannot be processed until WORKFORCE_LEAVE_COVERAGE_TRIAD_EMAILS is complete.',
            ]);
        }
    }

    /**
     * @param  list<int>  $excludeLeaveRequestIds
     */
    private function assertTriadCoverage(
        User $requester,
        Carbon $effectiveStart,
        Carbon $effectiveEnd,
        array $excludeLeaveRequestIds,
        bool $countPendingPeerLeaves,
    ): void {
        $triadIds = $this->resolveTriadUserIds();
        if (count($this->configuredTriadEmails()) !== 3 || count($triadIds) !== 3) {
            return;
        }

        if (! in_array((int) $requester->id, $triadIds, true)) {
            return;
        }

        $cursor = $effectiveStart->copy()->startOfDay();
        $end = $effectiveEnd->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $onLeaveTriad = $this->triadOnLeaveOnDate(
                $triadIds,
                $cursor,
                $requester,
                $excludeLeaveRequestIds,
                $countPendingPeerLeaves,
            );
            if (count($onLeaveTriad) >= 3) {
                throw ValidationException::withMessages([
                    'start_date' => 'Operational coverage rule: Shubhanshi, Abhinav and Kanchan cannot all be on leave on '
                        .$cursor->toDateString().'. Submit a manual exception for Management review.',
                ]);
            }
            $cursor->addDay();
        }
    }

    /**
     * @param  list<int>  $triadIds
     * @param  list<int>  $excludeLeaveRequestIds
     * @return list<int> user ids on leave that day (including hypothetical requester)
     */
    private function triadOnLeaveOnDate(
        array $triadIds,
        Carbon $day,
        User $requester,
        array $excludeLeaveRequestIds,
        bool $countPendingPeerLeaves,
    ): array {
        $onLeave = [];
        $dayKey = $day->toDateString();

        foreach ($triadIds as $userId) {
            $wouldBeOnLeave = (int) $userId === (int) $requester->id
                || $this->userHasActiveLeaveCovering(
                    $userId,
                    $dayKey,
                    $excludeLeaveRequestIds,
                    $countPendingPeerLeaves,
                    (int) $requester->id,
                );

            if ($wouldBeOnLeave) {
                $onLeave[] = (int) $userId;
            }
        }

        return $onLeave;
    }

    /**
     * @param  list<int>  $excludeLeaveRequestIds
     */
    private function assertAdminPairCoverage(
        User $requester,
        Carbon $effectiveStart,
        Carbon $effectiveEnd,
        array $excludeLeaveRequestIds,
        bool $countPendingPeerLeaves,
    ): void {
        $pairIds = $this->resolveAdminPairUserIds();
        if (count($pairIds) !== 2) {
            return;
        }

        if (! in_array((int) $requester->id, $pairIds, true)) {
            return;
        }

        $cursor = $effectiveStart->copy()->startOfDay();
        $end = $effectiveEnd->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $dayKey = $cursor->toDateString();
            $both = true;
            foreach ($pairIds as $userId) {
                $onLeave = (int) $userId === (int) $requester->id
                    || $this->userHasActiveLeaveCovering(
                        $userId,
                        $dayKey,
                        $excludeLeaveRequestIds,
                        $countPendingPeerLeaves,
                        (int) $requester->id,
                    );
                if (! $onLeave) {
                    $both = false;
                    break;
                }
            }
            if ($both) {
                throw ValidationException::withMessages([
                    'start_date' => 'Administrator coverage rule: Dileep and Avinash cannot both be on leave on '
                        .$dayKey.'. Submit a manual exception for Management review.',
                ]);
            }
            $cursor->addDay();
        }
    }

    /**
     * @param  list<int>  $excludeLeaveRequestIds
     */
    private function userHasActiveLeaveCovering(
        int $userId,
        string $dayKey,
        array $excludeLeaveRequestIds,
        bool $countPendingPeerLeaves = true,
        ?int $requesterUserId = null,
    ): bool {
        $statuses = [LeaveRequestStatus::Approved->value];
        if ($countPendingPeerLeaves
            || ($requesterUserId !== null && $userId === $requesterUserId)) {
            $statuses[] = LeaveRequestStatus::Pending->value;
        }

        return LeaveRequest::query()
            ->where('user_id', $userId)
            ->whereIn('status', $statuses)
            ->when($excludeLeaveRequestIds !== [], fn ($q) => $q->whereNotIn('id', $excludeLeaveRequestIds))
            ->where(function ($query) use ($dayKey): void {
                $query->where(function ($q) use ($dayKey): void {
                    $q->whereNotNull('policy_effective_start_date')
                        ->whereDate('policy_effective_start_date', '<=', $dayKey)
                        ->whereDate('policy_effective_end_date', '>=', $dayKey);
                })->orWhere(function ($q) use ($dayKey): void {
                    $q->whereNull('policy_effective_start_date')
                        ->whereDate('start_date', '<=', $dayKey)
                        ->whereDate('end_date', '>=', $dayKey);
                });
            })
            ->exists();
    }

    /**
     * @return list<int>
     */
    /**
     * @return list<string>
     */
    public function configuredTriadEmails(): array
    {
        return config('leave_policy.coverage.triad_emails', []);
    }

    public function resolveTriadUserIds(): array
    {
        return $this->resolveUserIdsFromEmails($this->configuredTriadEmails());
    }

    /**
     * @return list<int>
     */
    public function resolveAdminPairUserIds(): array
    {
        return $this->resolveUserIdsFromEmails(
            config('leave_policy.coverage.admin_pair_emails', []),
        );
    }

    /**
     * @param  list<string>  $emails
     * @return list<int>
     */
    private function resolveUserIdsFromEmails(array $emails): array
    {
        if ($emails === []) {
            return [];
        }

        return User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($emails): void {
                foreach ($emails as $email) {
                    $query->orWhereRaw('LOWER(email) = ?', [strtolower($email)]);
                }
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function lockCoverageGroupRows(User $requester): void
    {
        $ids = array_unique(array_merge(
            $this->resolveTriadUserIds(),
            $this->resolveAdminPairUserIds(),
            $this->resolveUserIdsFromEmails(config('leave_policy.coverage.support_max_one_emails', [])),
            $this->resolveUserIdsFromEmails(config('leave_policy.coverage.mumbai_pair_emails', [])),
            [(int) $requester->id],
        ));

        if ($ids === []) {
            return;
        }

        LeaveRequest::query()
            ->whereIn('user_id', $ids)
            ->whereIn('status', [
                LeaveRequestStatus::Pending->value,
                LeaveRequestStatus::Approved->value,
            ])
            ->lockForUpdate()
            ->get();
    }
}
