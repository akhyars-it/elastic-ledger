<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSalarySettingRequest extends FormRequest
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
            'default_net_amount_cents' => ['required', 'integer', 'min:1'],
            'payday_day' => ['required', 'integer', 'min:1', 'max:28'],
            'weekend_rule' => ['required', 'string', Rule::in(['SAT_BEFORE_SUN_AFTER'])],
            'default_notes' => ['nullable', 'string', 'max:500'],
            'apply_to_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ];
    }
}
