<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Loan;
use App\Models\PendingBudgetAdjustment;
use App\Models\RecurringExpense;
use App\Models\SalaryIncome;
use App\Models\SalarySetting;
use App\Services\LoanService;
use App\Services\SalaryAllocationService;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Send the root URL to the dashboard, keeping any month or tab query.
     */
    public function home(Request $request): RedirectResponse
    {
        return redirect()->route('dashboard', $request->query());
    }

    public function index(Request $request, SalaryAllocationService $salaryAllocationService, LoanService $loanService): Response
    {
        $month = $request->query('month', now()->format('Y-m'));
        $selectedMonth = is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? $month
            : now()->format('Y-m');
        $salarySetting = SalarySetting::query()->first();

        $currentSalary = SalaryIncome::query()
            ->with([
                'categoryBudgets.expenses' => fn (Relation $expenses) => $expenses->latest('expense_date'),
                'categoryBudgets.shockAbsorberLogs.pendingBudgetAdjustments',
                'additionalIncomes' => fn (Relation $additionalIncomes) => $additionalIncomes->orderBy('received_date')->orderBy('id'),
            ])
            ->where('month_year', $selectedMonth)
            ->first();

        $currentSalary?->categoryBudgets->each(function (CategoryBudget $budget): void {
            $budget->setAttribute('unabsorbed_deficit_cents', $budget->unabsorbedDeficitCents());
            $budget->syncOriginalAttribute('unabsorbed_deficit_cents');
        });

        $historicalSalaries = SalaryIncome::query()
            ->with('categoryBudgets')
            ->orderByDesc('month_year')
            ->limit(12)
            ->get()
            ->sortBy('month_year')
            ->values();

        $loans = Loan::query()->with('extraPayments')->orderBy('id')->get();
        $activeCategoryNames = AllocationRule::activeCategoryNames();
        $monthCategoryNames = $currentSalary?->categoryBudgets->pluck('category_name')->all();

        return Inertia::render('Dashboard', [
            'loans' => $loans->map(fn (Loan $loan): array => $loanService->presentForMonth($loan, $selectedMonth))->values(),
            'unmatchedLoanWarnings' => $this->unmatchedLoanWarnings($loans, $activeCategoryNames, $monthCategoryNames),
            'selectedMonth' => $selectedMonth,
            'currentSalary' => $currentSalary,
            'allocationRules' => AllocationRule::query()->orderBy('id')->get(),
            'historicalSalaries' => $historicalSalaries,
            'pendingAdjustments' => PendingBudgetAdjustment::query()
                ->where('is_applied', false)
                ->orderBy('target_month_year')
                ->get(),
            'recurringExpenses' => RecurringExpense::query()
                ->orderBy('category_name')
                ->orderBy('day_of_month')
                ->orderBy('id')
                ->get(),
            'salarySetting' => $salarySetting,
            'computedPaydayDate' => $salaryAllocationService->calculatePaydayDate(
                $selectedMonth,
                $salarySetting?->payday_day ?? 26,
                $salarySetting?->weekend_rule ?? 'SAT_BEFORE_SUN_AFTER',
            ),
        ]);
    }

    /**
     * Active loans whose category is missing from the active rule or from this month's budgets,
     * so their installments cannot be logged.
     *
     * @param  Collection<int, Loan>  $loans
     * @param  list<string>  $activeCategoryNames
     * @param  list<string>|null  $monthCategoryNames
     * @return list<string>
     */
    private function unmatchedLoanWarnings(Collection $loans, array $activeCategoryNames, ?array $monthCategoryNames): array
    {
        return $loans
            ->filter(fn (Loan $loan): bool => $loan->is_active
                && (! in_array($loan->category_name, $activeCategoryNames, true)
                    || ($monthCategoryNames !== null && ! in_array($loan->category_name, $monthCategoryNames, true))))
            ->map(fn (Loan $loan): string => "{$loan->name} deducts from [{$loan->category_name}], which this month's ledger does not have. Edit the loan to pick an active category.")
            ->values()
            ->all();
    }
}
