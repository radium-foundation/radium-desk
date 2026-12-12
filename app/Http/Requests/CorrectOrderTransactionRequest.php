<?php

namespace App\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class CorrectOrderTransactionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('transaction_id') && is_string($this->input('transaction_id'))) {
            $this->merge([
                'transaction_id' => trim($this->string('transaction_id')->toString()),
            ]);
        }
    }

    public function authorize(): bool
    {
        /** @var Order $order */
        $order = $this->route('order');

        return $this->user()?->can('correctTransaction', $order) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'transaction_id' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}