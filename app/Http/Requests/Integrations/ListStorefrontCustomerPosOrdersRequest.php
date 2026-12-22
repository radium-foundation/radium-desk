<?php

namespace App\Http\Requests\Integrations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ListStorefrontCustomerPosOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'string', 'max:160'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $phone = $this->normalizedPhone();
            $email = $this->normalizedEmail();

            if ($phone === null && $email === null) {
                $validator->errors()->add('phone', 'A valid phone and/or email is required.');
                $validator->errors()->add('email', 'A valid phone and/or email is required.');

                return;
            }

            $rawPhone = $this->nullableTrim($this->input('phone'));
            if ($rawPhone !== null && $phone === null) {
                $validator->errors()->add('phone', 'The phone number is not a valid Indian mobile number.');
            }

            $rawEmail = $this->nullableTrim($this->input('email'));
            if ($rawEmail !== null && $email === null) {
                $validator->errors()->add('email', 'The email address is not valid.');
            }
        });
    }

    public function normalizedPhone(): ?string
    {
        $raw = $this->nullableTrim($this->input('phone'));
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) > 10) {
            if (str_starts_with($digits, '91') && strlen($digits) === 12) {
                $digits = substr($digits, 2);
            } else {
                $digits = substr($digits, -10);
            }
        }

        if (strlen($digits) !== 10 || ! ctype_digit($digits)) {
            return null;
        }

        return $digits;
    }

    public function normalizedEmail(): ?string
    {
        $email = $this->nullableTrim($this->input('email'));
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }

        return strtolower($email);
    }

    private function nullableTrim(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
