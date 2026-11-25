<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ResolutionStrategy;
use App\Services\ShockAbsorberService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveDeficitRequest extends FormRequest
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
            'category_budget_id' => ['required', 'integer', 'exists:category_budgets,id'],
            'resolution_strategy' => ['required', Rule::enum(ResolutionStrategy::class)],
            'months' => [
                'nullable',
                'integer',
                'min:'.ShockAbsorberService::MIN_SPREAD_MONTHS,
                'max:'.ShockAbsorberService::MAX_SPREAD_MONTHS,
            ],
            'source_category' => [
                Rule::requiredIf($this->input('resolution_strategy') === ResolutionStrategy::ABSORB_SAVINGS->value),
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }
}
