<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BudgetStatus;
use App\Enums\ResolutionStrategy;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\PendingBudgetAdjustment;
use App\Models\SalaryIncome;
use App\Models\ShockAbsorberLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShockCrossMonthSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_spread_immediately_reduces_a_future_month_that_is_already_allocated(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postSalary('2026-02', 100000);
        $this->postExpense('2026-01', 'Wants', 16000, '2026-01-22');

        $this->resolve('2026-01', ResolutionStrategy::SPREAD_NEXT_MONTHS, ['months' => 3]);

        $februaryWants = $this->budgetFor('2026-02', 'Wants');

        $this->assertSame(15000, $februaryWants->base_allocated_cents);
        $this->assertSame(14666, $februaryWants->adjusted_allocated_cents);
        $this->assertSame(BudgetStatus::BALANCED, $februaryWants->status);
        $this->assertTrue($this->adjustmentFor('2026-02')->is_applied);
        $this->assertFalse($this->adjustmentFor('2026-03')->is_applied);
        $this->assertFalse($this->adjustmentFor('2026-04')->is_applied);
    }

    public function test_rollover_immediately_reduces_the_next_month_when_it_is_already_allocated(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-12', 100000);
        $this->postSalary('2027-01', 100000);
        $this->postExpense('2026-12', 'Wants', 20000, '2026-12-12');

        $this->resolve('2026-12', ResolutionStrategy::ROLLOVER_DEFICIT);

        $this->assertSame(10000, $this->budgetFor('2027-01', 'Wants')->adjusted_allocated_cents);
        $this->assertTrue($this->adjustmentFor('2027-01')->is_applied);
    }

    public function test_undoing_a_spread_restores_the_future_month_ceiling(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postSalary('2026-02', 100000);
        $this->postExpense('2026-01', 'Wants', 16000, '2026-01-22');
        $this->resolve('2026-01', ResolutionStrategy::SPREAD_NEXT_MONTHS, ['months' => 3]);

        $this->delete(route('shock-absorber.destroy', ShockAbsorberLog::query()->firstOrFail()))
            ->assertSessionHas('success', 'Shock resolution undone.');

        $januaryWants = $this->budgetFor('2026-01', 'Wants');
        $februaryWants = $this->budgetFor('2026-02', 'Wants');

        $this->assertSame(15000, $januaryWants->adjusted_allocated_cents);
        $this->assertSame(BudgetStatus::DEFICIT, $januaryWants->status);
        $this->assertSame(15000, $februaryWants->adjusted_allocated_cents);
        $this->assertSame(BudgetStatus::BALANCED, $februaryWants->status);
        $this->assertSame(0, PendingBudgetAdjustment::query()->count());
    }

    public function test_undo_recomputes_status_instead_of_forcing_a_deficit(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postExpense('2026-01', 'Wants', 16000, '2026-01-22');
        $this->resolve('2026-01', ResolutionStrategy::MANUAL_ADJUST);

        $this->delete(route('expenses.destroy', Expense::query()->firstOrFail()))->assertSessionHas('success');
        $this->delete(route('shock-absorber.destroy', ShockAbsorberLog::query()->firstOrFail()))->assertSessionHas('success');

        $wants = $this->budgetFor('2026-01', 'Wants');

        $this->assertSame(15000, $wants->adjusted_allocated_cents);
        $this->assertSame(0, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $wants->status);
    }

    public function test_payback_larger_than_the_ceiling_is_recorded_instead_of_disappearing(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postSalary('2026-02', 100000);
        $this->postExpense('2026-01', 'Wants', 35000, '2026-01-22');

        $this->resolve('2026-01', ResolutionStrategy::ROLLOVER_DEFICIT);

        $februaryWants = $this->budgetFor('2026-02', 'Wants');

        $this->assertSame(-20000, $this->adjustmentFor('2026-02')->delta_cents);
        $this->assertSame(0, $februaryWants->adjusted_allocated_cents);
        $this->assertSame(5000, $februaryWants->unapplied_adjustment_cents);
    }

    public function test_deleting_a_month_restores_future_months_its_spread_had_reduced(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->postSalary('2026-02', 100000);
        $this->postExpense('2026-01', 'Wants', 16000, '2026-01-22');
        $this->resolve('2026-01', ResolutionStrategy::SPREAD_NEXT_MONTHS, ['months' => 3]);

        $january = SalaryIncome::query()->where('month_year', '2026-01')->firstOrFail();

        $this->delete(route('salary-incomes.destroy', $january))
            ->assertSessionHas('success', 'Ledger for 2026-01 was deleted.');

        $this->assertSame(15000, $this->budgetFor('2026-02', 'Wants')->adjusted_allocated_cents);
        $this->assertSame(0, PendingBudgetAdjustment::query()->count());
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function resolve(string $monthYear, ResolutionStrategy $strategy, array $parameters = []): void
    {
        $this->post(route('shock-absorber.resolve'), [
            'category_budget_id' => $this->budgetFor($monthYear, 'Wants')->id,
            'resolution_strategy' => $strategy->value,
            ...$parameters,
        ])->assertSessionHas('success', 'Deficit resolved.');
    }

    private function adjustmentFor(string $monthYear): PendingBudgetAdjustment
    {
        return PendingBudgetAdjustment::query()->where('target_month_year', $monthYear)->firstOrFail();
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

    private function postExpense(string $monthYear, string $categoryName, int $amountCents, string $expenseDate): void
    {
        $this->post(route('expenses.store'), [
            'category_budget_id' => $this->budgetFor($monthYear, $categoryName)->id,
            'amount_cents' => $amountCents,
            'description' => 'Test expense',
            'expense_date' => $expenseDate,
        ])->assertSessionHas('success', 'Expense logged.');
    }

    private function budgetFor(string $monthYear, string $categoryName): CategoryBudget
    {
        return CategoryBudget::query()
            ->whereHas('salaryIncome', fn ($query) => $query->where('month_year', $monthYear))
            ->where('category_name', $categoryName)
            ->firstOrFail();
    }
}
