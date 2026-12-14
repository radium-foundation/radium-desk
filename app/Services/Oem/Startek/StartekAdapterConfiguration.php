<?php

namespace App\Services\Oem\Startek;

final class StartekAdapterConfiguration
{
    public static function fromConfig(): self
    {
        return new self;
    }

    public function isEnabled(): bool
    {
        return (bool) config('startek.enabled', false);
    }

    public function isActivationEnabled(): bool
    {
        return $this->isEnabled()
            && filter_var(config('startek.activation_enabled', false), FILTER_VALIDATE_BOOL);
    }

    public function isRenewalEnabled(): bool
    {
        return $this->isEnabled()
            && config('startek.renewal_enabled') === true;
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== ''
            && $this->credentials()['username'] !== ''
            && $this->credentials()['password'] !== '';
    }

    public function baseUrl(): string
    {
        return rtrim((string) config('startek.base_url', ''), '/');
    }

    /**
     * @return array{username: string, password: string}
     */
    public function credentials(): array
    {
        return [
            'username' => trim((string) config('startek.username', '')),
            'password' => trim((string) config('startek.password', '')),
        ];
    }

    public function timeoutSeconds(): int
    {
        return (int) config('startek.timeout_seconds', 20);
    }

    public function walletCacheMinutes(): int
    {
        return max(1, (int) config('startek.wallet_cache_minutes', 15));
    }
}
