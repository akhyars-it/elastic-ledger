<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SwitchAllocationRuleRequest extends FormRequest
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
            'allocation_rule_id' => ['required', 'integer', 'exists:allocation_rules,id'],
            'month_year' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ];
    }
}
