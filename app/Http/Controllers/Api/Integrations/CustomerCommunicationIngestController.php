<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\StoreExternalCustomerCommunicationRequest;
use App\Services\Integrations\ExternalCustomerCommunicationIngestor;
use Illuminate\Http\JsonResponse;

class CustomerCommunicationIngestController extends Controller
{
    public function store(
        StoreExternalCustomerCommunicationRequest $request,
        ExternalCustomerCommunicationIngestor $ingestor,
    ): JsonResponse {
        [$record, $created] = $ingestor->ingest($request->validated());

        return response()->json([
            'data' => [
                'id' => $record->id,
                'idempotency_key' => $record->idempotency_key,
                'source_site' => $record->source_site->value,
                'order_reference' => $record->order_reference,
                'channel' => $record->channel->value,
                'event_type' => $record->event_type,
                'subject_or_template' => $record->subject_or_template,
                'recipient' => $record->recipient,
                'status' => $record->status->value,
                'failure_reason' => $record->failure_reason,
                'sent_at' => $record->sent_at?->toIso8601String(),
            ],
            'idempotent' => ! $created,
        ], $created ? 201 : 200);
    }
}
