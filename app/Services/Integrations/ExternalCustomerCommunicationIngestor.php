<?php

namespace App\Services\Integrations;

use App\Models\ExternalCustomerCommunication;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class ExternalCustomerCommunicationIngestor
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: ExternalCustomerCommunication, 1: bool} Record and whether it was newly created.
     */
    public function ingest(array $payload): array
    {
        $attributes = [
            'idempotency_key' => $payload['idempotency_key'],
            'source_site' => $payload['source_site'],
            'order_reference' => $payload['order_reference'],
            'customer_phone' => $payload['customer_phone'] ?? null,
            'customer_email' => $payload['customer_email'] ?? null,
            'channel' => $payload['channel'],
            'event_type' => $payload['event_type'],
            'subject_or_template' => $payload['subject_or_template'],
            'recipient' => $payload['recipient'],
            'status' => $payload['status'],
            'failure_reason' => $payload['failure_reason'] ?? null,
            'preview' => $payload['preview'] ?? null,
            'sent_at' => $payload['sent_at'],
            'metadata' => $payload['metadata'] ?? null,
        ];

        return DB::transaction(function () use ($attributes): array {
            $existing = ExternalCustomerCommunication::query()
                ->where('idempotency_key', $attributes['idempotency_key'])
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return [$existing, false];
            }

            try {
                $created = ExternalCustomerCommunication::query()->create($attributes);

                return [$created, true];
            } catch (UniqueConstraintViolationException) {
                $existing = ExternalCustomerCommunication::query()
                    ->where('idempotency_key', $attributes['idempotency_key'])
                    ->firstOrFail();

                return [$existing, false];
            }
        });
    }
}
