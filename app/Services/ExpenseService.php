<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CategoryBudget;
use App\Models\DismissedLoanPayment;
use App\Models\DismissedRecurringExpense;
use App\Models\Expense;
use App\Models\LoanExtraPayment;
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
        ?int $loanId = null,
        ?int $loanInstallmentNumber = null,
        bool $isLoanExtraPayment = false,
    ): Expense {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Expense amount must be greater than zero.');
        }

        return DB::transaction(function () use ($categoryBudget, $amountCents, $description, $expenseDate, $recurringExpenseId, $loanId, $loanInstallmentNumber, $isLoanExtraPayment): Expense {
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
                'loan_id' => $loanId,
                'loan_installment_number' => $loanInstallmentNumber,
                'is_loan_extra_payment' => $isLoanExtraPayment,
                'amount_cents' => $amountCents,
                'description' => $description,
                'expense_date' => $expenseDate,
                'is_shock' => $isShock,
            ]);
        });
    }

    /**
     * Delete an expense the user removed from a month.
     *
     * Deleting an auto-logged recurring expense or scheduled loan installment dismisses it for
     * that month, so sync won't log it again. Deleting a loan extra payment's expense deletes the
     * extra payment itself and restores the loan's longer schedule.
     */
    public function deleteExpense(Expense $expense): void
    {
        if ($expense->is_loan_extra_payment) {
            $extraPayment = LoanExtraPayment::query()->where('expense_id', $expense->id)->first();

            if ($extraPayment instanceof LoanExtraPayment) {
                app(LoanService::class)->deleteExtraPayment($extraPayment);

                return;
            }
        }

        DB::transaction(function () use ($expense): void {
            $salaryIncomeId = CategoryBudget::query()->whereKey($expense->category_budget_id)->value('salary_income_id');

            if ($expense->recurring_expense_id !== null) {
                DismissedRecurringExpense::query()->firstOrCreate([
                    'salary_income_id' => $salaryIncomeId,
                    'recurring_expense_id' => $expense->recurring_expense_id,
                ]);
            }

            if ($expense->loan_id !== null && ! $expense->is_loan_extra_payment) {
                DismissedLoanPayment::query()->firstOrCreate([
                    'salary_income_id' => $salaryIncomeId,
                    'loan_id' => $expense->loan_id,
                ]);
            }

            $this->removeExpense($expense);
        });
    }

    /**
     * Delete an expense and reduce its budget's spending, with no dismissal side effects.
     */
    public function removeExpense(Expense $expense): void
    {
        DB::transaction(function () use ($expense): void {
            $categoryBudget = CategoryBudget::query()
                ->lockForUpdate()
                ->findOrFail($expense->category_budget_id);

            $expense->delete();

            $categoryBudget->actual_spent_cents = (int) max(0, $categoryBudget->actual_spent_cents - $expense->amount_cents);
            $categoryBudget->syncStatus();
            $categoryBudget->save();
        });
    }

    /**
     * Recompute a budget's spending from its expenses and resync its status.
     */
    public function refreshBudgetSpend(CategoryBudget $budget): void
    {
        $budget->actual_spent_cents = (int) $budget->expenses()->sum('amount_cents');
        $budget->syncStatus();
        $budget->save();
    }
}
