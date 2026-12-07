<?php

namespace App\Http\Requests;

use App\Support\Workforce\AutoLeaveOverrideAccess;
use Illuminate\Foundation\Http\FormRequest;

class MarkAutoLeavePresentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return AutoLeaveOverrideAccess::allows($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ];
    }
}
