<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\LoanCalculationMode;
use App\Models\AllocationRule;
use App\Services\LoanService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreLoanRequest extends FormRequest
{
    /**
     * Upper bound that keeps flat-rate interest (P × bps × n) inside 64-bit integer maths.
     */
    public const int MAX_PRINCIPAL_CENTS = 1_000_000_000;

    public const int MAX_INTEREST_RATE_BPS = 5000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $ratedModes = [LoanCalculationMode::FLAT_RATE->value, LoanCalculationMode::REDUCING_BALANCE->value];

        return [
            'name' => ['required', 'string', 'max:255'],
            'category_name' => ['required', 'string', 'max:255', Rule::in(AllocationRule::activeCategoryNames())],
            'principal_cents' => ['required', 'integer', 'min:1', 'max:'.self::MAX_PRINCIPAL_CENTS],
            'calculation_mode' => ['required', Rule::enum(LoanCalculationMode::class)],
            'interest_rate_bps' => [
                Rule::requiredIf(in_array($this->input('calculation_mode'), $ratedModes, true)),
                'nullable',
                'integer',
                'min:0',
                'max:'.self::MAX_INTEREST_RATE_BPS,
            ],
            'monthly_payment_cents' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PRINCIPAL_CENTS],
            'term_months' => ['required', 'integer', 'min:1', 'max:'.LoanService::MAX_TERM_MONTHS],
            'start_month_year' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'day_of_month' => ['required', 'integer', 'min:1', 'max:28'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'month_year' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || $this->input('calculation_mode') !== LoanCalculationMode::MONTHLY_AMOUNT->value) {
                    return;
                }

                $monthlyCents = $this->integer('monthly_payment_cents');

                if ($monthlyCents > 0 && $monthlyCents * $this->integer('term_months') < $this->integer('principal_cents')) {
                    $validator->errors()->add('monthly_payment_cents', 'Monthly payment × term is less than the principal.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_name.in' => 'Choose a category from the active allocation rule.',
            'interest_rate_bps.required' => 'Enter an interest rate for this calculation mode.',
        ];
    }
}
