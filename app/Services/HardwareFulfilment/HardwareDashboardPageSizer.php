<?php

namespace App\Services\HardwareFulfilment;

use Illuminate\Http\Request;

/**
 * Hardware dashboard row pagination.
 *
 * Page size comes only from the whitelisted hw_per_page query param.
 */
final class HardwareDashboardPageSizer
{
    public const DEFAULT_PER_PAGE = 25;

    /** @var list<int> */
    public const ALLOWED_PER_PAGE = [25, 50, 100];

    public function __construct(
        public readonly int $initialPerPage,
        public readonly int $standardPerPage,
        public readonly int $skeletonRowCount,
    ) {}

    public static function fromConfig(): self
    {
        $config = config('dashboard');

        return new self(
            max(1, (int) ($config['hardware_rows_initial_per_page'] ?? 10)),
            self::DEFAULT_PER_PAGE,
            max(1, (int) ($config['hardware_skeleton_row_count'] ?? 10)),
        );
    }

    public static function perPageFromRequest(Request $request): int
    {
        return self::resolvePerPage($request->query('hw_per_page'));
    }

    public static function resolvePerPage(mixed $value): int
    {
        if (is_int($value) && in_array($value, self::ALLOWED_PER_PAGE, true)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1) {
            $parsed = (int) $value;
            if (in_array($parsed, self::ALLOWED_PER_PAGE, true)) {
                return $parsed;
            }
        }

        return self::DEFAULT_PER_PAGE;
    }

    public function progressiveEnabled(Request $request): bool
    {
        return $request->boolean('hw_progressive');
    }

    /**
     * @return array{page: int, offset: int, limit: int, per_page: int}
     */
    public function sliceFor(Request $request, int $page): array
    {
        $page = max(1, $page);
        $perPage = self::perPageFromRequest($request);

        return [
            'page' => $page,
            'offset' => ($page - 1) * $perPage,
            'limit' => $perPage,
            'per_page' => $perPage,
        ];
    }

    public function lastPage(int $total, Request $request): int
    {
        if ($total <= 0) {
            return 1;
        }

        return max(1, (int) ceil($total / self::perPageFromRequest($request)));
    }
}
