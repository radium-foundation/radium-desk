<?php

namespace App\Support\Dashboard;

use App\Models\DeviceModel;
use App\Models\Incident;
use App\Services\DeviceModelAliasNormalizer;
use App\Services\DeviceModelAliasResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class DashboardServiceCaseModelQuickSearch
{
    private const CACHE_KEY = 'operator.dashboard.quick_search.device_model_index:v1';

    private const CACHE_TTL_SECONDS = 300;

    public function __construct(
        private readonly DeviceModelAliasNormalizer $normalizer,
        private readonly DeviceModelAliasResolver $aliasResolver,
    ) {}

    public function isModelScopedQuery(string $query): bool
    {
        return $this->modelScopeForQuery($query) !== null;
    }

    public function incidentMatchesModelScope(Incident $incident, string $query): bool
    {
        $scope = $this->modelScopeForQuery($query);

        if ($scope === null) {
            return false;
        }

        $order = $incident->order;
        $displayName = $order?->displayDeviceModelName();

        if (! filled($displayName)) {
            return false;
        }

        $normalizedDisplay = $this->normalizer->normalize((string) $displayName);

        if ($normalizedDisplay === '') {
            return false;
        }

        if ($scope['resolved_model_id'] !== null && $order !== null && $order->device_model_id !== null) {
            return (int) $order->device_model_id === (int) $scope['resolved_model_id'];
        }

        if ($scope['exact_normalized'] !== null) {
            return $normalizedDisplay === $scope['exact_normalized'];
        }

        $prefix = $scope['prefix_normalized'];

        return $prefix !== null && str_starts_with($normalizedDisplay, $prefix);
    }

    /**
     * @return array{resolved_model_id: ?int, exact_normalized: ?string, prefix_normalized: ?string}|null
     */
    private function modelScopeForQuery(string $query): ?array
    {
        $query = trim($query);

        if ($query === '' || $this->shouldUseGeneralSearch($query)) {
            return null;
        }

        $this->aliasResolver->warmLookup();
        $resolved = $this->aliasResolver->resolve($query);

        if ($resolved !== null) {
            return [
                'resolved_model_id' => $resolved->id,
                'exact_normalized' => $this->normalizer->normalize($resolved->name),
                'prefix_normalized' => null,
            ];
        }

        $normalizedQuery = $this->normalizer->normalize($query);

        if ($normalizedQuery === '') {
            return null;
        }

        $index = $this->modelIndex();

        if (isset($index['aliases'][$normalizedQuery])) {
            $model = $index['aliases'][$normalizedQuery];

            return [
                'resolved_model_id' => $model['id'],
                'exact_normalized' => $model['normalized_name'],
                'prefix_normalized' => null,
            ];
        }

        $prefixMatches = $this->modelsMatchingPrefix($index, $normalizedQuery);

        if ($prefixMatches === []) {
            return null;
        }

        if (count($prefixMatches) === 1) {
            $model = $prefixMatches[0];

            if ($model['normalized_name'] === $normalizedQuery) {
                return [
                    'resolved_model_id' => $model['id'],
                    'exact_normalized' => $model['normalized_name'],
                    'prefix_normalized' => null,
                ];
            }

            if (! $this->isLikelyModelFamilyQuery($normalizedQuery)) {
                return null;
            }

            return [
                'resolved_model_id' => null,
                'exact_normalized' => null,
                'prefix_normalized' => $normalizedQuery,
            ];
        }

        if (! $this->isLikelyModelFamilyQuery($normalizedQuery)) {
            return null;
        }

        return [
            'resolved_model_id' => null,
            'exact_normalized' => null,
            'prefix_normalized' => $normalizedQuery,
        ];
    }

    private function shouldUseGeneralSearch(string $query): bool
    {
        if (str_contains($query, '@')) {
            return true;
        }

        $compact = preg_replace('/\s+/u', '', $query) ?? $query;

        if (preg_match('/^(RD|RDS|RDE|INQ)[A-Z0-9-]*$/i', $compact) === 1) {
            return true;
        }

        if (preg_match('/^SC\d{3,}$/i', $compact) === 1) {
            return true;
        }

        $digitsOnly = preg_replace('/\D+/u', '', $query) ?? '';
        $nonSpaceLength = strlen(preg_replace('/\s+/u', '', $query) ?? $query);

        if ($nonSpaceLength > 0
            && strlen($digitsOnly) >= 10
            && strlen($digitsOnly) >= (int) floor($nonSpaceLength * 0.85)) {
            return true;
        }

        return false;
    }

    private function isLikelyModelFamilyQuery(string $normalizedQuery): bool
    {
        if (strlen($normalizedQuery) < 2) {
            return false;
        }

        if (preg_match('/^\d+$/', $normalizedQuery) === 1) {
            return false;
        }

        return preg_match('/^[a-z]{2,}[0-9]*$/', $normalizedQuery) === 1;
    }

    /**
     * @param  array{models: list<array{id: int, normalized_name: string}>, aliases: array<string, array{id: int, normalized_name: string}>}  $index
     * @return list<array{id: int, normalized_name: string}>
     */
    private function modelsMatchingPrefix(array $index, string $normalizedQuery): array
    {
        $matches = [];

        foreach ($index['models'] as $model) {
            $normalizedName = $model['normalized_name'];

            if ($normalizedName === $normalizedQuery || str_starts_with($normalizedName, $normalizedQuery)) {
                $matches[] = $model;
            }
        }

        return $matches;
    }

    /**
     * @return array{models: list<array{id: int, normalized_name: string}>, aliases: array<string, array{id: int, normalized_name: string}>}
     */
    private function modelIndex(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            $models = [];
            $aliases = [];

            DeviceModel::query()
                ->where('is_active', true)
                ->orderBy('display_order')
                ->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->each(function (DeviceModel $model) use (&$models, &$aliases): void {
                    $normalizedName = $this->normalizer->normalize($model->name);
                    $entry = [
                        'id' => $model->id,
                        'normalized_name' => $normalizedName,
                    ];

                    $models[] = $entry;

                    if ($normalizedName !== '') {
                        $aliases[$normalizedName] = $entry;
                    }

                    if (filled($model->code)) {
                        $normalizedCode = $this->normalizer->normalize((string) $model->code);

                        if ($normalizedCode !== '') {
                            $aliases[$normalizedCode] = $entry;
                        }
                    }

                    foreach ($this->derivedAliasForms($model->name) as $aliasForm) {
                        if ($aliasForm !== '' && $aliasForm !== $normalizedName) {
                            $aliases[$aliasForm] ??= $entry;
                        }
                    }
                });

            return [
                'models' => $models,
                'aliases' => $aliases,
            ];
        });
    }

    /**
     * @return list<string>
     */
    private function derivedAliasForms(string $name): array
    {
        $forms = [];
        $collapsed = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
        $forms[] = $this->normalizer->normalize($collapsed);

        $spaced = Str::of($collapsed)
            ->replaceMatches('/([a-z])([0-9])/i', '$1 $2')
            ->replaceMatches('/([0-9])([a-z])/i', '$1 $2')
            ->toString();

        if ($spaced !== $collapsed) {
            $forms[] = $this->normalizer->normalize($spaced);
        }

        return array_values(array_unique(array_filter($forms)));
    }
}