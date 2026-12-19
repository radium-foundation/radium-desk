<?php

namespace App\Console\Commands;

use App\Services\IncomingEmail\IncomingEmailGmailSpamRescueService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('inbound-email:rescue-gmail-spam {--dry-run : Inspect matching spam messages without ingesting}')]
#[Description('Rescue customer-related Gmail Spam messages into the incoming email intake pipeline (read-only Gmail API)')]
class RescueGmailSpamInboundEmailCommand extends Command
{
    public function __construct(
        private readonly IncomingEmailGmailSpamRescueService $rescueService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! config('inbound_email.enabled')
            || ! config('inbound_email.gmail.enabled')
            || ! config('inbound_email.gmail.spam_rescue.enabled')) {
            $this->info('Gmail spam rescue is disabled.');

            return self::SUCCESS;
        }

        try {
            $result = $this->rescueService->rescue($dryRun);
        } catch (Throwable $exception) {
            Log::error('[GmailSpamRescue] scheduled rescue failed.', [
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($result['skipped_run'] ?? false) {
            $this->info('Gmail spam rescue skipped; another run is already in progress.');

            return self::SUCCESS;
        }

        $this->table(
            ['Metric', 'Value'],
            [
                ['Mailboxes', (string) $result['mailboxes']],
                ['Scanned (spam IDs)', (string) $result['scanned']],
                ['Already ingested', (string) $result['already_ingested']],
                ['Matched', (string) $result['matched']],
                ['Rescued', (string) $result['rescued']],
                ['Skipped (non-matching)', (string) $result['skipped_non_matching']],
                ['Failed fetches', (string) $result['failed']],
                ['Dry run', $dryRun ? 'yes' : 'no'],
            ],
        );

        if ($dryRun && $result['matches'] !== []) {
            $this->newLine();
            $this->info('Matched messages (dry run — not ingested):');
            $this->table(
                ['Mailbox', 'Gmail ID', 'From', 'Subject', 'Reason'],
                array_map(static fn (array $row): array => [
                    $row['mailbox'],
                    $row['gmail_message_id'],
                    $row['from_email'],
                    $row['subject'] ?? '(no subject)',
                    $row['match_reason'],
                ], $result['matches']),
            );
        }

        Log::info('[GmailSpamRescue] Rescue run completed.', [
            'mailboxes' => $result['mailboxes'],
            'scanned' => $result['scanned'],
            'already_ingested' => $result['already_ingested'],
            'matched' => $result['matched'],
            'rescued' => $result['rescued'],
            'skipped_non_matching' => $result['skipped_non_matching'],
            'failed' => $result['failed'],
            'dry_run' => $dryRun,
        ]);

        return self::SUCCESS;
    }
}