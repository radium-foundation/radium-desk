<?php

namespace App\Http\Requests\Finance;

use App\Models\FinanceCashAccount;
use App\Support\Finance\FinanceAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreFinanceExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return FinanceAccess::allowsPermission(
            $this->user(),
            RolePermissionSeeder::PERMISSION_FINANCE_EXPENSES_VIEW,
        );
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'account_type' => 'bank',
            'cash_account_id' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'expense_date' => ['required', 'date'],
            'expense_category_id' => [
                'required',
                'integer',
                Rule::exists('finance_expense_categories', 'id')->where('is_active', true),
            ],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99'],
            'payment_method_id' => [
                'required',
                'integer',
                Rule::exists('finance_payment_methods', 'id')->where('is_active', true),
            ],
            'account_type' => ['required', 'in:bank'],
            'cash_account_id' => ['nullable', 'prohibited'],
            'bank_account_id' => [
                'required',
                'integer',
                Rule::exists('finance_bank_accounts', 'id')->where('is_active', true),
            ],
            'description' => ['required', 'string', 'max:2000'],
            'receipt' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('cash_account_id')) {
                $mainDrawerId = FinanceCashAccount::query()
                    ->where('name', 'Main Cash Drawer')
                    ->value('id');
                if ($mainDrawerId !== null && (int) $this->input('cash_account_id') === (int) $mainDrawerId) {
                    $validator->errors()->add(
                        'cash_account_id',
                        'Physical cash expenses belong in Cash Book, not Finance Expenses.',
                    );
                }
            }
        });
    }
}
