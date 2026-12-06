<?php

namespace App\Jobs\IncomingEmail;

use App\Services\IncomingEmail\IncomingEmailIntakeCounterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class RefreshIncomingEmailDashboardWidgetJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $statDateIso,
    ) {}

    public function handle(IncomingEmailIntakeCounterService $counters): void
    {
        $counters->refreshDashboardWidget(Carbon::parse($this->statDateIso));
    }
}
