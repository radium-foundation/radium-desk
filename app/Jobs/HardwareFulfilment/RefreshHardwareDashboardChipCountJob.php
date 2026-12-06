<?php

namespace App\Jobs\HardwareFulfilment;

use App\Services\HardwareFulfilment\HardwareDashboardCountsCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class RefreshHardwareDashboardChipCountJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $fromIso,
        private readonly string $toIso,
    ) {}

    public function handle(HardwareDashboardCountsCache $countsCache): void
    {
        $countsCache->refreshChipScopeCounts(
            Carbon::parse($this->fromIso),
            Carbon::parse($this->toIso),
        );
    }
}
