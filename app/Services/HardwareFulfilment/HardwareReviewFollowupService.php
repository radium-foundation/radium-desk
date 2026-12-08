<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareReviewFollowupStatus;
use App\Enums\HardwareReviewOutcome;
use App\Models\HardwareFulfilment;
use App\Models\HardwareReviewFollowup;
use App\Models\Incident;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class HardwareReviewFollowupService
{
    public const DAILY_CLAIM_LIMIT = 5;

    /**
     * @param  list<int>  $fulfilmentIds
     * @return array{
     *     review_claims: array<int, array{status: string, name: string}>,
     *     can_administer_review: bool,
     *     review_assignees: list<array{id: int, name: string}>
     * }
     */
    public function rowContext(?User $user, array $fulfilmentIds): array
    {
        $canAdminister = $user !== null && self::canAdminister($user);

        return [
            'review_claims' => $this->claimsFor($fulfilmentIds),
            'can_administer_review' => $canAdminister,
            'review_assignees' => $canAdminister ? $this->assigneeOptions() : [],
        ];
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return array{
     *     review_claims: array<int, array{status: string, name: string}>,
     *     can_administer_review: bool,
     *     review_assignees: list<array{id: int, name: string}>
     * }
     */
    public function rowContextForRows(?User $user, Collection $rows): array
    {
        $ids = $rows
            ->map(static fn (mixed $row): int => (int) ($row->fulfilmentId ?? 0))
            ->filter(static fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        return $this->rowContext($user, $ids);
    }

    public function claim(User $user, HardwareFulfilment $fulfilment): HardwareReviewFollowup
    {
        if (! HardwareReviewCohort::contains($fulfilment)) {
            throw new HardwareReviewClaimException(
                'ineligible',
                'This order is not in the review queue.',
                422,
            );
        }

        if (! $this->hasLinkedSupportCase($fulfilment)) {
            throw new HardwareReviewClaimException(
                'no_support_case',
                'This order has no linked Support Case, so it cannot be claimed.',
                422,
            );
        }

        try {
            return DB::transaction(function () use ($user, $fulfilment): HardwareReviewFollowup {
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $existing = HardwareReviewFollowup::query()
                    ->where('hardware_fulfilment_id', $fulfilment->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing?->status === HardwareReviewFollowupStatus::Claimed) {
                    $existing->loadMissing('claimer');

                    throw new HardwareReviewClaimException(
                        'conflict',
                        'Already claimed by '.$existing->ownerName(),
                        409,
                    );
                }

                if ($existing?->status === HardwareReviewFollowupStatus::Dismissed) {
                    throw new HardwareReviewClaimException(
                        'dismissed',
                        'This review is already complete.',
                        409,
                    );
                }

                $this->assertUnderDailyLimit($user->id);

                return HardwareReviewFollowup::query()->create([
                    'hardware_fulfilment_id' => $fulfilment->id,
                    'order_id' => $fulfilment->support_order_id,
                    'claimed_by' => $user->id,
                    'claimed_at' => Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE),
                    'claimed_date_ist' => $this->todayIst(),
                    'status' => HardwareReviewFollowupStatus::Claimed,
                ]);
            });
        } catch (UniqueConstraintViolationException|QueryException $exception) {
            if (! $this->isUniqueConstraintViolation($exception)) {
                throw $exception;
            }

            $existing = HardwareReviewFollowup::query()
                ->with('claimer')
                ->where('hardware_fulfilment_id', $fulfilment->id)
                ->first();

            throw new HardwareReviewClaimException(
                'conflict',
                'Already claimed by '.($existing?->ownerName() ?? 'another agent'),
                409,
            );
        }
    }

    public function dismiss(
        User $admin,
        HardwareFulfilment $fulfilment,
        HardwareReviewOutcome $outcome,
        ?string $notes,
    ): HardwareReviewFollowup {
        if (! HardwareReviewCohort::contains($fulfilment)) {
            throw new HardwareReviewClaimException(
                'ineligible',
                'This order is not in the review queue.',
                422,
            );
        }

        $notes = trim((string) $notes);

        return DB::transaction(function () use ($admin, $fulfilment, $outcome, $notes): HardwareReviewFollowup {
            $existing = HardwareReviewFollowup::query()
                ->where('hardware_fulfilment_id', $fulfilment->id)
                ->lockForUpdate()
                ->first();

            if ($existing?->status === HardwareReviewFollowupStatus::Dismissed) {
                throw new HardwareReviewClaimException(
                    'dismissed',
                    'This review is already complete.',
                    409,
                );
            }

            $attributes = [
                'status' => HardwareReviewFollowupStatus::Dismissed,
                'outcome' => $outcome,
                'dismissed_by' => $admin->id,
                'dismissed_at' => Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE),
                'notes' => $notes !== '' ? $notes : null,
            ];

            if ($existing === null) {
                return HardwareReviewFollowup::query()->create([
                    ...$attributes,
                    'hardware_fulfilment_id' => $fulfilment->id,
                    'order_id' => $fulfilment->support_order_id,
                ]);
            }

            $existing->fill($attributes);
            $existing->save();

            return $existing;
        });
    }

    public function release(HardwareFulfilment $fulfilment): void
    {
        DB::transaction(function () use ($fulfilment): void {
            $existing = HardwareReviewFollowup::query()
                ->where('hardware_fulfilment_id', $fulfilment->id)
                ->lockForUpdate()
                ->first();

            if ($existing === null || $existing->status !== HardwareReviewFollowupStatus::Claimed) {
                throw new HardwareReviewClaimException(
                    'not_claimed',
                    'This order is not claimed.',
                    422,
                );
            }

            $existing->delete();
        });
    }

    public function reassign(HardwareFulfilment $fulfilment, User $assignee): HardwareReviewFollowup
    {
        if (! $assignee->is_active || ! self::canClaim($assignee)) {
            throw new HardwareReviewClaimException(
                'assignee',
                'Choose an active agent to reassign this order.',
                422,
            );
        }

        return DB::transaction(function () use ($fulfilment, $assignee): HardwareReviewFollowup {
            User::query()->whereKey($assignee->id)->lockForUpdate()->first();

            $existing = HardwareReviewFollowup::query()
                ->where('hardware_fulfilment_id', $fulfilment->id)
                ->lockForUpdate()
                ->first();

            if ($existing === null || $existing->status !== HardwareReviewFollowupStatus::Claimed) {
                throw new HardwareReviewClaimException(
                    'not_claimed',
                    'This order is not claimed.',
                    422,
                );
            }

            if ((int) $existing->claimed_by === (int) $assignee->id) {
                return $existing;
            }

            $this->assertUnderDailyLimit($assignee->id, $existing->id);

            $existing->claimed_by = $assignee->id;
            $existing->claimed_at = Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
            $existing->claimed_date_ist = $this->todayIst();
            $existing->save();

            return $existing;
        });
    }

    public static function canClaim(User $user): bool
    {
        return $user->hasAnyRole([
            RolePermissionSeeder::ROLE_AGENT,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ]);
    }

    public static function canAdminister(User $user): bool
    {
        return $user->hasAnyRole([
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ]);
    }

    public function todayHardwareOrderCount(): int
    {
        $timezone = HardwareFulfilmentEligibility::CUTOFF_TIMEZONE;
        $start = Carbon::now($timezone)->startOfDay();
        $end = $start->copy()->addDay();

        return HardwareFulfilment::query()
            ->where('created_at', '>=', HardwareFulfilmentEligibility::createdAtSqlBound($start))
            ->where('created_at', '<', HardwareFulfilmentEligibility::createdAtSqlBound($end))
            ->count();
    }

    private function hasLinkedSupportCase(HardwareFulfilment $fulfilment): bool
    {
        $orderId = (int) ($fulfilment->support_order_id ?? 0);
        if ($orderId <= 0) {
            return false;
        }

        return Incident::query()->where('order_id', $orderId)->exists();
    }

    /**
     * @param  list<int>  $fulfilmentIds
     * @return array<int, array{status: string, name: string}>
     */
    private function claimsFor(array $fulfilmentIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $fulfilmentIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        $claims = [];
        HardwareReviewFollowup::query()
            ->with('claimer:id,name')
            ->whereIn('hardware_fulfilment_id', $ids)
            ->where('status', HardwareReviewFollowupStatus::Claimed)
            ->get()
            ->each(function (HardwareReviewFollowup $followup) use (&$claims): void {
                $claims[(int) $followup->hardware_fulfilment_id] = [
                    'status' => HardwareReviewFollowupStatus::Claimed->value,
                    'name' => $followup->ownerName(),
                ];
            });

        return $claims;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function assigneeOptions(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', function ($query): void {
                $query->whereIn('name', [
                    RolePermissionSeeder::ROLE_AGENT,
                    RolePermissionSeeder::ROLE_ADMIN,
                    RolePermissionSeeder::ROLE_SUPERADMIN,
                ]);
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
            ])
            ->values()
            ->all();
    }

    private function assertUnderDailyLimit(int $userId, ?int $exceptFollowupId = null): void
    {
        $query = HardwareReviewFollowup::query()
            ->where('claimed_by', $userId)
            ->whereDate('claimed_date_ist', $this->todayIst())
            ->whereNotNull('claimed_at');

        if ($exceptFollowupId !== null) {
            $query->where('id', '!=', $exceptFollowupId);
        }

        if ($query->count() >= self::DAILY_CLAIM_LIMIT) {
            throw new HardwareReviewClaimException(
                'limit',
                'Daily claim limit of 5 orders reached',
                422,
            );
        }
    }

    private function todayIst(): string
    {
        return Carbon::now(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE)->toDateString();
    }

    private function isUniqueConstraintViolation(QueryException|UniqueConstraintViolationException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = $exception->errorInfo[0] ?? null;

        return in_array($sqlState, ['23000', '23505', '2067'], true);
    }
}
