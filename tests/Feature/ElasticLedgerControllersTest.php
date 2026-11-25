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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ElasticLedgerControllersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_home_renders_the_dashboard_for_an_authenticated_user(): void
    {
        $this->travelTo('2026-05-15 12:00:00');
        $this->activateBalancedRule();

        $this->get('/?month=2026-05')
            ->assertRedirect(route('dashboard', ['month' => '2026-05']));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard')
                ->where('selectedMonth', '2026-05')
                ->has('allocationRules', 1)
                ->where('allocationRules.0.name', 'Balanced 50/20/15/15')
                ->where('allocationRules.0.is_active', true)
                ->where('currentSalary', null)
                ->has('historicalSalaries', 0)
                ->has('pendingAdjustments', 0)
                ->where('flash.success', null)
                ->where('flash.error', null)
            );
    }

    public function test_posting_a_salary_allocates_the_month_in_cents_and_redirects(): void
    {
        $this->activateBalancedRule();

        $this->post(route('salary-incomes.store'), [
            'month_year' => '2026-04',
            'net_amount_cents' => 500003,
            'notes' => 'April salary',
        ])
            ->assertRedirect(route('dashboard', ['month' => '2026-04']))
            ->assertSessionHas('success', 'Salary allocated for 2026-04.');

        $income = SalaryIncome::query()->where('month_year', '2026-04')->firstOrFail();

        $this->assertSame(500003, $income->net_amount_cents);
        $this->assertSame('April salary', $income->notes);
        $this->assertSame(500003, (int) $income->categoryBudgets()->sum('base_allocated_cents'));
        $this->assertSame(250003, $income->categoryBudgets()->where('category_name', 'Fixed Needs')->value('base_allocated_cents'));

        $this->get(route('dashboard', ['month' => '2026-04']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('selectedMonth', '2026-04')
                ->where('flash.success', 'Salary allocated for 2026-04.')
                ->where('currentSalary.net_amount_cents', 500003)
            );
    }

    public function test_salary_income_rejects_a_missing_amount(): void
    {
        $this->activateBalancedRule();

        $this->from(route('dashboard'))
            ->post(route('salary-incomes.store'), [
                'month_year' => '2026-04',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors([
                'net_amount_cents' => 'The net amount cents field is required.',
            ]);

        $this->assertDatabaseCount('salary_incomes', 0);
    }

    public function test_posting_an_expense_over_budget_marks_the_category_in_deficit(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->from($dashboard)
            ->post(route('expenses.store'), [
                'category_budget_id' => $wants->id,
                'amount_cents' => 16000,
                'description' => 'Unexpected repair',
                'expense_date' => '2026-01-18',
            ])
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Expense logged.');

        $wants->refresh();

        $this->assertSame(BudgetStatus::DEFICIT, $wants->status);
        $this->assertSame(16000, $wants->actual_spent_cents);
        $this->assertSame(1000, $wants->unabsorbedDeficitCents());
        $this->assertTrue($wants->expenses()->firstOrFail()->is_shock);

        $this->get($dashboard)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('currentSalary.category_budgets', function (Collection $budgets): bool {
                    $budget = $budgets->firstWhere('category_name', 'Wants');

                    return is_array($budget)
                        && $budget['status'] === BudgetStatus::DEFICIT->value
                        && $budget['unabsorbed_deficit_cents'] === 1000
                        && $budget['actual_spent_cents'] === 16000;
                })
            );
    }

    public function test_spread_next_months_resolves_a_deficit_without_creating_future_salaries(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->from($dashboard)->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 16000,
            'description' => 'Cluster of bills',
            'expense_date' => '2026-01-22',
        ])->assertRedirect($dashboard);

        $this->from($dashboard)
            ->post(route('shock-absorber.resolve'), [
                'category_budget_id' => $wants->id,
                'resolution_strategy' => ResolutionStrategy::SPREAD_NEXT_MONTHS->value,
                'months' => 3,
            ])
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Deficit resolved.');

        $wants->refresh();

        $this->assertSame(BudgetStatus::RESOLVED_DEFICIT, $wants->status);
        $this->assertSame(16000, $wants->adjusted_allocated_cents);
        $this->assertSame(1, SalaryIncome::query()->count());
        $this->assertDatabaseMissing('salary_incomes', ['month_year' => '2026-02']);

        $pending = PendingBudgetAdjustment::query()->orderBy('target_month_year')->get();

        $this->assertSame(['2026-02', '2026-03', '2026-04'], $pending->pluck('target_month_year')->all());
        $this->assertSame([-334, -333, -333], $pending->pluck('delta_cents')->all());
        $this->assertTrue($pending->every(fn (PendingBudgetAdjustment $adjustment): bool => $adjustment->is_applied === false));
    }

    public function test_absorb_savings_returns_an_error_when_savings_cannot_cover_the_deficit(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->from($dashboard)->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 40000,
            'description' => 'Too large to absorb',
            'expense_date' => '2026-01-28',
        ])->assertRedirect($dashboard);

        $this->from($dashboard)
            ->post(route('shock-absorber.resolve'), [
                'category_budget_id' => $wants->id,
                'resolution_strategy' => ResolutionStrategy::ABSORB_SAVINGS->value,
                'source_category' => 'Savings',
            ])
            ->assertRedirect($dashboard)
            ->assertSessionHasErrors([
                'resolution' => 'Source category does not have enough unspent budget to absorb the deficit.',
            ]);

        $wants->refresh();

        $this->assertSame(BudgetStatus::DEFICIT, $wants->status);
        $this->assertSame(15000, $wants->adjusted_allocated_cents);
        $this->assertSame(20000, CategoryBudget::query()->where('category_name', 'Savings')->value('adjusted_allocated_cents'));
        $this->assertSame(0, ShockAbsorberLog::query()->count());
    }

    public function test_activating_an_allocation_rule_switches_the_active_rule(): void
    {
        $balanced = $this->activateBalancedRule();
        $aggressive = AllocationRule::query()->create([
            'name' => 'Aggressive Savings',
            'is_active' => false,
            'rules_json' => [
                ['category_name' => 'Fixed Needs', 'percentage' => 45, 'priority' => 1],
                ['category_name' => 'Savings', 'percentage' => 35, 'priority' => 2],
                ['category_name' => 'Vehicle', 'percentage' => 10, 'priority' => 3],
                ['category_name' => 'Wants', 'percentage' => 10, 'priority' => 4],
            ],
        ]);

        $this->from(route('dashboard'))
            ->post(route('allocation-rules.activate'), [
                'allocation_rule_id' => $aggressive->id,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'Allocation rule activated.');

        $this->assertFalse($balanced->refresh()->is_active);
        $this->assertTrue($aggressive->refresh()->is_active);
        $this->assertSame(1, AllocationRule::query()->where('is_active', true)->count());
    }

    public function test_switching_allocation_rules_with_month_year_recalculates_ceilings_and_keeps_expenses(): void
    {
        $this->activateBalancedRule();
        $aggressive = AllocationRule::query()->create([
            'name' => 'Aggressive Savings',
            'is_active' => false,
            'rules_json' => [
                ['category_name' => 'Fixed Needs', 'percentage' => 45, 'priority' => 1],
                ['category_name' => 'Savings', 'percentage' => 35, 'priority' => 2],
                ['category_name' => 'Vehicle', 'percentage' => 10, 'priority' => 3],
                ['category_name' => 'Wants', 'percentage' => 10, 'priority' => 4],
            ],
        ]);

        $this->postSalary('2026-01', 100000);

        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();

        $this->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 5000,
            'description' => 'Groceries',
            'expense_date' => '2026-01-10',
        ])->assertRedirect();

        $this->from(route('dashboard', ['month' => '2026-01']))
            ->post(route('allocation-rules.activate'), [
                'allocation_rule_id' => $aggressive->id,
                'month_year' => '2026-01',
            ])
            ->assertRedirect(route('dashboard', ['month' => '2026-01']))
            ->assertSessionHas('success', 'Allocation rule activated.');

        $wants->refresh();

        $this->assertSame(10000, $wants->base_allocated_cents);
        $this->assertSame(10000, $wants->adjusted_allocated_cents);
        $this->assertSame(5000, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::SURPLUS, $wants->status);
        $this->assertSame(1, $wants->expenses()->count());
        $this->assertSame('Groceries', $wants->expenses()->firstOrFail()->description);

        $this->assertSame(45000, CategoryBudget::query()->where('category_name', 'Fixed Needs')->firstOrFail()->base_allocated_cents);
        $this->assertSame(45000, CategoryBudget::query()->where('category_name', 'Fixed Needs')->firstOrFail()->adjusted_allocated_cents);
        $this->assertSame(35000, CategoryBudget::query()->where('category_name', 'Savings')->firstOrFail()->base_allocated_cents);
        $this->assertSame(10000, CategoryBudget::query()->where('category_name', 'Vehicle')->firstOrFail()->base_allocated_cents);
    }

    public function test_deleting_an_expense_reduces_spent_and_clears_the_deficit(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 16000,
            'description' => 'Unexpected repair',
            'expense_date' => '2026-01-18',
        ])->assertRedirect();

        $expense = Expense::query()->firstOrFail();

        $this->from($dashboard)
            ->delete(route('expenses.destroy', $expense))
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Expense deleted.');

        $wants->refresh();

        $this->assertSame(0, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $wants->status);
        $this->assertSame(15000, $wants->adjusted_allocated_cents);
        $this->assertDatabaseMissing('expenses', ['id' => $expense->id]);
    }

    public function test_deleting_a_salary_removes_the_month_budgets_and_expenses(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $salary = SalaryIncome::query()->where('month_year', '2026-01')->firstOrFail();
        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();

        $this->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 4000,
            'description' => 'Coffee',
            'expense_date' => '2026-01-04',
        ])->assertRedirect();

        $this->delete(route('salary-incomes.destroy', $salary))
            ->assertRedirect(route('dashboard', ['month' => '2026-01']))
            ->assertSessionHas('success', 'Ledger for 2026-01 was deleted.');

        $this->assertDatabaseMissing('salary_incomes', ['id' => $salary->id]);
        $this->assertSame(0, CategoryBudget::query()->count());
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_undoing_a_shock_resolution_restores_the_deficit_and_the_savings_ceiling(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->from($dashboard)->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 16000,
            'description' => 'Unexpected repair',
            'expense_date' => '2026-01-18',
        ])->assertRedirect($dashboard);

        $this->from($dashboard)->post(route('shock-absorber.resolve'), [
            'category_budget_id' => $wants->id,
            'resolution_strategy' => ResolutionStrategy::ABSORB_SAVINGS->value,
            'source_category' => 'Savings',
        ])->assertRedirect($dashboard)->assertSessionHas('success');

        $log = ShockAbsorberLog::query()->firstOrFail();

        $this->from($dashboard)
            ->delete(route('shock-absorber.destroy', $log))
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Shock resolution undone.');

        $wants->refresh();
        $savings = CategoryBudget::query()->where('category_name', 'Savings')->firstOrFail();

        $this->assertSame(15000, $wants->adjusted_allocated_cents);
        $this->assertSame(16000, $wants->actual_spent_cents);
        $this->assertSame(BudgetStatus::DEFICIT, $wants->status);
        $this->assertSame(20000, $savings->adjusted_allocated_cents);
        $this->assertSame(0, ShockAbsorberLog::query()->count());
        $this->assertSame(0, PendingBudgetAdjustment::query()->count());
    }

    private function activateBalancedRule(): AllocationRule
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

    private function postSalary(string $monthYear, int $netAmountCents): void
    {
        $this->post(route('salary-incomes.store'), [
            'month_year' => $monthYear,
            'net_amount_cents' => $netAmountCents,
        ])->assertRedirect(route('dashboard', ['month' => $monthYear]));
    }
}
