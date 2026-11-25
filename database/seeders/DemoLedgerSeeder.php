<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CategoryBudget;
use App\Models\SalaryIncome;
use App\Services\ExpenseService;
use App\Services\SalaryAllocationService;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoLedgerSeeder extends Seeder
{
    /**
     * Seed two recorded months when the ledger has no salary yet.
     */
    public function run(): void
    {
        if (SalaryIncome::query()->exists()) {
            return;
        }

        $allocation = new SalaryAllocationService;
        $expenses = new ExpenseService;

        $september = $allocation->allocateMonthlySalary('2026-09', 500000, 'September salary');
        $expenses->logExpense($this->budget($september, 'Fixed Needs'), 180000, 'Rent & utilities', '2026-09-01');
        $expenses->logExpense($this->budget($september, 'Vehicle'), 25000, 'Fuel & tolls', '2026-09-12');
        $expenses->logExpense($this->budget($september, 'Wants'), 40000, 'Dining & groceries', '2026-09-18');

        $october = $allocation->allocateMonthlySalary('2026-10', 500000, 'October salary');
        $expenses->logExpense($this->budget($october, 'Fixed Needs'), 180000, 'Rent & utilities', '2026-10-01');
        $expenses->logExpense($this->budget($october, 'Wants'), 22000, 'Weekend outing', '2026-10-08');
        $expenses->logExpense($this->budget($october, 'Vehicle'), 120000, 'Tyre & Absorber Replacement', '2026-10-14');
    }

    private function budget(SalaryIncome $income, string $categoryName): CategoryBudget
    {
        $budget = $income->categoryBudgets->firstWhere('category_name', $categoryName);

        if (! $budget instanceof CategoryBudget) {
            throw new RuntimeException("Missing [{$categoryName}] budget for {$income->month_year}.");
        }

        return $budget;
    }
}
