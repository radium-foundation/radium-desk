<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\InteraktMessage;
use App\Models\User;
use App\Support\BusinessOrderId;
use App\Support\Orders\OrderCommerceDisplaySerialResolver;
use App\Support\StatutoryInvoice\StatutoryInvoiceNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class UniversalSearchService
{
    public const RESULT_LIMIT = 20;

    /** @var list<string> */
    private const PLACEHOLDER_IDENTITIES = [
        'n/a',
        'na',
        'n.a.',
        'none',
        'null',
        'unknown',
        'not available',
        'nil',
        '-',
        '—',
    ];

    public function __construct(
        private readonly SettingService $settingService,
        private readonly OrderCommerceDisplaySerialResolver $displaySerialResolver,
    ) {}

    /**
     * @return Collection<int, Incident>
     */
    public function search(User $user, string $query): Collection
    {
        $query = trim($query);

        if ($query === '' || ! $user->can('incidents.view')) {
            return collect();
        }

        $tokens = $this->searchTokens($query);

        if ($tokens === []) {
            return collect();
        }

        $exactOrderIdentifier = $this->resolveExactOrderIdentifierSearch($query, $tokens);

        $builder = Incident::query()
            ->with($this->searchEagerRelations());

        foreach ($tokens as $token) {
            $like = '%'.$token.'%';
            $useExactOrderFilters = $exactOrderIdentifier !== null
                && count($tokens) === 1
                && strcasecmp($token, $exactOrderIdentifier) === 0;

            $builder->where(function (Builder $incidentQuery) use ($token, $like, $exactOrderIdentifier, $useExactOrderFilters): void {
                $incidentQuery->where(function (Builder $referenceQuery) use ($token): void {
                    $referenceQuery->matchingReference($token);
                })->orWhereHas('order', function (Builder $orderQuery) use ($token, $like, $exactOrderIdentifier, $useExactOrderFilters): void {
                    if ($useExactOrderFilters && $exactOrderIdentifier !== null) {
                        $this->applyOrderSearchFiltersForExactOrderIdentifier($orderQuery, $exactOrderIdentifier);

                        return;
                    }

                    $this->applyOrderSearchFilters($orderQuery, $like, $token);
                })
                    ->orWhereHas('closeExceptions', fn (Builder $exceptionQuery) => $exceptionQuery
                        ->where('exception_id', 'like', $like));

                if ($this->settingService->getBool('search.notes_enabled', true)) {
                    $incidentQuery->orWhereHas('remarks', fn (Builder $remarkQuery) => $remarkQuery
                        ->where('body', 'like', $like));
                }

                if ($this->settingService->getBool('search.whatsapp_enabled', true)) {
                    $incidentQuery->orWhereHas('order', fn (Builder $orderQuery) => $orderQuery
                        ->whereIn('customer_phone', InteraktMessage::query()
                            ->select('customer_phone')
                            ->where(function (Builder $messageQuery) use ($like): void {
                                $messageQuery->where('template_name', 'like', $like)
                                    ->orWhere('message_id', 'like', $like)
                                    ->orWhere('conversation_id', 'like', $like)
                                    ->orWhere('interakt_customer_id', 'like', $like);
                            })));
                }
            });
        }

        $referenceExactMatches = $this->referenceExactMatchBindings($query);
        $prefix = $query.'%';

        $incidents = $builder
            ->leftJoin('orders as search_order_dates', function (JoinClause $join): void {
                $join->on('search_order_dates.id', '=', 'incidents.order_record_id')
                    ->whereNull('search_order_dates.deleted_at');
            })
            ->select('incidents.*')
            ->orderByRaw(
                'CASE
                    WHEN incidents.reference_no = ?
                      OR incidents.reference_no = ?
                      OR incidents.reference_no = ?
                      OR incidents.reference_no = ?
                      OR EXISTS (
                        SELECT 1 FROM orders
                        WHERE orders.id = incidents.order_id
                          AND (
                            orders.customer_phone = ?
                            OR orders.order_id = ?
                            OR orders.serial_number = ?
                            OR orders.transaction_id = ?
                            OR orders.customer_email = ?
                            OR orders.customer_name = ?
                          )
                      )
                    THEN 0
                    WHEN incidents.reference_no LIKE ?
                      OR EXISTS (
                        SELECT 1 FROM orders
                        WHERE orders.id = incidents.order_id
                          AND (
                            orders.customer_phone LIKE ?
                            OR orders.order_id LIKE ?
                            OR orders.serial_number LIKE ?
                            OR orders.transaction_id LIKE ?
                            OR orders.customer_email LIKE ?
                            OR orders.customer_name LIKE ?
                          )
                      )
                    THEN 1
                    ELSE 2
                END',
                [
                    $referenceExactMatches[0],
                    $referenceExactMatches[1],
                    $referenceExactMatches[2],
                    $referenceExactMatches[3],
                    $query,
                    $query,
                    $query,
                    $query,
                    $query,
                    $query,
                    $prefix,
                    $prefix,
                    $prefix,
                    $prefix,
                    $prefix,
                    $prefix,
                    $prefix,
                ]
            )
            ->orderByRaw('COALESCE(search_order_dates.created_at, incidents.created_at) DESC')
            ->orderByDesc('incidents.id')
            ->limit(self::RESULT_LIMIT)
            ->get();

        if ($exactOrderIdentifier === null) {
            return $incidents;
        }

        return $this->expandExactOrderCustomerHistory($incidents, $exactOrderIdentifier);
    }

    /**
     * Pin the exact order id, then append that customer's other Desk cases.
     *
     * @param  Collection<int, Incident>  $incidents
     * @return Collection<int, Incident>
     */
    private function expandExactOrderCustomerHistory(Collection $incidents, string $exactOrderIdentifier): Collection
    {
        $incidents->loadMissing('order');

        $exact = $incidents
            ->filter(fn (Incident $incident): bool => $this->orderIdentifierMatches($incident, $exactOrderIdentifier))
            ->values();

        if ($exact->isEmpty()) {
            return $incidents;
        }

        $phones = [];
        $emails = [];

        foreach ($exact as $incident) {
            $phones = array_merge($phones, $this->normalizedPhoneCandidates($incident->order?->customer_phone));

            $email = $this->normalizedEmail($incident->order?->customer_email);

            if ($email !== null) {
                $emails[] = $email;
            }
        }

        $phones = array_values(array_unique($phones));
        $emails = array_values(array_unique($emails));

        if ($phones === [] && $emails === []) {
            return $incidents;
        }

        $remaining = self::RESULT_LIMIT - $exact->count();

        if ($remaining <= 0) {
            return $exact->take(self::RESULT_LIMIT)->values();
        }

        $siblings = $this->customerHistoryIncidents(
            $phones,
            $emails,
            $exact->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            $remaining,
        );

        return $exact
            ->concat($siblings)
            ->unique('id')
            ->take(self::RESULT_LIMIT)
            ->values();
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @param  list<int>  $excludeIds
     * @return Collection<int, Incident>
     */
    private function customerHistoryIncidents(array $phones, array $emails, array $excludeIds, int $limit): Collection
    {
        if ($limit <= 0 || ($phones === [] && $emails === [])) {
            return collect();
        }

        $phoneSql = $this->normalizedPhoneSql('orders.customer_phone');
        $emailSql = "LOWER(TRIM(COALESCE(orders.customer_email, '')))";

        $builder = Incident::query()
            ->with($this->searchEagerRelations())
            ->select('incidents.*')
            ->join('orders', function (JoinClause $join): void {
                $join->on('orders.id', '=', 'incidents.order_record_id')
                    ->whereNull('orders.deleted_at');
            })
            ->where(function (Builder $identity) use ($phones, $emails, $phoneSql, $emailSql): void {
                if ($phones !== []) {
                    $identity->orWhereIn(DB::raw($phoneSql), $phones);
                }

                if ($emails !== []) {
                    $identity->orWhereIn(DB::raw($emailSql), $emails);
                }
            });

        if ($excludeIds !== []) {
            $builder->whereNotIn('incidents.id', $excludeIds);
        }

        return $builder
            ->orderByRaw('COALESCE(orders.created_at, incidents.created_at) DESC')
            ->orderByDesc('incidents.id')
            ->limit($limit)
            ->get();
    }

    private function orderIdentifierMatches(Incident $incident, string $exactOrderIdentifier): bool
    {
        $orderId = strtoupper(trim((string) ($incident->order?->order_id ?? '')));

        return $orderId !== '' && $orderId === strtoupper(trim($exactOrderIdentifier));
    }

    /**
     * @return list<string>
     */
    private function normalizedPhoneCandidates(?string $phone): array
    {
        $trimmed = trim((string) $phone);

        if ($trimmed === '' || $this->isPlaceholderIdentity($trimmed)) {
            return [];
        }

        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if ($digits === '' || strlen($digits) < 8 || preg_match('/^0+$/', $digits) === 1) {
            return [];
        }

        $candidates = [$digits];
        $lastTen = strlen($digits) >= 10 ? substr($digits, -10) : null;

        if ($lastTen !== null && preg_match('/^0+$/', $lastTen) !== 1 && strlen($lastTen) >= 8) {
            $candidates[] = $lastTen;
            $candidates[] = '91'.$lastTen;
            $candidates[] = '0'.$lastTen;
        }

        return array_values(array_unique(array_filter(
            $candidates,
            fn (string $candidate): bool => strlen($candidate) >= 8 && preg_match('/^0+$/', $candidate) !== 1,
        )));
    }

    private function normalizedEmail(?string $email): ?string
    {
        $normalized = strtolower(trim((string) $email));

        if ($normalized === '' || ! str_contains($normalized, '@') || $this->isPlaceholderIdentity($normalized)) {
            return null;
        }

        return $normalized;
    }

    private function isPlaceholderIdentity(string $value): bool
    {
        return in_array(strtolower(trim($value)), self::PLACEHOLDER_IDENTITIES, true);
    }

    private function normalizedPhoneSql(string $column): string
    {
        $expression = "COALESCE({$column}, '')";

        foreach ([' ', '-', '+', '(', ')', '.'] as $character) {
            $expression = "REPLACE({$expression}, '{$character}', '')";
        }

        return $expression;
    }

    /**
     * @return list<string|callable>
     */
    private function searchEagerRelations(): array
    {
        return [
            'assignee:id,name',
            'creator:id,name',
            'order' => function (BelongsTo $relation): void {
                $relation->select([
                    'id',
                    'order_id',
                    'customer_phone',
                    'customer_name',
                    'customer_email',
                    'serial_number',
                    'transaction_id',
                    'device_model_id',
                    'product_name',
                    'device_model',
                ]);
            },
            'order.deviceModel:id,name',
            'order.transactionAssigner:id,name',
        ];
    }

    /**
     * @return list<string>
     */
    public function searchTokens(string $query): array
    {
        $tokens = preg_split('/\s+/u', trim($query));

        if ($tokens === false) {
            return [];
        }

        return array_values(array_filter($tokens, fn (string $token): bool => $token !== ''));
    }

    /**
     * @return list<string>
     */
    private function referenceExactMatchBindings(string $query): array
    {
        $sequence = Incident::parseReferenceSequence($query);

        if ($sequence === null) {
            return [$query, $query, $query, $query];
        }

        return array_slice(Incident::referenceMatchVariants($sequence), 0, 4);
    }

    public function applyOrderSearchFilters(Builder $orderQuery, string $like, ?string $token = null): void
    {
        $orderQuery->where(function (Builder $builder) use ($like, $token): void {
            $applied = false;

            if ($this->settingService->getBool('search.mobile_enabled', true)) {
                $builder->where('customer_phone', 'like', $like);
                $applied = true;
            }

            if ($this->settingService->getBool('search.order_id_enabled', true)) {
                $applied ? $builder->orWhere('order_id', 'like', $like) : $builder->where('order_id', 'like', $like);
                $applied = true;
            }

            if ($this->settingService->getBool('search.serial_number_enabled', true)) {
                $applied ? $builder->orWhere('serial_number', 'like', $like) : $builder->where('serial_number', 'like', $like);
                $applied = true;

                $commerceOrderIds = $this->displaySerialResolver->supportOrderIdsMatchingCommerceSerial(
                    $token ?? trim($like, '%'),
                );
                if ($commerceOrderIds !== []) {
                    $applied ? $builder->orWhereIn('id', $commerceOrderIds) : $builder->whereIn('id', $commerceOrderIds);
                    $applied = true;
                }
            }

            if ($this->settingService->getBool('search.transaction_id_enabled', true)) {
                $applied ? $builder->orWhere('transaction_id', 'like', $like) : $builder->where('transaction_id', 'like', $like);
                $applied = true;
            }

            if ($this->settingService->getBool('search.customer_name_enabled', true)) {
                $applied ? $builder->orWhere('customer_name', 'like', $like) : $builder->where('customer_name', 'like', $like);
                $applied = true;
            }

            if ($this->settingService->getBool('search.email_enabled', true)) {
                $applied ? $builder->orWhere('customer_email', 'like', $like) : $builder->where('customer_email', 'like', $like);
                $applied = true;
            }

            $applied ? $builder->orWhere('device_model', 'like', $like) : $builder->where('device_model', 'like', $like);
            $applied = true;

            $builder->orWhere('product_name', 'like', $like);
            $builder->orWhereHas('deviceModel', fn (Builder $deviceModelQuery) => $deviceModelQuery
                ->where('name', 'like', $like));

            if (! $applied) {
                $builder->whereRaw('0 = 1');
            }
        });
    }

    /**
     * Indexed-friendly order filters for a single-token exact business order identifier
     * (equality + prefix on order_id; contains on other enabled fields).
     */
    private function applyOrderSearchFiltersForExactOrderIdentifier(Builder $orderQuery, string $canonicalOrderId): void
    {
        $containsLike = '%'.$canonicalOrderId.'%';
        $prefixLike = $canonicalOrderId.'%';

        $orderQuery->where(function (Builder $builder) use ($canonicalOrderId, $containsLike, $prefixLike): void {
            $applied = false;

            if ($this->settingService->getBool('search.order_id_enabled', true)) {
                $builder->where(function (Builder $orderIdQuery) use ($canonicalOrderId, $prefixLike): void {
                    $orderIdQuery->where('order_id', $canonicalOrderId)
                        ->orWhere('order_id', 'like', $prefixLike);
                });
                $applied = true;
            }

            if ($this->settingService->getBool('search.mobile_enabled', true)) {
                $applied ? $builder->orWhere('customer_phone', 'like', $containsLike) : $builder->where('customer_phone', 'like', $containsLike);
                $applied = true;
            }

            if ($this->settingService->getBool('search.serial_number_enabled', true)) {
                $applied ? $builder->orWhere('serial_number', 'like', $containsLike) : $builder->where('serial_number', 'like', $containsLike);
                $applied = true;

                $commerceOrderIds = $this->displaySerialResolver->supportOrderIdsMatchingCommerceSerial($canonicalOrderId);
                if ($commerceOrderIds !== []) {
                    $applied ? $builder->orWhereIn('id', $commerceOrderIds) : $builder->whereIn('id', $commerceOrderIds);
                    $applied = true;
                }
            }

            if ($this->settingService->getBool('search.transaction_id_enabled', true)) {
                $applied ? $builder->orWhere('transaction_id', 'like', $containsLike) : $builder->where('transaction_id', 'like', $containsLike);
                $applied = true;
            }

            if ($this->settingService->getBool('search.customer_name_enabled', true)) {
                $applied ? $builder->orWhere('customer_name', 'like', $containsLike) : $builder->where('customer_name', 'like', $containsLike);
                $applied = true;
            }

            if ($this->settingService->getBool('search.email_enabled', true)) {
                $applied ? $builder->orWhere('customer_email', 'like', $containsLike) : $builder->where('customer_email', 'like', $containsLike);
                $applied = true;
            }

            $applied ? $builder->orWhere('device_model', 'like', $containsLike) : $builder->where('device_model', 'like', $containsLike);
            $applied = true;

            $builder->orWhere('product_name', 'like', $containsLike);
            $builder->orWhereHas('deviceModel', fn (Builder $deviceModelQuery) => $deviceModelQuery
                ->where('name', 'like', $containsLike));

            if (! $applied) {
                $builder->whereRaw('0 = 1');
            }
        });
    }

    /**
     * @param  list<string>  $tokens
     */
    private function resolveExactOrderIdentifierSearch(string $query, array $tokens): ?string
    {
        if (count($tokens) !== 1) {
            return null;
        }

        if (StatutoryInvoiceNumber::looksLike($query)) {
            return null;
        }

        $normalized = strtoupper(trim($query));

        if ($normalized === '') {
            return null;
        }

        $parsed = BusinessOrderId::parse($normalized);

        if ($parsed !== null) {
            return $parsed['id'];
        }

        if (preg_match('/^(RD|RDE|CF|INQ|ORD)[A-Z0-9\-]+$/', $normalized) === 1) {
            return $normalized;
        }

        if (preg_match('/^RD\d/', $normalized) === 1) {
            return $normalized;
        }

        return null;
    }
}
