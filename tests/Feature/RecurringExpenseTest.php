<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BudgetStatus;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecurringExpenseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_creating_a_recurring_expense_logs_it_on_the_allocated_month(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->from($dashboard)
            ->post(route('recurring-expenses.store'), [
                'category_name' => 'Fixed Needs',
                'description' => 'Room Rent',
                'amount_cents' => 20000,
                'day_of_month' => 5,
                'month_year' => '2026-01',
            ])
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Recurring commitment added. Synced 1 item(s) to 2026-01.');

        $fixedNeeds = CategoryBudget::query()->where('category_name', 'Fixed Needs')->firstOrFail();
        $expense = Expense::query()->firstOrFail();
        $template = RecurringExpense::query()->firstOrFail();

        $this->assertSame(20000, $fixedNeeds->actual_spent_cents);
        $this->assertSame(50000, $fixedNeeds->adjusted_allocated_cents);
        $this->assertSame(20000, $expense->amount_cents);
        $this->assertSame('Room Rent', $expense->description);
        $this->assertSame('2026-01-05', $expense->expense_date->toDateString());
        $this->assertSame($template->id, $expense->recurring_expense_id);
        $this->assertSame($fixedNeeds->id, $expense->category_budget_id);
        $this->assertTrue($template->is_active);
    }

    public function test_allocating_a_new_month_generates_active_recurring_expenses(): void
    {
        $this->activateBalancedRule();
        RecurringExpense::query()->create([
            'category_name' => 'Fixed Needs',
            'description' => 'Room Rent',
            'amount_cents' => 30000,
            'day_of_month' => 1,
            'is_active' => true,
        ]);
        RecurringExpense::query()->create([
            'category_name' => 'Vehicle',
            'description' => 'Car Installment',
            'amount_cents' => 15000,
            'day_of_month' => 12,
            'is_active' => true,
        ]);
        RecurringExpense::query()->create([
            'category_name' => 'Wants',
            'description' => 'Paused streaming',
            'amount_cents' => 2000,
            'day_of_month' => 3,
            'is_active' => false,
        ]);
        RecurringExpense::query()->create([
            'category_name' => 'Gym',
            'description' => 'No matching category',
            'amount_cents' => 4000,
            'day_of_month' => 8,
            'is_active' => true,
        ]);

        $this->post(route('salary-incomes.store'), [
            'month_year' => '2026-11',
            'net_amount_cents' => 100000,
        ])->assertRedirect(route('dashboard', ['month' => '2026-11']));

        $this->assertSame(2, Expense::query()->count());

        $fixedNeeds = $this->budgetFor('2026-11', 'Fixed Needs');
        $vehicle = $this->budgetFor('2026-11', 'Vehicle');
        $wants = $this->budgetFor('2026-11', 'Wants');

        $this->assertSame(30000, $fixedNeeds->actual_spent_cents);
        $this->assertSame(15000, $vehicle->actual_spent_cents);
        $this->assertSame(0, $wants->actual_spent_cents);
        $this->assertSame('2026-11-01', $fixedNeeds->expenses()->firstOrFail()->expense_date->toDateString());
        $this->assertSame('2026-11-12', $vehicle->expenses()->firstOrFail()->expense_date->toDateString());
        $this->assertSame('Room Rent', $fixedNeeds->expenses()->firstOrFail()->description);
        $this->assertSame('Car Installment', $vehicle->expenses()->firstOrFail()->description);
    }

    public function test_syncing_the_same_month_again_does_not_duplicate_recurring_expenses(): void
    {
        $this->activateBalancedRule();
        RecurringExpense::query()->create([
            'category_name' => 'Fixed Needs',
            'description' => 'Internet & Mobile',
            'amount_cents' => 8000,
            'day_of_month' => 7,
            'is_active' => true,
        ]);

        $payload = [
            'month_year' => '2026-11',
            'net_amount_cents' => 100000,
        ];

        $this->post(route('salary-incomes.store'), $payload)
            ->assertRedirect(route('dashboard', ['month' => '2026-11']));
        $this->assertSame(1, Expense::query()->count());

        $this->post(route('salary-incomes.store'), $payload)
            ->assertRedirect(route('dashboard', ['month' => '2026-11']));

        $fixedNeeds = $this->budgetFor('2026-11', 'Fixed Needs');

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame(8000, $fixedNeeds->actual_spent_cents);

        $dashboard = route('dashboard', ['month' => '2026-11']);

        $this->from($dashboard)
            ->post(route('recurring-expenses.sync'), [
                'month_year' => '2026-11',
            ])
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Synced 0 recurring item(s) to 2026-11.');

        $fixedNeeds->refresh();

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame(8000, $fixedNeeds->actual_spent_cents);
        $this->assertSame(1, $fixedNeeds->expenses()->count());
    }

    public function test_recurring_expense_requires_an_amount_and_a_billing_day(): void
    {
        $this->activateBalancedRule();

        $this->from(route('dashboard'))
            ->post(route('recurring-expenses.store'), [])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors([
                'category_name' => 'The category name field is required.',
                'description' => 'The description field is required.',
                'amount_cents' => 'The amount cents field is required.',
                'day_of_month' => 'The day of month field is required.',
            ]);

        $this->assertSame(0, RecurringExpense::query()->count());
    }

    public function test_updating_a_recurring_expense_moves_the_current_month_expense_to_the_new_category(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $dashboard = route('dashboard', ['month' => '2026-01']);

        $this->from($dashboard)
            ->post(route('recurring-expenses.store'), [
                'category_name' => 'Fixed Needs',
                'description' => 'Monthly savings transfer',
                'amount_cents' => 20000,
                'day_of_month' => 5,
                'month_year' => '2026-01',
            ])
            ->assertRedirect($dashboard);

        $template = RecurringExpense::query()->firstOrFail();

        $this->from($dashboard)
            ->patch(route('recurring-expenses.update', $template), [
                'category_name' => 'Savings',
                'description' => 'Monthly savings transfer',
                'amount_cents' => 20000,
                'day_of_month' => 5,
                'month_year' => '2026-01',
            ])
            ->assertRedirect($dashboard)
            ->assertSessionHas('success', 'Recurring commitment updated.');

        $fixedNeeds = $this->budgetFor('2026-01', 'Fixed Needs');
        $savings = $this->budgetFor('2026-01', 'Savings');
        $expense = Expense::query()->firstOrFail();
        $template->refresh();

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame('Savings', $template->category_name);
        $this->assertSame(0, $fixedNeeds->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $fixedNeeds->status);
        $this->assertSame(20000, $savings->actual_spent_cents);
        $this->assertSame(BudgetStatus::BALANCED, $savings->status);
        $this->assertSame($savings->id, $expense->category_budget_id);
        $this->assertSame(20000, $expense->amount_cents);
        $this->assertSame('2026-01-05', $expense->expense_date->toDateString());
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
            ->where('category_name', $categoryName)
            ->whereHas('salaryIncome', fn ($query) => $query->where('month_year', $monthYear))
            ->firstOrFail();
    }
}
