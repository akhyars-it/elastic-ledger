<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BudgetStatus;
use App\Enums\ResolutionStrategy;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetStatusConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_absorb_source_with_no_spending_is_balanced_like_a_fresh_allocation(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postExpense('Wants', 16000, '2026-01-18');

        $this->post(route('shock-absorber.resolve'), [
            'category_budget_id' => $this->budget('Wants')->id,
            'resolution_strategy' => ResolutionStrategy::ABSORB_SAVINGS->value,
            'source_category' => 'Savings',
        ])->assertSessionHas('success', 'Deficit resolved.');

        $savings = $this->budget('Savings');

        $this->assertSame(19000, $savings->adjusted_allocated_cents);
        $this->assertSame(0, $savings->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $savings->status);
        $this->assertSame(BudgetStatus::BALANCED, $this->budget('Vehicle')->status);
    }

    public function test_reallocating_a_month_keeps_a_resolved_deficit_marked_resolved(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postExpense('Wants', 16000, '2026-01-18');

        $this->post(route('shock-absorber.resolve'), [
            'category_budget_id' => $this->budget('Wants')->id,
            'resolution_strategy' => ResolutionStrategy::MANUAL_ADJUST->value,
        ])->assertSessionHas('success');

        $this->postSalary('2026-01', 100000);

        $wants = $this->budget('Wants');

        $this->assertSame(16000, $wants->adjusted_allocated_cents);
        $this->assertSame(16000, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::RESOLVED_DEFICIT, $wants->status);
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

    private function postExpense(string $categoryName, int $amountCents, string $expenseDate): void
    {
        $this->post(route('expenses.store'), [
            'category_budget_id' => $this->budget($categoryName)->id,
            'amount_cents' => $amountCents,
            'description' => 'Test expense',
            'expense_date' => $expenseDate,
        ])->assertSessionHas('success', 'Expense logged.');
    }

    private function budget(string $categoryName): CategoryBudget
    {
        return CategoryBudget::query()->where('category_name', $categoryName)->firstOrFail();
    }
}
