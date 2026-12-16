<?php

namespace App\Services\StatutoryInvoice\Whitebooks\Data;

/**
 * Browser-safe outcome for a zero-OTP WhiteBooks public GST lookup.
 * Messages are fixed staff copy. They never include credentials or exception text.
 */
final class PublicGstLookupResult
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public readonly bool $ok,
        public readonly string $code,
        public readonly string $message,
        public readonly ?array $data = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function success(string $message, array $data): self
    {
        return new self(true, 'ok', $message, $data);
    }

    public static function failure(string $code, string $message): self
    {
        return new self(false, $code, $message);
    }

    /**
     * @return array{ok: bool, code: string, message: string, data?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $payload = [
            'ok' => $this->ok,
            'code' => $this->code,
            'message' => $this->message,
        ];

        if ($this->data !== null) {
            $payload['data'] = $this->data;
        }

        return $payload;
    }
}
