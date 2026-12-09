<?php

namespace App\Http\Requests;

use App\Services\Operations\LateLoginGateService;
use Illuminate\Foundation\Http\FormRequest;

class UnblockLateLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(LateLoginGateService::class)->canUnblock($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'unblock_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
