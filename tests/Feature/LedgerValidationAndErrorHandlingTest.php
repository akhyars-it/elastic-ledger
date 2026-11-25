<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ResolutionStrategy;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\SalaryIncome;
use App\Models\SalarySetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LedgerValidationAndErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_defaults_to_the_kuala_lumpur_month_when_utc_is_still_on_the_previous_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-05-31 17:30:00', 'UTC'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('selectedMonth', '2026-06'));
    }

    public function test_dates_reach_the_dashboard_as_the_calendar_day_they_were_entered(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $salary = SalaryIncome::query()->firstOrFail();

        $this->post(route('expenses.store'), [
            'category_budget_id' => CategoryBudget::query()->where('category_name', 'Wants')->value('id'),
            'amount_cents' => 1000,
            'description' => 'Coffee',
            'expense_date' => '2026-01-05',
        ])->assertSessionHas('success');

        $this->post(route('additional-incomes.store'), [
            'salary_income_id' => $salary->id,
            'amount_cents' => 5000,
            'description' => 'Bonus',
            'received_date' => '2026-01-26',
        ])->assertSessionHas('success');

        $this->get(route('dashboard', ['month' => '2026-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('currentSalary.payday_date', '2026-01-26')
                ->where('currentSalary.additional_incomes.0.received_date', '2026-01-26')
                ->where('currentSalary.category_budgets', fn ($budgets): bool => collect($budgets)
                    ->flatMap(fn (array $budget): array => $budget['expenses'])
                    ->pluck('expense_date')
                    ->all() === ['2026-01-05'])
            );
    }

    public function test_expense_dated_outside_its_ledger_month_is_rejected(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $this->from(route('dashboard', ['month' => '2026-01']))
            ->post(route('expenses.store'), [
                'category_budget_id' => CategoryBudget::query()->where('category_name', 'Wants')->value('id'),
                'amount_cents' => 1000,
                'description' => 'Late coffee',
                'expense_date' => '2026-02-01',
            ])
            ->assertRedirect(route('dashboard', ['month' => '2026-01']))
            ->assertSessionHasErrors(['expense_date' => 'The expense date must fall within the 2026-01 ledger.']);

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_allocating_without_an_active_rule_returns_a_validation_error_instead_of_404(): void
    {
        $this->from(route('dashboard'))
            ->post(route('salary-incomes.store'), [
                'month_year' => '2026-01',
                'net_amount_cents' => 100000,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['allocation' => 'No allocation rule is active. Activate a rule before allocating a salary.']);

        $this->assertSame(0, SalaryIncome::query()->count());
    }

    public function test_applying_salary_settings_without_an_active_rule_returns_an_error_and_saves_nothing(): void
    {
        $this->from(route('dashboard'))
            ->post(route('salary-settings.update'), [
                'default_net_amount_cents' => 100000,
                'payday_day' => 26,
                'weekend_rule' => 'SAT_BEFORE_SUN_AFTER',
                'apply_to_month' => '2026-01',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['allocation' => 'No allocation rule is active. Activate a rule before allocating a salary.']);

        $this->assertSame(0, SalarySetting::query()->count());
        $this->assertSame(0, SalaryIncome::query()->count());
    }

    public function test_auto_allocating_without_salary_settings_returns_an_error_instead_of_404(): void
    {
        $this->activateBalancedRule();

        $this->from(route('dashboard'))
            ->post(route('salary-incomes.auto-allocate'), ['month_year' => '2026-01'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['allocation' => 'Save your default salary settings before auto-allocating.']);
    }

    public function test_activating_an_invalid_rule_returns_an_error_and_keeps_the_previous_rule_active(): void
    {
        $balanced = $this->activateBalancedRule();
        $broken = AllocationRule::query()->create([
            'name' => 'Broken',
            'is_active' => false,
            'rules_json' => [
                ['category_name' => 'Fixed Needs', 'percentage' => 50, 'priority' => 1],
                ['category_name' => 'Wants', 'percentage' => 40, 'priority' => 2],
            ],
        ]);
        $this->postSalary('2026-01', 100000);

        $this->from(route('dashboard'))
            ->post(route('allocation-rules.activate'), [
                'allocation_rule_id' => $broken->id,
                'month_year' => '2026-01',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['allocation' => 'Allocation rule percentages must sum to 100.']);

        $this->assertTrue($balanced->refresh()->is_active);
        $this->assertFalse($broken->refresh()->is_active);
    }

    public function test_recurring_template_with_a_category_outside_the_active_rule_is_rejected(): void
    {
        $this->activateBalancedRule();

        $this->from(route('dashboard'))
            ->post(route('recurring-expenses.store'), [
                'category_name' => 'Holidays',
                'description' => 'Annual trip fund',
                'amount_cents' => 10000,
                'day_of_month' => 5,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['category_name' => 'Choose a category from the active allocation rule.']);

        $this->assertSame(0, RecurringExpense::query()->count());
    }

    public function test_spread_over_one_month_is_rejected_because_rollover_covers_it(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $wants = CategoryBudget::query()->where('category_name', 'Wants')->firstOrFail();

        $this->post(route('expenses.store'), [
            'category_budget_id' => $wants->id,
            'amount_cents' => 16000,
            'description' => 'Overspend',
            'expense_date' => '2026-01-10',
        ])->assertSessionHas('success');

        $this->from(route('dashboard'))
            ->post(route('shock-absorber.resolve'), [
                'category_budget_id' => $wants->id,
                'resolution_strategy' => ResolutionStrategy::SPREAD_NEXT_MONTHS->value,
                'months' => 1,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['months' => 'The months field must be at least 2.']);
    }

    public function test_absorbing_without_a_source_category_is_rejected(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $this->from(route('dashboard'))
            ->post(route('shock-absorber.resolve'), [
                'category_budget_id' => CategoryBudget::query()->where('category_name', 'Wants')->value('id'),
                'resolution_strategy' => ResolutionStrategy::ABSORB_SAVINGS->value,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['source_category' => 'The source category field is required.']);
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
