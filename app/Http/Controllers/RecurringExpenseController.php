<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreRecurringExpenseRequest;
use App\Http\Requests\SyncRecurringExpensesRequest;
use App\Http\Requests\UpdateRecurringExpenseRequest;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\SalaryIncome;
use App\Services\RecurringExpenseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class RecurringExpenseController extends Controller
{
    public function store(StoreRecurringExpenseRequest $request, RecurringExpenseService $recurringExpenseService): RedirectResponse
    {
        $validated = $request->validated();
        $monthYear = $validated['month_year'] ?? null;
        $monthYear = is_string($monthYear) && $monthYear !== '' ? $monthYear : null;

        RecurringExpense::query()->create([
            'category_name' => (string) $validated['category_name'],
            'description' => (string) $validated['description'],
            'amount_cents' => (int) $validated['amount_cents'],
            'day_of_month' => (int) $validated['day_of_month'],
            'is_active' => true,
        ]);

        $syncedCount = 0;

        if ($monthYear !== null) {
            $salaryIncome = SalaryIncome::query()->where('month_year', $monthYear)->first();

            if ($salaryIncome instanceof SalaryIncome) {
                $syncedCount = $recurringExpenseService->syncForSalaryIncome($salaryIncome);
            }
        }

        $message = $syncedCount > 0
            ? 'Recurring commitment added. Synced '.$syncedCount.' item(s) to '.$monthYear.'.'
            : 'Recurring commitment added.';

        return back()->with('success', $message);
    }

    public function update(UpdateRecurringExpenseRequest $request, RecurringExpense $recurringExpense): RedirectResponse
    {
        $validated = $request->validated();
        $monthYear = $validated['month_year'] ?? null;
        $monthYear = is_string($monthYear) && $monthYear !== '' ? $monthYear : null;

        DB::transaction(function () use ($validated, $monthYear, $recurringExpense): void {
            $recurringExpense->update([
                'category_name' => (string) $validated['category_name'],
                'description' => (string) $validated['description'],
                'amount_cents' => (int) $validated['amount_cents'],
                'day_of_month' => (int) $validated['day_of_month'],
            ]);

            if ($monthYear === null) {
                return;
            }

            $salaryIncome = SalaryIncome::query()->where('month_year', $monthYear)->first();

            if (! $salaryIncome instanceof SalaryIncome) {
                return;
            }

            $expense = Expense::query()
                ->where('recurring_expense_id', $recurringExpense->id)
                ->whereHas('categoryBudget', fn ($query) => $query->where('salary_income_id', $salaryIncome->id))
                ->lockForUpdate()
                ->first();

            if (! $expense instanceof Expense) {
                return;
            }

            $oldBudget = CategoryBudget::query()->lockForUpdate()->findOrFail($expense->category_budget_id);
            $newBudget = CategoryBudget::query()
                ->where('salary_income_id', $salaryIncome->id)
                ->where('category_name', $recurringExpense->category_name)
                ->lockForUpdate()
                ->first();

            if (! $newBudget instanceof CategoryBudget) {
                return;
            }

            $billingDay = min(28, max(1, $recurringExpense->day_of_month));
            $expense->category_budget_id = $newBudget->id;
            $expense->amount_cents = $recurringExpense->amount_cents;
            $expense->description = $recurringExpense->description;
            $expense->expense_date = sprintf('%s-%02d', $monthYear, $billingDay);
            $expense->save();

            $this->refreshBudgetSpend($oldBudget);
            $targetBudget = $oldBudget;

            if ($oldBudget->isNot($newBudget)) {
                $this->refreshBudgetSpend($newBudget);
                $targetBudget = $newBudget;
            }

            $expense->is_shock = $targetBudget->actual_spent_cents > $targetBudget->adjusted_allocated_cents;
            $expense->save();
        });

        return back()->with('success', 'Recurring commitment updated.');
    }

    public function toggle(RecurringExpense $recurringExpense): RedirectResponse
    {
        $recurringExpense->update([
            'is_active' => ! $recurringExpense->is_active,
        ]);

        $message = $recurringExpense->is_active
            ? 'Recurring commitment resumed.'
            : 'Recurring commitment paused.';

        return back()->with('success', $message);
    }

    public function destroy(RecurringExpense $recurringExpense): RedirectResponse
    {
        $recurringExpense->delete();

        return back()->with('success', 'Recurring commitment deleted.');
    }

    public function sync(SyncRecurringExpensesRequest $request, RecurringExpenseService $recurringExpenseService): RedirectResponse
    {
        $monthYear = (string) $request->validated('month_year');
        $salaryIncome = SalaryIncome::query()->where('month_year', $monthYear)->first();

        if (! $salaryIncome instanceof SalaryIncome) {
            return back()->with('error', 'Allocate '.$monthYear.' before syncing recurring commitments.');
        }

        $syncedCount = $recurringExpenseService->syncForSalaryIncome($salaryIncome);

        return back()->with('success', 'Synced '.$syncedCount.' recurring item(s) to '.$monthYear.'.');
    }

    private function refreshBudgetSpend(CategoryBudget $budget): void
    {
        $spent = (int) $budget->expenses()->sum('amount_cents');
        $budget->actual_spent_cents = $spent;
        $budget->syncStatus();
        $budget->save();
    }
}
