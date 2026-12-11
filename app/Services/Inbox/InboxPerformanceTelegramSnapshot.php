<?php

namespace App\Services\Inbox;

/**
 * Pre-rendered compact inbox block for the daily 18:30 agent performance Telegram.
 */
final class InboxPerformanceTelegramSnapshot
{
    /**
     * @param  list<string>  $agentLines
     */
    public function __construct(
        public readonly string $headline,
        public readonly array $agentLines,
        public readonly ?string $pendingLine,
    ) {}
}