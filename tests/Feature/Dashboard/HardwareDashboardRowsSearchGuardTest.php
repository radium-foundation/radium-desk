<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HardwareFulfilmentState;
use App\Http\Middleware\ThrottleHardwareDashboardRows;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Tests\Feature\Dashboard\Concerns\CreatesHardwareDashboardFulfilments;
use Tests\TestCase;

class HardwareDashboardRowsSearchGuardTest extends TestCase
{
    use CreatesHardwareDashboardFulfilments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seedCatalog();
        Bus::fake();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        Carbon::setTestNow();
        config(['dashboard.hardware_rows_rate_limit_per_minute' => 10000]);

        parent::tearDown();
    }

    public function test_order_id_search_uses_indexed_prefix_and_bounds_queries(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->fulfilment('RDP151001', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDP151884', HardwareFulfilmentState::ReadyForFulfilment);
        $this->fulfilment('RDE000001', HardwareFulfilmentState::ReadyForFulfilment);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_scope' => 'active',
                'hw_filter' => 'needs_action',
                'hw_page' => 1,
                'hw_progressive' => 1,
                'q' => 'RDP151',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
            ]))
            ->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $html = (string) $response->json('rows_html');
        $this->assertStringContainsString('RDP151001', $html);
        $this->assertStringContainsString('RDP151884', $html);
        $this->assertStringNotContainsString('RDE000001', $html);
        $this->assertSame(2, (int) $response->json('unfiltered_total'));
        $this->assertSame(2, substr_count($html, 'data-hardware-select'));
        $this->assertLessThan(40, count($queries), 'Search refreshed too many queries.');
        $this->assertSame(0, $this->queriesMatching($queries, 'hardware_identifier_page'));
        $this->assertSame(0, $this->queriesMatching($queries, 'search_coi'));
        $this->assertNotContains('%RDP151%', $this->bindings($queries));
        $this->assertContains('RDP151%', $this->bindings($queries));
    }

    public function test_serial_prefix_and_customer_name_search_stay_accurate(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $serialFulfilment = $this->fulfilment('RDE555001', HardwareFulfilmentState::ReadyForFulfilment, serial: true);
        $serialFulfilment->serials()->update(['serial_number' => 'ZX9RDP151']);

        $named = $this->fulfilment('RDE900111', HardwareFulfilmentState::ReadyForFulfilment);
        CommerceOrder::query()->whereKey($named->commerce_order_id)->update(['customer_name' => 'Zyphrion Buyer']);
        Order::query()->where('order_id', 'RDE900111')->update(['customer_name' => 'Zyphrion Buyer']);

        $serial = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
                'hw_progressive' => 1,
                'q' => 'ZX9RDP151',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
            ]))
            ->assertOk();

        $this->assertStringContainsString('RDE555001', (string) $serial->json('rows_html'));
        $this->assertSame(1, (int) $serial->json('unfiltered_total'));

        $name = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
                'hw_progressive' => 1,
                'q' => 'Zyphrion',
            ]))
            ->assertOk();

        $this->assertStringContainsString('RDE900111', (string) $name->json('rows_html'));
        $this->assertSame(1, (int) $name->json('unfiltered_total'));
    }

    public function test_phone_prefix_search_matches_the_order_phone(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->fulfilment('RDE777001', HardwareFulfilmentState::ReadyForFulfilment);
        Order::query()->where('order_id', 'RDE777001')->update(['customer_phone' => '9811111111']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'hw_filter' => 'needs_action',
                'hw_progressive' => 1,
                'q' => '9811111111',
                'hw_chunk_limit' => 4,
                'hw_chunk_offset' => 0,
            ]))
            ->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertStringContainsString('RDE777001', (string) $response->json('rows_html'));
        $this->assertSame(1, (int) $response->json('unfiltered_total'));
        $this->assertContains('9811111111%', $this->bindings($queries));
        $this->assertNotContains('%9811111111%', $this->bindings($queries));
    }

    public function test_fast_overlap_waits_for_the_inflight_lock_then_returns_rows(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->fulfilment('RDP184', HardwareFulfilmentState::ReadyForFulfilment);

        $actor = 'user:'.$admin->getAuthIdentifier();
        RateLimiter::clear(ThrottleHardwareDashboardRows::rateKey($actor));
        $held = Cache::lock(ThrottleHardwareDashboardRows::lockKey($actor), 30);
        $this->assertTrue($held->get());

        Sleep::fake(true, true);
        $released = false;
        Sleep::whenFakingSleep(function () use ($held, &$released): void {
            if ($released) {
                return;
            }

            $held->release();
            $released = true;
        });

        try {
            $this->actingAs($admin)
                ->getJson(route('dashboard.hardware.rows', [
                    'q' => 'RDP184',
                    'hw_progressive' => 1,
                    'hw_chunk_limit' => 4,
                    'hw_chunk_offset' => 0,
                ]))
                ->assertOk()
                ->assertJsonPath('unfiltered_total', 1);

            $this->assertTrue($released);
        } finally {
            $held->release();
            Sleep::fake(false);
            Carbon::setTestNow();
        }
    }

    public function test_lock_held_past_the_brief_wait_returns_429_without_searching(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $this->fulfilment('RDP151001', HardwareFulfilmentState::ReadyForFulfilment);

        $actor = 'user:'.$admin->getAuthIdentifier();
        RateLimiter::clear(ThrottleHardwareDashboardRows::rateKey($actor));
        $held = Cache::lock(ThrottleHardwareDashboardRows::lockKey($actor), 30);
        $this->assertTrue($held->get());

        Sleep::fake(true, true);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->actingAs($admin)
                ->getJson(route('dashboard.hardware.rows', [
                    'q' => 'RDP151',
                    'hw_progressive' => 1,
                    'hw_chunk_limit' => 4,
                    'hw_chunk_offset' => 0,
                ]))
                ->assertStatus(429)
                ->assertJsonPath('message', 'Too many hardware queue refreshes. Please wait a moment.')
                ->assertHeader('Retry-After');

            $this->assertSame(0, $this->queriesMatching(DB::getQueryLog(), 'hardware_fulfilments'));
        } finally {
            $held->release();
            Sleep::fake(false);
            Carbon::setTestNow();
            RateLimiter::clear(ThrottleHardwareDashboardRows::rateKey($actor));
        }

        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', [
                'q' => 'RDP151',
                'hw_progressive' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('unfiltered_total', 1);
    }

    public function test_per_user_rate_limit_caps_rows_refreshes(): void
    {
        config(['dashboard.hardware_rows_rate_limit_per_minute' => 2]);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $actor = 'user:'.$admin->getAuthIdentifier();
        RateLimiter::clear(ThrottleHardwareDashboardRows::rateKey($actor));
        Cache::forget(ThrottleHardwareDashboardRows::lockKey($actor));

        $params = [
            'hw_filter' => 'needs_action',
            'hw_progressive' => 1,
            'hw_chunk_limit' => 4,
            'hw_chunk_offset' => 0,
        ];

        $this->actingAs($admin)->getJson(route('dashboard.hardware.rows', $params))->assertOk();
        $this->actingAs($admin)->getJson(route('dashboard.hardware.rows', $params))->assertOk();
        $this->actingAs($admin)
            ->getJson(route('dashboard.hardware.rows', $params))
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    /**
     * @param  list<array{query: string, bindings: list<mixed>}>  $queries
     */
    private function queriesMatching(array $queries, string $needle): int
    {
        return count(array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], $needle),
        ));
    }

    /**
     * @param  list<array{query: string, bindings: list<mixed>}>  $queries
     * @return list<string>
     */
    private function bindings(array $queries): array
    {
        $bindings = [];
        foreach ($queries as $query) {
            foreach ($query['bindings'] as $binding) {
                if (is_string($binding)) {
                    $bindings[] = $binding;
                }
            }
        }

        return $bindings;
    }
}
