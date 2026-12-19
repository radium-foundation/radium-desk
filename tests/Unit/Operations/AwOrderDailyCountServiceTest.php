<?php

namespace Tests\Unit\Operations;

use App\Models\Order;
use App\Models\User;
use App\Services\Operations\AwOrderDailyCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AwOrderDailyCountServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'Asia/Kolkata',
            'operations_aw_orders.daily_telegram.report_timezone' => 'Asia/Kolkata',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_awoc_counts_completed_aw_orders_for_report_day(): void
    {
        $actor = User::factory()->create();
        $service = app(AwOrderDailyCountService::class);
        $reportDate = $service->previousReportDate();

        Order::query()->create([
            'order_id' => 'RD-AWOC-1',
            'transaction_id' => 'AW-08-12-26-99',
            'status' => 'active',
            'created_by' => $actor->id,
            'created_at' => Carbon::parse('2026-12-08 10:00:00', 'Asia/Kolkata'),
            'completed_at' => Carbon::parse('2026-12-08 17:30:00', 'Asia/Kolkata'),
        ]);

        Order::query()->create([
            'order_id' => 'RD-AWOC-2',
            'transaction_id' => 'AW-09-12-26-01',
            'status' => 'active',
            'created_by' => $actor->id,
            'created_at' => Carbon::parse('2026-12-09 07:00:00', 'Asia/Kolkata'),
            'completed_at' => Carbon::parse('2026-12-09 07:30:00', 'Asia/Kolkata'),
        ]);

        $this->assertSame(1, $service->countCompletedForReportDate($reportDate));
        $this->assertSame(0, $service->countForReportDate($reportDate));
    }
}