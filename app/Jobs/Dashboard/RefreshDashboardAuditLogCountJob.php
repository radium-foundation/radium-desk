<?php

namespace App\Jobs\Dashboard;

use App\Services\Dashboard\OperatorDashboardCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshDashboardAuditLogCountJob implements ShouldQueue
{
    use Queueable;

    public function handle(OperatorDashboardCache $cache): void
    {
        $cache->refreshAuditLogCount();
    }
}
