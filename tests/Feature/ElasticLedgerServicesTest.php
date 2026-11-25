<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BudgetStatus;
use App\Enums\ResolutionStrategy;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\PendingBudgetAdjustment;
use App\Models\SalaryIncome;
use App\Models\ShockAbsorberLog;
use App\Services\ExpenseService;
use App\Services\SalaryAllocationService;
use App\Services\ShockAbsorberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ElasticLedgerServicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_odd_salary_puts_remainder_cents_on_the_priority_one_category(): void
    {
        $this->activateBalancedRule();

        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 500003, 'January salary');

        $this->assertInstanceOf(SalaryIncome::class, $income);
        $this->assertTrue($income->relationLoaded('categoryBudgets'));
        $this->assertSame('2026-01', $income->month_year);
        $this->assertSame(500003, $income->net_amount_cents);
        $this->assertSame('January salary', $income->notes);
        $this->assertCount(4, $income->categoryBudgets);
        $this->assertSame(500003, (int) $income->categoryBudgets->sum('base_allocated_cents'));

        $fixedNeeds = $this->budget($income, 'Fixed Needs');
        $savings = $this->budget($income, 'Savings');
        $vehicle = $this->budget($income, 'Vehicle');
        $wants = $this->budget($income, 'Wants');

        $this->assertSame(250003, $fixedNeeds->base_allocated_cents);
        $this->assertSame(250003, $fixedNeeds->adjusted_allocated_cents);
        $this->assertSame(100000, $savings->base_allocated_cents);
        $this->assertSame(75000, $vehicle->base_allocated_cents);
        $this->assertSame(75000, $wants->base_allocated_cents);

        foreach ([$fixedNeeds, $savings, $vehicle, $wants] as $budget) {
            $this->assertSame(0, $budget->actual_spent_cents);
            $this->assertSame($budget->base_allocated_cents, $budget->adjusted_allocated_cents);
            $this->assertSame(BudgetStatus::BALANCED, $budget->status);
        }
    }

    public function test_expense_over_adjusted_allocation_is_flagged_as_shock_and_deficit(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 100000);
        $wants = $this->budget($income, 'Wants');

        $expense = (new ExpenseService)->logExpense($wants, 15001, 'Unexpected repair', '2026-01-18');

        $this->assertTrue($expense->is_shock);
        $this->assertSame(15001, $expense->amount_cents);
        $this->assertSame('Unexpected repair', $expense->description);
        $this->assertSame('2026-01-18', $expense->expense_date->toDateString());
        $this->assertSame(15001, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::DEFICIT, $wants->status);
        $this->assertSame(15000, $wants->adjusted_allocated_cents);
        $this->assertSame(1, $wants->unabsorbedDeficitCents());
        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'category_budget_id' => $wants->id,
            'amount_cents' => 15001,
            'is_shock' => true,
        ]);
    }

    public function test_absorb_savings_moves_ceiling_to_the_deficit_category(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 100000);
        $wants = $this->budget($income, 'Wants');
        $savings = $this->budget($income, 'Savings');

        (new ExpenseService)->logExpense($wants, 20000, 'Overspend', '2026-01-20');

        $log = (new ShockAbsorberService)->resolveDeficit($wants, ResolutionStrategy::ABSORB_SAVINGS, [
            'source_category' => 'Savings',
        ]);

        $this->assertSame(ResolutionStrategy::ABSORB_SAVINGS, $log->resolution_strategy);
        $this->assertSame(5000, $log->deficit_cents);
        $this->assertSame('Savings', $log->parameters_json['source_category'] ?? null);
        $this->assertSame(15000, $wants->base_allocated_cents);
        $this->assertSame(20000, $wants->adjusted_allocated_cents);
        $this->assertSame(20000, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::RESOLVED_DEFICIT, $wants->status);
        $this->assertSame(0, $wants->unabsorbedDeficitCents());
        $this->assertSame(20000, $savings->base_allocated_cents);
        $savings->refresh();
        $this->assertSame(15000, $savings->adjusted_allocated_cents);
        $this->assertSame(0, $savings->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $savings->status);
    }

    public function test_three_month_spread_deducts_the_next_salary_and_marks_that_delta_applied(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 100000);
        $wants = $this->budget($income, 'Wants');

        (new ExpenseService)->logExpense($wants, 16000, 'Cluster of bills', '2026-01-22');

        $log = (new ShockAbsorberService)->resolveDeficit($wants, ResolutionStrategy::SPREAD_NEXT_MONTHS, [
            'months' => 3,
        ]);

        $this->assertSame(ResolutionStrategy::SPREAD_NEXT_MONTHS, $log->resolution_strategy);
        $this->assertSame(1000, $log->deficit_cents);
        $this->assertSame(15000, $wants->base_allocated_cents);
        $this->assertSame(16000, $wants->adjusted_allocated_cents);
        $this->assertSame(BudgetStatus::RESOLVED_DEFICIT, $wants->status);
        $this->assertSame(1, SalaryIncome::query()->count());
        $this->assertDatabaseMissing('salary_incomes', ['month_year' => '2026-02']);

        $pending = $log->pendingBudgetAdjustments()->orderBy('target_month_year')->get();

        $this->assertCount(3, $pending);
        $this->assertSame(['2026-02', '2026-03', '2026-04'], $pending->pluck('target_month_year')->all());
        $this->assertSame([-334, -333, -333], $pending->pluck('delta_cents')->all());
        $this->assertSame(['Wants', 'Wants', 'Wants'], $pending->pluck('category_name')->all());
        $this->assertTrue($pending->every(fn (PendingBudgetAdjustment $adjustment): bool => $adjustment->is_applied === false));

        $february = (new SalaryAllocationService)->allocateMonthlySalary('2026-02', 100000);
        $februaryWants = $this->budget($february, 'Wants');

        $this->assertSame(15000, $februaryWants->base_allocated_cents);
        $this->assertSame(14666, $februaryWants->adjusted_allocated_cents);
        $this->assertSame(0, $februaryWants->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $februaryWants->status);
        $this->assertSame(15000, $this->budget($february, 'Vehicle')->adjusted_allocated_cents);
        $this->assertSame(20000, $this->budget($february, 'Savings')->adjusted_allocated_cents);
        $this->assertSame(50000, $this->budget($february, 'Fixed Needs')->adjusted_allocated_cents);

        $applied = PendingBudgetAdjustment::query()->where('target_month_year', '2026-02')->firstOrFail();
        $march = PendingBudgetAdjustment::query()->where('target_month_year', '2026-03')->firstOrFail();
        $april = PendingBudgetAdjustment::query()->where('target_month_year', '2026-04')->firstOrFail();

        $this->assertTrue($applied->is_applied);
        $this->assertSame(-334, $applied->delta_cents);
        $this->assertFalse($march->is_applied);
        $this->assertFalse($april->is_applied);
        $this->assertDatabaseMissing('salary_incomes', ['month_year' => '2026-03']);
        $this->assertDatabaseMissing('salary_incomes', ['month_year' => '2026-04']);
    }

    public function test_rollover_writes_the_full_deficit_to_the_immediate_next_month(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-12', 100000);
        $wants = $this->budget($income, 'Wants');

        (new ExpenseService)->logExpense($wants, 20000, 'December overspend', '2026-12-12');

        $log = (new ShockAbsorberService)->resolveDeficit($wants, ResolutionStrategy::ROLLOVER_DEFICIT);

        $this->assertSame(5000, $log->deficit_cents);
        $this->assertSame(BudgetStatus::RESOLVED_DEFICIT, $wants->status);
        $this->assertSame(20000, $wants->adjusted_allocated_cents);
        $this->assertSame(1, $log->pendingBudgetAdjustments()->count());

        $adjustment = $log->pendingBudgetAdjustments()->firstOrFail();

        $this->assertSame('2027-01', $adjustment->target_month_year);
        $this->assertSame('Wants', $adjustment->category_name);
        $this->assertSame(-5000, $adjustment->delta_cents);
        $this->assertFalse($adjustment->is_applied);
        $this->assertDatabaseMissing('salary_incomes', ['month_year' => '2027-01']);
    }

    public function test_manual_adjust_resolves_the_deficit_without_borrowing(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 100000);
        $wants = $this->budget($income, 'Wants');

        (new ExpenseService)->logExpense($wants, 18000, 'Manual cover', '2026-01-09');

        $log = (new ShockAbsorberService)->resolveDeficit($wants, ResolutionStrategy::MANUAL_ADJUST);

        $this->assertSame(3000, $log->deficit_cents);
        $this->assertSame(ResolutionStrategy::MANUAL_ADJUST, $log->resolution_strategy);
        $this->assertSame(18000, $wants->adjusted_allocated_cents);
        $this->assertSame(15000, $wants->base_allocated_cents);
        $this->assertSame(BudgetStatus::RESOLVED_DEFICIT, $wants->status);
        $this->assertSame(0, PendingBudgetAdjustment::query()->count());
        $this->assertSame(20000, $this->budget($income, 'Savings')->adjusted_allocated_cents);
    }

    public function test_absorb_savings_leaves_both_budgets_unchanged_when_savings_cannot_cover(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 100000);
        $wants = $this->budget($income, 'Wants');
        $savings = $this->budget($income, 'Savings');

        (new ExpenseService)->logExpense($wants, 40000, 'Too large to absorb', '2026-01-28');

        try {
            (new ShockAbsorberService)->resolveDeficit($wants, ResolutionStrategy::ABSORB_SAVINGS, [
                'source_category' => 'Savings',
            ]);
            $this->fail('Savings should reject a deficit larger than its unspent ceiling.');
        } catch (RuntimeException) {
            $wants->refresh();
            $savings->refresh();

            $this->assertSame(15000, $wants->adjusted_allocated_cents);
            $this->assertSame(BudgetStatus::DEFICIT, $wants->status);
            $this->assertSame(20000, $savings->adjusted_allocated_cents);
            $this->assertSame(0, ShockAbsorberLog::query()->count());
        }
    }

    public function test_resolve_deficit_rejects_a_category_that_is_not_over_budget(): void
    {
        $this->activateBalancedRule();
        $income = (new SalaryAllocationService)->allocateMonthlySalary('2026-01', 100000);
        $wants = $this->budget($income, 'Wants');

        $this->expectException(InvalidArgumentException::class);

        (new ShockAbsorberService)->resolveDeficit($wants, ResolutionStrategy::MANUAL_ADJUST);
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

    private function budget(SalaryIncome $income, string $categoryName): CategoryBudget
    {
        $budget = $income->categoryBudgets->firstWhere('category_name', $categoryName);

        $this->assertInstanceOf(CategoryBudget::class, $budget);

        return $budget;
    }
}
