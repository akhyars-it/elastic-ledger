<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AllocationRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRecurringExpenseRequest extends FormRequest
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
            'category_name' => ['required', 'string', 'max:255', Rule::in(AllocationRule::activeCategoryNames())],
            'description' => ['required', 'string', 'max:255'],
            'amount_cents' => ['required', 'integer', 'min:1'],
            'day_of_month' => ['required', 'integer', 'min:1', 'max:28'],
            'month_year' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_name.in' => 'Choose a category from the active allocation rule.',
        ];
    }
}
