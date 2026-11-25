<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CategoryBudget;
use App\Models\DismissedRecurringExpense;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\SalaryIncome;
use Illuminate\Support\Facades\DB;

class RecurringExpenseService
{
    public function __construct(private ExpenseService $expenseService = new ExpenseService) {}

    /**
     * Log every active recurring template into the month once. Templates already logged, or
     * dismissed for this month by deleting their expense, are skipped.
     */
    public function syncForSalaryIncome(SalaryIncome $salaryIncome): int
    {
        return DB::transaction(function () use ($salaryIncome): int {
            $createdCount = 0;
            $budgets = $salaryIncome->categoryBudgets()->get()->keyBy('category_name');

            $dismissedTemplateIds = DismissedRecurringExpense::query()
                ->where('salary_income_id', $salaryIncome->id)
                ->pluck('recurring_expense_id')
                ->all();

            $recurringExpenses = RecurringExpense::query()
                ->where('is_active', true)
                ->whereNotIn('id', $dismissedTemplateIds)
                ->orderBy('id')
                ->get();

            foreach ($recurringExpenses as $recurringExpense) {
                $categoryBudget = $budgets->get($recurringExpense->category_name);

                if (! $categoryBudget instanceof CategoryBudget) {
                    continue;
                }

                $alreadyLogged = Expense::query()
                    ->where('recurring_expense_id', $recurringExpense->id)
                    ->whereHas('categoryBudget', fn ($query) => $query->where('salary_income_id', $salaryIncome->id))
                    ->exists();

                if ($alreadyLogged) {
                    continue;
                }

                $billingDay = min(28, max(1, $recurringExpense->day_of_month));
                $expenseDate = sprintf('%s-%02d', $salaryIncome->month_year, $billingDay);

                $this->expenseService->logExpense(
                    $categoryBudget,
                    $recurringExpense->amount_cents,
                    $recurringExpense->description,
                    $expenseDate,
                    $recurringExpense->id,
                );

                $createdCount++;
            }

            return $createdCount;
        });
    }
}
