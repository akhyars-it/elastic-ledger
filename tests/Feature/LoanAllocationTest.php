<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\LoanCalculationMode;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\Loan;
use App\Models\SalaryIncome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LoanAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_loan_logs_its_installment_into_the_allocated_month(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);

        $this->post(route('loans.store'), $this->loanPayload(['month_year' => '2026-01']))
            ->assertSessionHas('success', 'Loan added and logged to this month.');

        $loan = Loan::query()->firstOrFail();
        $expense = Expense::query()->firstOrFail();
        $vehicle = $this->budgetFor('2026-01', 'Vehicle');

        $this->assertSame(10000, $loan->monthly_payment_cents);
        $this->assertSame(30000, $loan->total_payable_cents);
        $this->assertSame('Car loan (1/3)', $expense->description);
        $this->assertSame(10000, $expense->amount_cents);
        $this->assertSame($loan->id, $expense->loan_id);
        $this->assertSame(1, $expense->loan_installment_number);
        $this->assertFalse($expense->is_loan_extra_payment);
        $this->assertSame('2026-01-15', $expense->expense_date->toDateString());
        $this->assertSame(10000, $vehicle->actual_spent_cents);
    }

    public function test_installments_count_up_from_the_start_month_and_stop_after_the_term(): void
    {
        $this->activateBalancedRule();
        $this->post(route('loans.store'), $this->loanPayload())->assertSessionHas('success');

        foreach (['2026-01', '2026-02', '2026-03', '2026-04'] as $month) {
            $this->postSalary($month, 100000);
        }

        $this->assertSame(
            ['Car loan (1/3)', 'Car loan (2/3)', 'Car loan (3/3)'],
            Expense::query()->orderBy('expense_date')->pluck('description')->all(),
        );
        $this->assertSame(0, $this->budgetFor('2026-04', 'Vehicle')->actual_spent_cents);
    }

    public function test_loan_already_in_progress_is_tagged_with_its_current_installment_only(): void
    {
        $this->activateBalancedRule();
        $this->post(route('loans.store'), $this->loanPayload([
            'principal_cents' => 6000000,
            'monthly_payment_cents' => 100000,
            'term_months' => 60,
            'start_month_year' => '2025-10',
        ]))->assertSessionHas('success');

        $this->postSalary('2026-11', 500000);

        $expense = Expense::query()->sole();

        $this->assertSame('Car loan (14/60)', $expense->description);
        $this->assertSame(14, $expense->loan_installment_number);
        $this->assertSame('2030-09', Loan::query()->firstOrFail()->originalEndMonthYear());
    }

    public function test_deleting_a_scheduled_installment_dismisses_it_for_that_month(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->post(route('loans.store'), $this->loanPayload(['month_year' => '2026-01']))->assertSessionHas('success');

        $expense = Expense::query()->firstOrFail();

        $this->delete(route('expenses.destroy', $expense))->assertSessionHas('success');

        $this->assertDatabaseHas('dismissed_loan_payments', [
            'salary_income_id' => SalaryIncome::query()->where('month_year', '2026-01')->value('id'),
            'loan_id' => $expense->loan_id,
        ]);

        $this->postSalary('2026-01', 100000);
        $this->post(route('loans.sync'), ['month_year' => '2026-01'])
            ->assertSessionHas('success', 'Synced 0 loan installment(s) to 2026-01.');

        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(0, $this->budgetFor('2026-01', 'Vehicle')->actual_spent_cents);
    }

    public function test_paused_loan_stops_future_deductions_and_keeps_past_installments(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->post(route('loans.store'), $this->loanPayload(['month_year' => '2026-01']))->assertSessionHas('success');

        $loan = Loan::query()->firstOrFail();

        $this->patch(route('loans.toggle', $loan))->assertSessionHas('success', 'Loan paused. Future months will not deduct it.');
        $this->postSalary('2026-02', 100000);

        $this->assertFalse($loan->refresh()->is_active);
        $this->assertSame(['Car loan (1/3)'], Expense::query()->pluck('description')->all());
    }

    public function test_deleting_a_loan_keeps_its_logged_installments(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->post(route('loans.store'), $this->loanPayload(['month_year' => '2026-01']))->assertSessionHas('success');

        $this->delete(route('loans.destroy', Loan::query()->firstOrFail()))->assertSessionHas('success');
        $this->postSalary('2026-02', 100000);

        $expense = Expense::query()->sole();

        $this->assertNull($expense->loan_id);
        $this->assertSame('Car loan (1/3)', $expense->description);
        $this->assertSame(10000, $this->budgetFor('2026-01', 'Vehicle')->actual_spent_cents);
    }

    public function test_editing_a_loan_resyncs_allocated_months_and_moves_installments_to_the_new_category(): void
    {
        $this->activateBalancedRule();
        $this->postSalary('2026-01', 100000);
        $this->post(route('loans.store'), $this->loanPayload(['month_year' => '2026-01']))->assertSessionHas('success');

        $this->put(route('loans.update', Loan::query()->firstOrFail()), $this->loanPayload([
            'category_name' => 'Fixed Needs',
            'monthly_payment_cents' => 15000,
        ]))->assertSessionHas('success', 'Loan updated.');

        $expense = Expense::query()->sole();

        $this->assertSame(15000, $expense->amount_cents);
        $this->assertSame($this->budgetFor('2026-01', 'Fixed Needs')->id, $expense->category_budget_id);
        $this->assertSame(15000, $this->budgetFor('2026-01', 'Fixed Needs')->actual_spent_cents);
        $this->assertSame(0, $this->budgetFor('2026-01', 'Vehicle')->actual_spent_cents);
    }

    public function test_loan_with_a_category_outside_the_active_rule_is_rejected(): void
    {
        $this->activateBalancedRule();

        $this->from(route('dashboard'))
            ->post(route('loans.store'), $this->loanPayload(['category_name' => 'Holidays']))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['category_name' => 'Choose a category from the active allocation rule.']);

        $this->assertSame(0, Loan::query()->count());
    }

    public function test_dashboard_warns_about_an_active_loan_whose_category_has_no_budget(): void
    {
        $this->activateBalancedRule();
        $this->createLoanDirectly(['category_name' => 'Holidays']);
        $this->postSalary('2026-01', 100000);

        $this->assertSame(0, Expense::query()->count());

        $this->get(route('dashboard', ['month' => '2026-01']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('loans', 1)
                ->where('loans.0.month_scheduled_cents', 10000)
                ->where('loans.0.month_installment_number', 1)
                ->has('unmatchedLoanWarnings', 1)
            );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function loanPayload(array $overrides = []): array
    {
        return [
            'name' => 'Car loan',
            'category_name' => 'Vehicle',
            'principal_cents' => 30000,
            'calculation_mode' => LoanCalculationMode::MONTHLY_AMOUNT->value,
            'monthly_payment_cents' => 10000,
            'term_months' => 3,
            'start_month_year' => '2026-01',
            'day_of_month' => 15,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createLoanDirectly(array $overrides = []): Loan
    {
        return Loan::query()->create([
            'name' => 'Car loan',
            'category_name' => 'Vehicle',
            'principal_cents' => 30000,
            'calculation_mode' => LoanCalculationMode::MONTHLY_AMOUNT,
            'monthly_payment_cents' => 10000,
            'final_payment_cents' => 10000,
            'total_payable_cents' => 30000,
            'term_months' => 3,
            'start_month_year' => '2026-01',
            'day_of_month' => 15,
            'is_active' => true,
            ...$overrides,
        ]);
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
