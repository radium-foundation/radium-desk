<?php

namespace App\Console\Commands;

use App\Services\Finance\Amazon\AmazonSettlementSyncService;
use App\Services\Finance\Amazon\AmazonSpApiException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('amazon:sp-api:sync-settlements {--days=90} {--force}')]
#[Description('Sync Amazon India Flat File V2 settlement reports into Finance reconciliation tables.')]
class AmazonSpApiSyncSettlementsCommand extends Command
{
    public function handle(AmazonSettlementSyncService $sync): int
    {
        if (! (bool) config('amazon_sp_api.enabled')) {
            $this->warn('Amazon SP-API is disabled (AMAZON_SP_API_ENABLED=false).');

            return self::SUCCESS;
        }

        $days = (int) ($this->option('days') ?: config('amazon_sp_api.default_sync_days', 90));
        $force = (bool) $this->option('force');

        try {
            $counts = $sync->sync(max(1, $days), $force);
        } catch (AmazonSpApiException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Amazon settlement sync failed.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'fetched=%d synced=%d skipped=%d failed=%d',
            $counts['fetched'],
            $counts['synced'],
            $counts['skipped'],
            $counts['failed'],
        ));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
