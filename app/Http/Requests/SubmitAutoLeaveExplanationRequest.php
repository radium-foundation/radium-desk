<?php

namespace App\Http\Requests;

use App\Enums\AutoLeaveExplanationCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitAutoLeaveExplanationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'incident_id' => ['required', 'integer'],
            'explanation_category' => ['required', 'string', Rule::in(AutoLeaveExplanationCategory::values())],
            'explanation_text' => ['required', 'string', 'min:15', 'max:1000'],
            'informed_manager' => ['required', 'boolean'],
            'informed_manager_name' => ['nullable', 'string', 'max:120', 'required_if:informed_manager,1,true'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'explanation_text.min' => 'Please write a short explanation of at least 15 characters.',
            'informed_manager_name.required_if' => 'Enter the manager you informed.',
        ];
    }
}
