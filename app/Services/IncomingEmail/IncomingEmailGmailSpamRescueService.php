<?php

namespace App\Services\IncomingEmail;

use App\Data\IncomingEmail\NormalizedInboundEmail;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Services\IncomingEmail\Gmail\GmailApiClient;
use App\Services\IncomingEmail\Gmail\GmailMessageFetchException;
use App\Services\IncomingEmail\Gmail\GmailMessageMapper;
use App\Services\IncomingEmail\Gmail\GmailStaleMessageException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only Gmail Spam scan → smart match gate → ingest via IncomingEmailIngestService.
 */
class IncomingEmailGmailSpamRescueService
{
    private const ORCHESTRATOR_LOCK_KEY = 'gmail-spam-rescue:orchestrator';

    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly GmailApiClient $apiClient,
        private readonly GmailMessageMapper $mapper,
        private readonly IncomingEmailIngestService $ingestService,
    ) {}

    /**
     * @return array{
     *     mailboxes: int,
     *     scanned: int,
     *     already_ingested: int,
     *     matched: int,
     *     rescued: int,
     *     skipped_non_matching: int,
     *     failed: int,
     *     dry_run: bool,
     *     skipped_run: bool,
     *     matches: list<array{mailbox: string, gmail_message_id: string, from_email: string, subject: ?string, match_reason: string}>
     * }
     */
    public function rescue(bool $dryRun = false): array
    {
        if (! config('inbound_email.enabled')
            || ! config('inbound_email.gmail.enabled')
            || ! config('inbound_email.gmail.spam_rescue.enabled')) {
            return $this->emptyResult($dryRun);
        }

        $orchestratorLock = Cache::lock(self::ORCHESTRATOR_LOCK_KEY, self::LOCK_SECONDS);

        if (! $orchestratorLock->get()) {
            Log::info('[GmailSpamRescue] Skipping run; another rescue is already in progress.');

            return $this->emptyResult($dryRun, skippedRun: true);
        }

        try {
            return $this->rescueMailboxes($dryRun);
        } finally {
            $orchestratorLock->release();
        }
    }

    /**
     * @return array{
     *     mailboxes: int,
     *     scanned: int,
     *     already_ingested: int,
     *     matched: int,
     *     rescued: int,
     *     skipped_non_matching: int,
     *     failed: int,
     *     dry_run: bool,
     *     skipped_run: bool,
     *     matches: list<array{mailbox: string, gmail_message_id: string, from_email: string, subject: ?string, match_reason: string}>
     * }
     */
    private function rescueMailboxes(bool $dryRun): array
    {
        $mailboxes = $this->syncMailboxes();
        $lookbackDays = max(1, (int) config('inbound_email.gmail.spam_rescue.lookback_days', 2));
        $maxMessages = max(1, (int) config('inbound_email.gmail.spam_rescue.max_messages_per_run', 50));

        $scanned = 0;
        $alreadyIngested = 0;
        $matched = 0;
        $rescued = 0;
        $skippedNonMatching = 0;
        $failed = 0;
        $matches = [];

        foreach ($mailboxes as $mailbox) {
            $messageIds = $this->apiClient->listSpamMessageIds($mailbox, $lookbackDays, $maxMessages);
            $scanned += count($messageIds);

            if ($messageIds === []) {
                continue;
            }

            $ingestedIds = IncomingEmailMessage::query()
                ->where('provider', 'gmail')
                ->whereIn('provider_message_id', $messageIds)
                ->pluck('provider_message_id')
                ->all();

            $ingestedSet = array_fill_keys($ingestedIds, true);
            $candidates = [];

            foreach ($messageIds as $messageId) {
                if (isset($ingestedSet[$messageId])) {
                    $alreadyIngested++;

                    continue;
                }

                $candidates[] = $messageId;
            }

            foreach ($candidates as $messageId) {
                try {
                    $raw = $this->apiClient->getMessage($mailbox, $messageId);
                    $dto = $this->mapper->toNormalized($mailbox, $raw);
                } catch (GmailStaleMessageException) {
                    $failed++;

                    continue;
                } catch (GmailMessageFetchException) {
                    $failed++;

                    continue;
                } catch (Throwable) {
                    $failed++;

                    continue;
                }

                $matchReason = $this->resolveMatchReason($dto);

                if ($matchReason === null) {
                    $skippedNonMatching++;

                    continue;
                }

                $matched++;
                $matches[] = [
                    'mailbox' => $mailbox,
                    'gmail_message_id' => $messageId,
                    'from_email' => $dto->fromEmail,
                    'subject' => $dto->subject,
                    'match_reason' => $matchReason,
                ];

                if ($dryRun) {
                    continue;
                }

                $ingested = $this->ingestService->ingest($this->withoutInboundIgnoredLabels($dto));

                if ($ingested === null) {
                    $failed++;

                    continue;
                }

                $rescued++;

                Log::info('[GmailSpamRescue] Rescued customer email from Gmail Spam.', [
                    'mailbox' => $mailbox,
                    'gmail_message_id' => $messageId,
                    'from_email' => $dto->fromEmail,
                    'match_reason' => $matchReason,
                ]);
            }
        }

        return [
            'mailboxes' => count($mailboxes),
            'scanned' => $scanned,
            'already_ingested' => $alreadyIngested,
            'matched' => $matched,
            'rescued' => $rescued,
            'skipped_non_matching' => $skippedNonMatching,
            'failed' => $failed,
            'dry_run' => $dryRun,
            'skipped_run' => false,
            'matches' => $matches,
        ];
    }

    private function resolveMatchReason(NormalizedInboundEmail $dto): ?string
    {
        if ($this->isExistingCustomerEmail($dto->fromEmail)) {
            return 'existing_customer';
        }

        if ($this->matchesRadiumOrderId($dto)) {
            return 'order_id';
        }

        return null;
    }

    private function isExistingCustomerEmail(string $fromEmail): bool
    {
        $normalized = strtolower(trim($fromEmail));

        if ($normalized === '') {
            return false;
        }

        return Order::query()
            ->whereRaw('LOWER(customer_email) = ?', [$normalized])
            ->exists();
    }

    /**
     * Spam-folder messages carry SPAM (etc.) labels; strip ignores so ingest matches normal inbox sync.
     */
    private function withoutInboundIgnoredLabels(NormalizedInboundEmail $dto): NormalizedInboundEmail
    {
        $ignored = array_map(
            static fn (mixed $label): string => strtoupper(trim((string) $label)),
            config('inbound_email.ignored_labels', []),
        );

        $labels = array_values(array_filter(
            $dto->labels,
            static fn (string $label): bool => ! in_array(strtoupper($label), $ignored, true),
        ));

        if ($labels === $dto->labels) {
            return $dto;
        }

        return new NormalizedInboundEmail(
            mailbox: $dto->mailbox,
            provider: $dto->provider,
            providerMessageId: $dto->providerMessageId,
            rfcMessageId: $dto->rfcMessageId,
            threadId: $dto->threadId,
            fromEmail: $dto->fromEmail,
            fromName: $dto->fromName,
            toEmails: $dto->toEmails,
            subject: $dto->subject,
            preview: $dto->preview,
            receivedAt: $dto->receivedAt,
            attachmentCount: $dto->attachmentCount,
            headers: $dto->headers,
            labels: $labels,
            rawPayload: $dto->rawPayload,
            channel: $dto->channel,
            bodyText: $dto->bodyText,
            bodyHtml: $dto->bodyHtml,
            attachments: $dto->attachments,
        );
    }

    private function matchesRadiumOrderId(NormalizedInboundEmail $dto): bool
    {
        $haystack = implode("\n", array_filter([
            $dto->subject ?? '',
            $dto->bodyText ?? '',
            $dto->preview ?? '',
        ], static fn (string $part): bool => $part !== ''));

        if ($haystack === '') {
            return false;
        }

        if (preg_match('/\b(?:RDS|RBP|RB)\d{3,}\b/i', $haystack) === 1) {
            return true;
        }

        return preg_match('/\bAW-\d{2}-\d{2}-\d{2}-\d{2,5}\b/i', $haystack) === 1;
    }

    /**
     * @return list<string>
     */
    private function syncMailboxes(): array
    {
        $configured = config('inbound_email.gmail.sync_mailboxes', []);

        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_map(
                static fn (mixed $mailbox): string => strtolower(trim((string) $mailbox)),
                $configured,
            )));
        }

        $fromMap = array_keys(config('inbound_email.mailboxes', []));

        return array_values(array_unique(array_map(
            static fn (mixed $mailbox): string => strtolower(trim((string) $mailbox)),
            $fromMap,
        )));
    }

    /**
     * @return array{
     *     mailboxes: int,
     *     scanned: int,
     *     already_ingested: int,
     *     matched: int,
     *     rescued: int,
     *     skipped_non_matching: int,
     *     failed: int,
     *     dry_run: bool,
     *     skipped_run: bool,
     *     matches: list<array{mailbox: string, gmail_message_id: string, from_email: string, subject: ?string, match_reason: string}>
     * }
     */
    private function emptyResult(bool $dryRun, bool $skippedRun = false): array
    {
        return [
            'mailboxes' => 0,
            'scanned' => 0,
            'already_ingested' => 0,
            'matched' => 0,
            'rescued' => 0,
            'skipped_non_matching' => 0,
            'failed' => 0,
            'dry_run' => $dryRun,
            'skipped_run' => $skippedRun,
            'matches' => [],
        ];
    }
}