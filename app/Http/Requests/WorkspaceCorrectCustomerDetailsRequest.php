<?php

namespace App\Http\Requests;

use App\Services\CustomerCorrection\CustomerCorrectionEligibilityService;
use App\Services\StatutoryInvoice\BuyerGstin;
use Illuminate\Foundation\Http\FormRequest;

class WorkspaceCorrectCustomerDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $incident = $this->route('incident');

        if ($incident === null) {
            return false;
        }

        return app(CustomerCorrectionEligibilityService::class)->canShowAction($incident, $this->user());
    }

    protected function prepareForValidation(): void
    {
        if (! $this->exists('buyer_gstin') && ! $this->boolean('clear_buyer_gstin')) {
            return;
        }

        $cleared = $this->boolean('clear_buyer_gstin');

        $this->merge([
            'buyer_gstin' => $cleared
                ? null
                : BuyerGstin::normalize(is_string($this->input('buyer_gstin')) ? $this->input('buyer_gstin') : null),
            'clear_buyer_gstin' => $cleared,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'buyer_gstin' => ['nullable', 'string', 'max:32'],
            'clear_buyer_gstin' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'customer_name' => 'customer name',
            'customer_email' => 'customer email',
            'customer_phone' => 'customer phone',
            'buyer_gstin' => 'buyer GSTIN',
            'clear_buyer_gstin' => 'clear buyer GSTIN',
            'reason' => 'reason',
        ];
    }
}
