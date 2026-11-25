<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AllocationRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLoanExtraPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount_cents' => ['required', 'integer', 'min:1', 'max:'.StoreLoanRequest::MAX_PRINCIPAL_CENTS],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'deduct_from_budget' => ['required', 'boolean'],
            'category_name' => [
                Rule::requiredIf($this->boolean('deduct_from_budget')),
                'nullable',
                'string',
                Rule::in(AllocationRule::activeCategoryNames()),
            ],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_name.in' => 'Choose a category from the active allocation rule.',
            'category_name.required' => 'Choose which budget category pays for this extra payment.',
        ];
    }
}
