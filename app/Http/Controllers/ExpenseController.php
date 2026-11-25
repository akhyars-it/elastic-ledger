<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreExpenseRequest;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Services\ExpenseService;
use Illuminate\Http\RedirectResponse;

class ExpenseController extends Controller
{
    public function store(StoreExpenseRequest $request, ExpenseService $service): RedirectResponse
    {
        $validated = $request->validated();
        $categoryBudget = CategoryBudget::query()->findOrFail($validated['category_budget_id']);

        $service->logExpense(
            $categoryBudget,
            (int) $validated['amount_cents'],
            (string) $validated['description'],
            (string) $validated['expense_date'],
        );

        return back()->with('success', 'Expense logged.');
    }

    public function destroy(Expense $expense, ExpenseService $service): RedirectResponse
    {
        $wasRecurring = $expense->recurring_expense_id !== null;

        $service->deleteExpense($expense);

        return back()->with('success', $wasRecurring
            ? 'Expense deleted. This recurring commitment will not be logged again for this month.'
            : 'Expense deleted.');
    }
}
