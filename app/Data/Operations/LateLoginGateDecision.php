<?php

namespace App\Data\Operations;

final readonly class LateLoginGateDecision
{
    private function __construct(
        public bool $blocked,
        public ?string $loginMessage,
        public ?string $warningMessage,
    ) {}

    public static function allow(): self
    {
        return new self(false, null, null);
    }

    public static function blocked(string $loginMessage): self
    {
        return new self(true, $loginMessage, null);
    }

    public static function warning(string $warningMessage): self
    {
        return new self(false, null, $warningMessage);
    }
}
