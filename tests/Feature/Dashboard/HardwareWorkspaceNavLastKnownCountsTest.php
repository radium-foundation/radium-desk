<?php

namespace Tests\Feature\Dashboard;

use Tests\TestCase;

class HardwareWorkspaceNavLastKnownCountsTest extends TestCase
{
    public function test_pending_nav_renders_cached_counts_and_reserves_ellipsis_for_missing_values(): void
    {
        $cached = $this->renderNav([
            'counts_pending' => true,
            'filter_counts' => [
                'needs_action' => 228,
                'ready_for_pickup' => 4,
                'shipping' => 9,
                'completed' => 12,
            ],
            'scope_counts' => [
                'active' => 1695,
                'shipped' => 12,
            ],
        ]);

        $this->assertMatchesRegularExpression('/data-hardware-filter-count="needs_action"[^>]*>\(228\)/', $cached);
        $this->assertMatchesRegularExpression('/data-hardware-scope-count="active"[^>]*>\(1695\)/', $cached);
        $this->assertDoesNotMatchRegularExpression('/data-hardware-count-key="needs_action"[^>]*data-hardware-count-pending="1"/', $cached);
        $this->assertDoesNotMatchRegularExpression('/data-hardware-count-key="active"[^>]*data-hardware-count-pending="1"/', $cached);

        $cold = $this->renderNav([
            'counts_pending' => true,
            'filter_counts' => [],
            'scope_counts' => [],
        ]);

        $this->assertMatchesRegularExpression('/data-hardware-count-key="needs_action"[^>]*data-hardware-count-pending="1"[^>]*>…/', $cold);
        $this->assertMatchesRegularExpression('/data-hardware-count-key="active"[^>]*data-hardware-count-pending="1"[^>]*>…/', $cold);
        $this->assertDoesNotMatchRegularExpression('/data-hardware-filter-count="needs_action"[^>]*>\(\d+\)/', $cold);
    }

    public function test_last_known_hardware_counts_are_kept_for_one_day(): void
    {
        $this->assertSame(86400, (int) config('dashboard.hardware_counts_last_known_ttl_seconds'));
    }

    /**
     * @param  array<string, mixed>  $hardwareWorkspace
     */
    private function renderNav(array $hardwareWorkspace): string
    {
        return view('dashboard.partials.hardware-workspace-nav', [
            'hardwareWorkspace' => array_merge([
                'scope' => 'active',
                'filter' => 'needs_action',
                'search' => '',
                'shiprocket_balance_pending' => false,
            ], $hardwareWorkspace),
        ])->render();
    }
}
