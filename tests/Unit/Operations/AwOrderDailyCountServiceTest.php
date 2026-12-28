<?php

namespace Tests\Unit\Operations;

use App\Models\AuditLog;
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

    public function test_awoc_does_not_count_completed_aw_orders_without_reference_change(): void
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
        $this->assertSame(0, $service->countAwReferenceChangedForReportDate($reportDate));
        $this->assertSame(0, $service->countForReportDate($reportDate));
    }

    public function test_awoc_counts_aw_reference_corrected_on_report_day(): void
    {
        $actor = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-AWOC-CORR',
            'transaction_id' => 'AW-08-12-26-01',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);
        $service = app(AwOrderDailyCountService::class);
        $reportDate = Carbon::parse('2026-12-08', 'Asia/Kolkata')->startOfDay();

        $awCorrection = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'service_reference.corrected',
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'old_values' => ['transaction_id' => 'AW-08-12-26-01'],
            'new_values' => ['transaction_id' => 'AW-08-12-26-02'],
        ]);
        $awCorrection->forceFill([
            'created_at' => Carbon::parse('2026-12-08 11:00:00', 'Asia/Kolkata'),
        ])->save();

        $nonAwCorrection = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'service_reference.corrected',
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'old_values' => ['transaction_id' => 'TXN-NON-AW'],
            'new_values' => ['transaction_id' => 'TXN-NEW'],
        ]);
        $nonAwCorrection->forceFill([
            'created_at' => Carbon::parse('2026-12-08 12:00:00', 'Asia/Kolkata'),
        ])->save();

        $this->assertSame(1, $service->countAwReferenceChangedForReportDate($reportDate));
    }

    public function test_awoc_counts_aw_reference_unlocked_on_report_day(): void
    {
        $actor = User::factory()->create();
        $order = Order::query()->create([
            'order_id' => 'RD-AWOC-UNLK',
            'transaction_id' => 'AW-08-12-26-10',
            'status' => 'active',
            'created_by' => $actor->id,
        ]);
        $service = app(AwOrderDailyCountService::class);
        $reportDate = Carbon::parse('2026-12-08', 'Asia/Kolkata')->startOfDay();

        $unlock = AuditLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'transaction.unlocked',
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'old_values' => ['transaction_id' => 'AW-08-12-26-10'],
            'new_values' => ['reason' => 'mistake'],
        ]);
        $unlock->forceFill([
            'created_at' => Carbon::parse('2026-12-08 15:00:00', 'Asia/Kolkata'),
        ])->save();

        $this->assertSame(1, $service->countAwReferenceChangedForReportDate($reportDate));
    }

    public function test_count_for_window_counts_only_half_open_interval(): void
    {
        $actor = User::factory()->create();
        $service = app(AwOrderDailyCountService::class);
        $start = Carbon::parse('2026-12-20 20:00:00', 'Asia/Kolkata');
        $end = Carbon::parse('2026-12-21 10:15:00', 'Asia/Kolkata');

        foreach ([
            ['RD-AW-WIN-IN', 'AW-20-12-26-01', '2026-12-20 21:00:00'],
            ['RD-AW-WIN-OUT', 'AW-20-12-26-02', '2026-12-20 19:30:00'],
            ['RD-AW-WIN-END', 'AW-21-12-26-03', '2026-12-21 10:15:00'],
        ] as [$orderId, $transactionId, $createdAtIst]) {
            $order = new Order([
                'order_id' => $orderId,
                'serial_number' => 'SN-'.$orderId,
                'product_name' => 'Device',
                'device_model' => 'Model',
                'transaction_id' => $transactionId,
                'status' => 'active',
                'created_by' => $actor->id,
            ]);
            $order->created_at = Carbon::parse($createdAtIst, 'Asia/Kolkata');
            $order->save();
        }

        $this->assertSame(1, $service->countForWindow($start, $end));
    }

    public function test_previous_evening_brief_anchor_at_uses_yesterday_2000_before_evening_time(): void
    {
        $service = app(AwOrderDailyCountService::class);
        $at = Carbon::parse('2026-12-21 10:15:00', 'Asia/Kolkata');

        $anchor = $service->previousEveningBriefAnchorAt($at);

        $this->assertSame('2026-12-20 20:00:00', $anchor->format('Y-m-d H:i:s'));
    }

    public function test_previous_evening_brief_anchor_for_evening_brief_ignores_seconds_after_2000(): void
    {
        $service = app(AwOrderDailyCountService::class);
        $at = Carbon::parse('2026-12-21 20:00:02', 'Asia/Kolkata');

        $anchor = $service->previousEveningBriefAnchorAt($at, forEveningBrief: true);

        $this->assertSame('2026-12-20 20:00:00', $anchor->format('Y-m-d H:i:s'));
    }
}
