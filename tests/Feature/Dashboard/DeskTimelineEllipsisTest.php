<?php

namespace Tests\Feature\Dashboard;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DeskTimelineEllipsisTest extends TestCase
{
    use RefreshDatabase;

    public function test_timeline_partial_preserves_tooltip_for_long_ranges(): void
    {
        $created = now('Asia/Kolkata')->setDate(2026, 11, 29)->setTime(13, 16, 0);
        $updated = now('Asia/Kolkata')->setDate(2026, 11, 30)->setTime(9, 42, 0);

        $serviceCase = new class($created, $updated)
        {
            public function __construct(
                public readonly Carbon $created_at,
                public readonly Carbon $updated_at,
            ) {}
        };

        $html = view('dashboard.partials.timeline-cell', ['serviceCase' => $serviceCase])->render();

        $this->assertStringContainsString('29 Nov, 13:16 → 30 Nov, 09:42', $html);
        $this->assertStringContainsString('title="Created:', $html);
    }

    public function test_dashboard_css_ellipsizes_long_timeline_cells(): void
    {
        $css = (string) file_get_contents(base_path('resources/css/app.css'));

        $this->assertStringContainsString('.dashboard-cases-table .dashboard-timeline-cell-wrap .dashboard-timeline-cell', $css);
        $this->assertStringContainsString('text-overflow: ellipsis', $css);
    }
}
