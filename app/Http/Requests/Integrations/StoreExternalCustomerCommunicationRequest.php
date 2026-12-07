<?php

namespace App\Http\Requests\Integrations;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationSource;
use App\Enums\ExternalCustomerCommunicationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExternalCustomerCommunicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach ([
            'idempotency_key',
            'source_site',
            'order_reference',
            'channel',
            'event_type',
            'subject_or_template',
            'recipient',
            'status',
        ] as $field) {
            if ($this->exists($field) && is_string($this->input($field))) {
                $merge[$field] = trim($this->input($field));
            }
        }

        foreach (['customer_phone', 'customer_email', 'failure_reason', 'preview'] as $field) {
            if (! $this->exists($field)) {
                continue;
            }

            $value = $this->input($field);
            $merge[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:191'],
            'source_site' => ['required', 'string', Rule::enum(ExternalCustomerCommunicationSource::class)],
            'order_reference' => ['required', 'string', 'max:80'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'customer_email' => ['nullable', 'string', 'email', 'max:191'],
            'channel' => ['required', 'string', Rule::enum(ExternalCustomerCommunicationChannel::class)],
            'event_type' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'subject_or_template' => ['required', 'string', 'max:255'],
            'recipient' => ['required', 'string', 'max:255'],
            'status' => ['required', 'string', Rule::enum(ExternalCustomerCommunicationStatus::class)],
            'failure_reason' => [
                'nullable',
                'string',
                'max:5000',
                Rule::requiredIf(fn (): bool => $this->input('status') === ExternalCustomerCommunicationStatus::Failed->value),
            ],
            'preview' => ['nullable', 'string', 'max:255'],
            'sent_at' => ['required', 'date'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
