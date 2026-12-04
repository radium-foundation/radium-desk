<?php

namespace App\Data;

readonly class CashfreeSilentWebhookAutoHealResult
{
    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public bool $dryRun,
        public bool $disabled,
        public bool $lockHeld,
        public int $examined,
        public int $wouldHeal,
        public int $healed,
        public int $skipped,
        public int $blocked,
        public int $failed,
        public array $lines = [],
    ) {}

    public static function disabled(): self
    {
        return new self(
            dryRun: false,
            disabled: true,
            lockHeld: false,
            examined: 0,
            wouldHeal: 0,
            healed: 0,
            skipped: 0,
            blocked: 0,
            failed: 0,
            lines: ['Cashfree silent webhook auto-heal is disabled.'],
        );
    }

    public static function lockHeld(): self
    {
        return new self(
            dryRun: false,
            disabled: false,
            lockHeld: true,
            examined: 0,
            wouldHeal: 0,
            healed: 0,
            skipped: 0,
            blocked: 0,
            failed: 0,
            lines: ['Another cashfree:auto-heal-missing-webhooks run holds the lock. Nothing was changed.'],
        );
    }
}
