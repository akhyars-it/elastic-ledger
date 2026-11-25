<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\SalaryIncome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecurringExpenseDismissalTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleted_recurring_expense_stays_deleted_after_the_month_is_reallocated_and_synced(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postRentTemplate('2026-01');

        $expense = Expense::query()->firstOrFail();

        $this->delete(route('expenses.destroy', $expense))
            ->assertSessionHas('success', 'Expense deleted. This recurring commitment will not be logged again for this month.');

        $january = SalaryIncome::query()->where('month_year', '2026-01')->firstOrFail();

        $this->assertDatabaseHas('dismissed_recurring_expenses', [
            'salary_income_id' => $january->id,
            'recurring_expense_id' => $expense->recurring_expense_id,
        ]);

        $this->postSalary('2026-01', 100000);

        $this->post(route('recurring-expenses.sync'), ['month_year' => '2026-01'])
            ->assertSessionHas('success', 'Synced 0 recurring item(s) to 2026-01.');

        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(0, $this->budgetFor('2026-01', 'Fixed Needs')->actual_spent_cents);
    }

    public function test_dismissing_a_recurring_expense_in_one_month_still_logs_it_in_the_next(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postRentTemplate('2026-01');

        $this->delete(route('expenses.destroy', Expense::query()->firstOrFail()))->assertSessionHas('success');

        $this->postSalary('2026-02', 100000);

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame(20000, $this->budgetFor('2026-02', 'Fixed Needs')->actual_spent_cents);
        $this->assertSame(0, $this->budgetFor('2026-01', 'Fixed Needs')->actual_spent_cents);
    }

    private function postRentTemplate(string $monthYear): void
    {
        $this->post(route('recurring-expenses.store'), [
            'category_name' => 'Fixed Needs',
            'description' => 'Room Rent',
            'amount_cents' => 20000,
            'day_of_month' => 5,
            'month_year' => $monthYear,
        ])->assertSessionHas('success', 'Recurring commitment added. Synced 1 item(s) to '.$monthYear.'.');
    }

    private function activateBalancedRule(): void
    {
        AllocationRule::query()->create([
            'name' => 'Balanced 50/20/15/15',
            'is_active' => true,
            'rules_json' => [
                ['category_name' => 'Fixed Needs', 'percentage' => 50, 'priority' => 1],
                ['category_name' => 'Savings', 'percentage' => 20, 'priority' => 2],
                ['category_name' => 'Vehicle', 'percentage' => 15, 'priority' => 3],
                ['category_name' => 'Wants', 'percentage' => 15, 'priority' => 4],
            ],
        ]);
    }

    private function postSalary(string $monthYear, int $netAmountCents): void
    {
        $this->post(route('salary-incomes.store'), [
            'month_year' => $monthYear,
            'net_amount_cents' => $netAmountCents,
        ])->assertRedirect(route('dashboard', ['month' => $monthYear]));
    }

    private function budgetFor(string $monthYear, string $categoryName): CategoryBudget
    {
        return CategoryBudget::query()
            ->whereHas('salaryIncome', fn ($query) => $query->where('month_year', $monthYear))
            ->where('category_name', $categoryName)
            ->firstOrFail();
    }
}
