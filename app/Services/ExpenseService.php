<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CategoryBudget;
use App\Models\DismissedRecurringExpense;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ExpenseService
{
    public function logExpense(
        CategoryBudget $categoryBudget,
        int $amountCents,
        string $description,
        string $expenseDate,
        ?int $recurringExpenseId = null,
    ): Expense {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Expense amount must be greater than zero.');
        }

        return DB::transaction(function () use ($categoryBudget, $amountCents, $description, $expenseDate, $recurringExpenseId): Expense {
            $lockedBudget = CategoryBudget::query()
                ->lockForUpdate()
                ->findOrFail($categoryBudget->getKey());

            $lockedBudget->actual_spent_cents += $amountCents;

            $isShock = $lockedBudget->actual_spent_cents > $lockedBudget->adjusted_allocated_cents;
            $lockedBudget->syncStatus();
            $lockedBudget->save();

            $categoryBudget->setRawAttributes($lockedBudget->getAttributes(), true);

            return Expense::query()->create([
                'category_budget_id' => $lockedBudget->getKey(),
                'recurring_expense_id' => $recurringExpenseId,
                'amount_cents' => $amountCents,
                'description' => $description,
                'expense_date' => $expenseDate,
                'is_shock' => $isShock,
            ]);
        });
    }

    /**
     * Delete an expense and reduce its budget's spending. Deleting an auto-logged recurring
     * expense also dismisses that template for the month, so recurring sync won't log it again.
     */
    public function deleteExpense(Expense $expense): void
    {
        DB::transaction(function () use ($expense): void {
            $categoryBudget = CategoryBudget::query()
                ->lockForUpdate()
                ->findOrFail($expense->category_budget_id);

            if ($expense->recurring_expense_id !== null) {
                DismissedRecurringExpense::query()->firstOrCreate([
                    'salary_income_id' => $categoryBudget->salary_income_id,
                    'recurring_expense_id' => $expense->recurring_expense_id,
                ]);
            }

            $expense->delete();

            $categoryBudget->actual_spent_cents = (int) max(0, $categoryBudget->actual_spent_cents - $expense->amount_cents);
            $categoryBudget->syncStatus();
            $categoryBudget->save();
        });
    }
}
