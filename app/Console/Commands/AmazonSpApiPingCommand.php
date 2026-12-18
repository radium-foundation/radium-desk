<?php

namespace App\Console\Commands;

use App\Services\Finance\Amazon\AmazonSpApiClient;
use App\Services\Finance\Amazon\AmazonSpApiException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('amazon:sp-api:ping')]
#[Description('Verify Amazon SP-API configuration, LWA token exchange, and latest settlement reports.')]
class AmazonSpApiPingCommand extends Command
{
    public function handle(AmazonSpApiClient $client): int
    {
        if (! (bool) config('amazon_sp_api.enabled')) {
            $this->warn('Amazon SP-API is disabled (AMAZON_SP_API_ENABLED=false).');

            return self::SUCCESS;
        }

        if (! $client->isConfigured()) {
            $this->error('Amazon SP-API is enabled but client_id, client_secret, or refresh_token is missing.');

            return self::FAILURE;
        }

        try {
            $client->getAccessToken();
            $this->info('LWA token exchange succeeded.');

            $reports = $client->listSettlementReports(now()->subDays((int) config('amazon_sp_api.default_sync_days', 90)), 5);
            $latest = array_slice($reports, 0, 5);

            if ($latest === []) {
                $this->info('No DONE settlement reports found in the lookback window.');

                return self::SUCCESS;
            }

            $this->table(
                ['Report ID', 'Status', 'Document ID', 'Created'],
                array_map(static fn (array $report): array => [
                    (string) ($report['reportId'] ?? ''),
                    (string) ($report['processingStatus'] ?? ''),
                    (string) ($report['reportDocumentId'] ?? ''),
                    (string) ($report['createdTime'] ?? ''),
                ], $latest),
            );

            return self::SUCCESS;
        } catch (AmazonSpApiException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Amazon SP-API ping failed.');

            return self::FAILURE;
        }
    }
}
