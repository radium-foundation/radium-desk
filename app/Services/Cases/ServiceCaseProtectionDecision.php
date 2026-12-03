<?php

namespace App\Services\Cases;

final class ServiceCaseProtectionDecision
{
    /**
     * @param  list<string>  $blockers
     */
    public function __construct(
        public readonly bool $reliable,
        public readonly array $blockers = [],
        public readonly ?string $diagnostic = null,
    ) {}

    public function allowsClose(): bool
    {
        return $this->reliable && $this->blockers === [];
    }

    public static function clear(): self
    {
        return new self(reliable: true);
    }

    /**
     * @param  list<string>  $blockers
     */
    public static function blocked(array $blockers): self
    {
        return new self(reliable: true, blockers: array_values(array_unique($blockers)));
    }

    public static function unreliable(string $diagnostic): self
    {
        return new self(reliable: false, diagnostic: $diagnostic);
    }
}
