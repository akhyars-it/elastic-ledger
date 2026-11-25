<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\CategoryBudget;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreExpenseRequest extends FormRequest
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
            'amount_cents' => ['required', 'integer', 'min:1'],
            'description' => ['required', 'string', 'max:255'],
            'expense_date' => ['required', 'date_format:Y-m-d', $this->withinLedgerMonth(...)],
        ];
    }

    /**
     * The expense date must fall inside the month of the ledger that owns the chosen budget.
     */
    private function withinLedgerMonth(string $attribute, mixed $value, Closure $fail): void
    {
        $monthYear = CategoryBudget::query()
            ->whereKey($this->integer('category_budget_id'))
            ->with('salaryIncome:id,month_year')
            ->first()
            ?->salaryIncome
            ?->month_year;

        if (is_string($monthYear) && is_string($value) && ! str_starts_with($value, $monthYear.'-')) {
            $fail("The expense date must fall within the {$monthYear} ledger.");
        }
    }
}
