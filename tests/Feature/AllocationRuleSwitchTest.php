<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BudgetStatus;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AllocationRuleSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_switching_to_a_rule_without_a_category_removes_its_empty_budget(): void
    {
        $this->balancedRule();
        $carFree = $this->carFreeRule();
        $this->postSalary('2026-01', 100000);

        $this->switchTo($carFree);

        $this->assertSame(
            ['Fixed Needs', 'Savings', 'Wants'],
            CategoryBudget::query()->orderBy('category_name')->pluck('category_name')->all(),
        );
        $this->assertSame(50000, $this->budget('Fixed Needs')->base_allocated_cents);
        $this->assertSame(30000, $this->budget('Savings')->base_allocated_cents);
        $this->assertSame(20000, $this->budget('Wants')->base_allocated_cents);
        $this->assertSame(100000, (int) CategoryBudget::query()->sum('base_allocated_cents'));
    }

    public function test_switching_keeps_a_dropped_category_with_expenses_as_retired_and_restores_it_on_switch_back(): void
    {
        $balanced = $this->balancedRule();
        $carFree = $this->carFreeRule();
        $this->postSalary('2026-01', 100000);

        $this->post(route('expenses.store'), [
            'category_budget_id' => $this->budget('Vehicle')->id,
            'amount_cents' => 5000,
            'description' => 'Fuel',
            'expense_date' => '2026-01-10',
        ])->assertSessionHas('success');

        $this->switchTo($carFree);

        $vehicle = $this->budget('Vehicle');

        $this->assertTrue($vehicle->is_retired);
        $this->assertSame(0, $vehicle->base_allocated_cents);
        $this->assertSame(0, $vehicle->adjusted_allocated_cents);
        $this->assertSame(5000, $vehicle->actual_spent_cents);
        $this->assertSame(BudgetStatus::DEFICIT, $vehicle->status);
        $this->assertSame('Fuel', Expense::query()->firstOrFail()->description);

        $this->switchTo($balanced);

        $vehicle->refresh();

        $this->assertFalse($vehicle->is_retired);
        $this->assertSame(15000, $vehicle->base_allocated_cents);
        $this->assertSame(BudgetStatus::SURPLUS, $vehicle->status);
    }

    private function switchTo(AllocationRule $rule): void
    {
        $this->post(route('allocation-rules.activate'), [
            'allocation_rule_id' => $rule->id,
            'month_year' => '2026-01',
        ])->assertSessionHas('success', 'Allocation rule activated.');
    }

    private function balancedRule(): AllocationRule
    {
        return AllocationRule::query()->create([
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

    private function carFreeRule(): AllocationRule
    {
        return AllocationRule::query()->create([
            'name' => 'Car-free',
            'is_active' => false,
            'rules_json' => [
                ['category_name' => 'Fixed Needs', 'percentage' => 50, 'priority' => 1],
                ['category_name' => 'Savings', 'percentage' => 30, 'priority' => 2],
                ['category_name' => 'Wants', 'percentage' => 20, 'priority' => 3],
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

    private function budget(string $categoryName): CategoryBudget
    {
        return CategoryBudget::query()->where('category_name', $categoryName)->firstOrFail();
    }
}
