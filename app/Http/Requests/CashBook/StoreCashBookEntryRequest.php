<?php

namespace App\Http\Requests\CashBook;

use App\Enums\CashBookEntryType;
use App\Enums\CashBookExpenseCategory;
use App\Enums\CashBookIncomeSource;
use App\Services\CashBook\CashBookEntryService;
use App\Support\CashBook\CashBookAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreCashBookEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return CashBookAccess::allowsCreate($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(CashBookEntryType::class)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99'],
            'category' => ['required', 'string', 'max:64'],
            'person' => ['nullable', 'string', 'max:255'],
            'remark' => ['required', 'string', 'max:2000'],
            'entry_date' => ['required', 'date'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
            'confirmed' => ['sometimes', 'boolean'],
            'receipt_token' => ['nullable', 'string', 'max:100'],
            'receipt' => ['nullable', 'file', 'max:8192', 'mimes:pdf,jpg,jpeg,png,webp'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = $this->string('type')->toString();
            $category = $this->string('category')->toString();

            if ($type === CashBookEntryType::Income->value) {
                if (! in_array($category, CashBookIncomeSource::values(), true)) {
                    $validator->errors()->add('category', 'Select a valid income source.');
                }
            }

            if ($type === CashBookEntryType::Expense->value) {
                if (! in_array($category, CashBookExpenseCategory::values(), true)) {
                    $validator->errors()->add('category', 'Select a valid expense category.');
                }

                $amount = (float) $this->input('amount');
                /** @var CashBookEntryService $entries */
                $entries = app(CashBookEntryService::class);
                if ($entries->receiptRequiredForExpenseAmount($amount)
                    && ! $this->hasFile('receipt')
                    && ! $this->hasValidStagedReceiptToken()) {
                    $threshold = (int) config('finance.cash_book_receipt_required_threshold', 500);
                    $validator->errors()->add(
                        'receipt',
                        "A receipt photo or PDF is required for cash expenses of ₹{$threshold} or more.",
                    );
                }
            }

            if ($this->filled('entry_date')) {
                try {
                    CashBookAccess::assertEntryDateAllowed(
                        $this->user(),
                        $this->string('entry_date')->toString(),
                        $this->input('backdate_reason'),
                    );
                } catch (\Illuminate\Validation\ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        foreach ($messages as $message) {
                            $validator->errors()->add($field, $message);
                        }
                    }
                }
            }
        });
    }

    private function hasValidStagedReceiptToken(): bool
    {
        $token = $this->input('receipt_token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        $staged = $this->session()->get("cash_book.staged_receipt.{$token}");

        return is_array($staged)
            && isset($staged['path'], $staged['disk'])
            && is_string($staged['path'])
            && is_string($staged['disk']);
    }
}
