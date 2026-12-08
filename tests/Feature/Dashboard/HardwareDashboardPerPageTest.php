<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentState;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareDashboardPerPageTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seedCatalog();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    public function test_per_page_whitelist_and_pagination_controls(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        for ($i = 1; $i <= 8; $i++) {
            $this->fulfilment(sprintf('RDE-SMALL-%02d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $small = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', ['hw_filter' => 'all']))
            ->assertOk();

        $this->assertSame(25, (int) $small->json('per_page'));
        $this->assertSame(8, substr_count((string) $small->json('rows_html'), 'data-hardware-select'));
        $smallHtml = (string) $small->json('pagination_html');
        $this->assertStringContainsString('Showing 1–8 of 8', $smallHtml);
        $this->assertStringNotContainsString('data-hardware-load-more', $smallHtml);
        $this->assertStringNotContainsString('data-hardware-pagination-link', $smallHtml);
        $this->assertStringNotContainsString('‹ Prev', $smallHtml);
        $this->assertStringNotContainsString('Next ›', $smallHtml);

        for ($i = 9; $i <= 30; $i++) {
            $this->fulfilment(sprintf('RDE-PAGE-%02d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $default = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => 'abc',
            ]))
            ->assertOk();
        $this->assertSame(25, (int) $default->json('per_page'));
        $this->assertSame(25, substr_count((string) $default->json('rows_html'), 'data-hardware-select'));
        $defaultHtml = (string) $default->json('pagination_html');
        $this->assertStringContainsString('Showing 1–25 of 30', $defaultHtml);
        $this->assertStringContainsString('Page 1 of 2', $defaultHtml);
        $this->assertStringContainsString('Next ›', $defaultHtml);
        $this->assertStringContainsString('hw_per_page=25', $defaultHtml);
        $this->assertStringNotContainsString('data-hardware-load-more', $defaultHtml);

        $invalid = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => 500,
            ]))
            ->assertOk();
        $this->assertSame(25, (int) $invalid->json('per_page'));

        $zero = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => 0,
            ]))
            ->assertOk();
        $this->assertSame(25, (int) $zero->json('per_page'));

        $fifty = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => 50,
            ]))
            ->assertOk();
        $this->assertSame(50, (int) $fifty->json('per_page'));
        $this->assertSame(30, substr_count((string) $fifty->json('rows_html'), 'data-hardware-select'));
        $this->assertStringNotContainsString('data-hardware-pagination-link', (string) $fifty->json('pagination_html'));

        $pageTwo = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => 25,
                'hw_page' => 2,
            ]))
            ->assertOk();
        $this->assertSame(5, substr_count((string) $pageTwo->json('rows_html'), 'data-hardware-select'));
        $this->assertStringContainsString('Showing 26–30 of 30', (string) $pageTwo->json('pagination_html'));
        $this->assertStringContainsString('hw_per_page=25', (string) $pageTwo->json('pagination_html'));
    }

    public function test_hundred_row_hydration_query_count_does_not_scale_with_rows(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        for ($i = 1; $i <= 100; $i++) {
            $this->fulfilment(sprintf('RDE-N1-%03d', $i), HardwareFulfilmentState::ReadyForFulfilment);
        }

        $twentyFive = $this->measuredRows($admin, 25);
        $oneHundred = $this->measuredRows($admin, 100);

        $this->assertSame(25, substr_count((string) $twentyFive['response']->json('rows_html'), 'data-hardware-select'));
        $this->assertSame(100, substr_count((string) $oneHundred['response']->json('rows_html'), 'data-hardware-select'));
        $this->assertSame(100, (int) $oneHundred['response']->json('inspected_fulfilment_count'));

        $queriesAt25 = count($twentyFive['queries']);
        $queriesAt100 = count($oneHundred['queries']);
        $repeatAt25 = $this->maxRepeatedQuery($twentyFive['queries']);
        $repeatAt100 = $this->maxRepeatedQuery($oneHundred['queries']);

        $this->assertLessThan(
            $queriesAt25 + 12,
            $queriesAt100,
            "100-row page ran {$queriesAt100} queries; 25-row page ran {$queriesAt25}.",
        );
        $this->assertLessThanOrEqual(
            $repeatAt25 + 2,
            $repeatAt100,
            "A query repeated {$repeatAt100} times at 100 rows and {$repeatAt25} times at 25 rows.",
        );

        $sql = strtolower(implode("\n", array_map(
            static fn (array $query): string => (string) ($query['query'] ?? ''),
            $oneHundred['queries'],
        )));
        $this->assertMatchesRegularExpression('/\bin\s*\(/', $sql);
        $this->assertStringContainsString('hardware_fulfilments', $sql);
    }

    /**
     * @return array{response: TestResponse, queries: list<array<string, mixed>>}
     */
    private function measuredRows(User $admin, int $perPage): array
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'all',
                'hw_per_page' => $perPage,
            ]))
            ->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [
            'response' => $response,
            'queries' => $queries,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $queries
     */
    private function maxRepeatedQuery(array $queries): int
    {
        $counts = [];
        foreach ($queries as $query) {
            $sql = strtolower(preg_replace('/\s+/', ' ', (string) ($query['query'] ?? '')) ?? '');
            $signature = preg_replace('/\bin\s*\([^)]*\)/', 'in (?)', $sql) ?? $sql;
            $counts[$signature] = ($counts[$signature] ?? 0) + 1;
        }

        return $counts === [] ? 0 : max($counts);
    }
}
