<?php

namespace Tests\Unit\Watchdog;

use App\Services\Watchdog\ReplyPendencyWatchdogService;
use Tests\TestCase;

class ReplyPendencyKpiDelayTest extends TestCase
{
    public function test_whatsapp_kpi_delay_thresholds(): void
    {
        $watchdog = app(ReplyPendencyWatchdogService::class);

        $this->assertNull($watchdog->kpiDelayLevelForWhatsApp(5, 20));
        $this->assertSame('yellow', $watchdog->kpiDelayLevelForWhatsApp(5, 35));
        $this->assertSame('orange', $watchdog->kpiDelayLevelForWhatsApp(5, 75));
        $this->assertSame('red', $watchdog->kpiDelayLevelForWhatsApp(5, 130));
        $this->assertSame('red', $watchdog->kpiDelayLevelForWhatsApp(30, 35));
    }

    public function test_email_kpi_delay_thresholds(): void
    {
        $watchdog = app(ReplyPendencyWatchdogService::class);

        $this->assertNull($watchdog->kpiDelayLevelForEmail(3, 45));
        $this->assertSame('yellow', $watchdog->kpiDelayLevelForEmail(3, 90));
        $this->assertSame('orange', $watchdog->kpiDelayLevelForEmail(3, 300));
        $this->assertSame('red', $watchdog->kpiDelayLevelForEmail(3, 800));
    }

    public function test_kpi_oldest_label_formatting(): void
    {
        $watchdog = app(ReplyPendencyWatchdogService::class);

        $this->assertSame('45m', $watchdog->formatKpiOldestLabel(45));
        $this->assertSame('1h 27m', $watchdog->formatKpiOldestLabel(87));
        $this->assertSame('2h', $watchdog->formatKpiOldestLabel(120));
    }
}