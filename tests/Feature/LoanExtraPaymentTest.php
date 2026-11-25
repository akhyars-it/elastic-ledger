<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\LoanCalculationMode;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\Expense;
use App\Models\Loan;
use App\Models\LoanExtraPayment;
use App\Models\SalaryIncome;
use App\Services\LoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LoanExtraPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_external_extra_payment_shortens_the_loan_and_updates_allocated_future_months(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 15000,
            'payment_date' => '2026-01-20',
            'deduct_from_budget' => false,
        ])->assertSessionHas('success', 'Extra payment recorded for Car loan.');

        $extraPayment = LoanExtraPayment::query()->sole();

        $this->assertNull($extraPayment->expense_id);
        $this->assertSame('2026-01', $extraPayment->payment_month_year);
        $this->assertSame(
            ['Car loan (1/2)', 'Car loan (2/2)'],
            Expense::query()->orderBy('expense_date')->pluck('description')->all(),
        );
        $this->assertSame(5000, $this->scheduledExpenseIn('2026-02')->amount_cents);
        $this->assertSame(10000, $this->budgetFor('2026-01', 'Vehicle')->actual_spent_cents);
        $this->assertSame(5000, $this->budgetFor('2026-02', 'Vehicle')->actual_spent_cents);
        $this->assertSame(0, $this->budgetFor('2026-03', 'Vehicle')->actual_spent_cents);
    }

    public function test_budget_funded_extra_payment_logs_an_expense_in_the_chosen_category(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 15000,
            'payment_date' => '2026-01-20',
            'deduct_from_budget' => true,
            'category_name' => 'Savings',
        ])->assertSessionHas('success');

        $expense = Expense::query()->where('is_loan_extra_payment', true)->sole();

        $this->assertSame('Car loan (Extra Payment)', $expense->description);
        $this->assertSame(15000, $expense->amount_cents);
        $this->assertSame($loan->id, $expense->loan_id);
        $this->assertNull($expense->loan_installment_number);
        $this->assertSame($expense->id, LoanExtraPayment::query()->sole()->expense_id);
        $this->assertSame(15000, $this->budgetFor('2026-01', 'Savings')->actual_spent_cents);
    }

    public function test_removing_an_extra_payment_restores_the_original_schedule(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();
        $this->postExternalExtraPayment($loan, 15000);

        $this->delete(route('loan-extra-payments.destroy', LoanExtraPayment::query()->sole()))
            ->assertSessionHas('success', 'Extra payment removed. The loan schedule was restored.');

        $this->assertSame(
            ['Car loan (1/3)', 'Car loan (2/3)', 'Car loan (3/3)'],
            Expense::query()->orderBy('expense_date')->pluck('description')->all(),
        );
        $this->assertSame(10000, $this->budgetFor('2026-03', 'Vehicle')->actual_spent_cents);
        $this->assertSame(0, LoanExtraPayment::query()->count());
    }

    public function test_deleting_the_funding_expense_removes_the_extra_payment_without_a_dismissal(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 15000,
            'payment_date' => '2026-01-20',
            'deduct_from_budget' => true,
            'category_name' => 'Savings',
        ])->assertSessionHas('success');

        $this->delete(route('expenses.destroy', Expense::query()->where('is_loan_extra_payment', true)->sole()))
            ->assertSessionHas('success');

        $this->assertSame(0, LoanExtraPayment::query()->count());
        $this->assertDatabaseCount('dismissed_loan_payments', 0);
        $this->assertSame(0, $this->budgetFor('2026-01', 'Savings')->actual_spent_cents);
        $this->assertSame(10000, $this->scheduledExpenseIn('2026-03')->amount_cents);
    }

    public function test_paying_off_the_remaining_balance_completes_the_loan_early(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->postExternalExtraPayment($loan, 20000);

        $this->assertSame(['Car loan (1/1)'], Expense::query()->pluck('description')->all());

        $this->get(route('dashboard', ['month' => '2026-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('loans.0.is_completed', true)
                ->where('loans.0.months_saved', 2)
                ->where('loans.0.remaining_balance_cents', 0)
                ->where('loans.0.projected_end_month_year', '2026-01')
                ->where('loans.0.original_end_month_year', '2026-03')
            );
    }

    public function test_extra_payment_above_the_remaining_balance_is_rejected(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->from(route('dashboard'))
            ->post(route('loan-extra-payments.store', $loan), [
                'amount_cents' => 20001,
                'payment_date' => '2026-01-20',
                'deduct_from_budget' => false,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors(['extra_payment' => 'Extra payment exceeds the remaining balance of RM 200.00 for 2026-01.']);

        $this->assertSame(0, LoanExtraPayment::query()->count());
    }

    public function test_budget_funded_extra_payment_in_an_unallocated_month_is_rejected(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();
        $this->delete(route('salary-incomes.destroy', SalaryIncome::query()->where('month_year', '2026-02')->firstOrFail()));

        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 5000,
            'payment_date' => '2026-02-10',
            'deduct_from_budget' => true,
            'category_name' => 'Savings',
        ])->assertSessionHasErrors([
            'extra_payment' => 'Allocate 2026-02 before deducting an extra payment from its budget, or pay it from external funds.',
        ]);

        $this->assertSame(0, LoanExtraPayment::query()->count());
    }

    public function test_extra_payment_after_the_loan_ends_is_rejected(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 5000,
            'payment_date' => '2026-04-01',
            'deduct_from_budget' => false,
        ])->assertSessionHasErrors(['extra_payment' => 'Car loan has nothing left to pay in 2026-04.']);
    }

    public function test_budget_funded_extra_payment_requires_a_category(): void
    {
        $loan = $this->threeMonthLoanWithAllocatedMonths();

        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => 5000,
            'payment_date' => '2026-01-20',
            'deduct_from_budget' => true,
        ])->assertSessionHasErrors(['category_name' => 'Choose which budget category pays for this extra payment.']);
    }

    public function test_reducing_balance_extra_payment_goes_to_principal_and_saves_interest(): void
    {
        $this->activateBalancedRule();
        $this->post(route('loans.store'), [
            'name' => 'ASB financing',
            'category_name' => 'Savings',
            'principal_cents' => 1200000,
            'calculation_mode' => LoanCalculationMode::REDUCING_BALANCE->value,
            'interest_rate_bps' => 1200,
            'term_months' => 12,
            'start_month_year' => '2026-01',
            'day_of_month' => 1,
        ])->assertSessionHas('success');

        $loan = Loan::query()->firstOrFail();
        $this->postExternalExtraPayment($loan, 300000);

        $schedule = app(LoanService::class)->simulateSchedule($loan->refresh(), '2026-12');
        $finalEntry = $schedule['entries'][array_key_last($schedule['entries'])];

        $this->assertSame(9, $schedule['projected_total_installments']);
        $this->assertSame('2026-09', $schedule['projected_end_month_year']);
        $this->assertSame(95322, $finalEntry['scheduled_cents']);
        $this->assertSame(0, $finalEntry['ending_balance_cents']);
        $this->assertSame(3, $schedule['months_saved']);
        $this->assertSame(31149, $schedule['interest_saved_cents']);
        $this->assertTrue($schedule['is_completed']);
    }

    private function threeMonthLoanWithAllocatedMonths(): Loan
    {
        $this->activateBalancedRule();
        $this->post(route('loans.store'), [
            'name' => 'Car loan',
            'category_name' => 'Vehicle',
            'principal_cents' => 30000,
            'calculation_mode' => LoanCalculationMode::MONTHLY_AMOUNT->value,
            'monthly_payment_cents' => 10000,
            'term_months' => 3,
            'start_month_year' => '2026-01',
            'day_of_month' => 15,
        ])->assertSessionHas('success');

        foreach (['2026-01', '2026-02', '2026-03'] as $month) {
            $this->post(route('salary-incomes.store'), ['month_year' => $month, 'net_amount_cents' => 100000])
                ->assertRedirect(route('dashboard', ['month' => $month]));
        }

        return Loan::query()->firstOrFail();
    }

    private function postExternalExtraPayment(Loan $loan, int $amountCents): void
    {
        $this->post(route('loan-extra-payments.store', $loan), [
            'amount_cents' => $amountCents,
            'payment_date' => '2026-01-20',
            'deduct_from_budget' => false,
        ])->assertSessionHas('success');
    }

    private function scheduledExpenseIn(string $monthYear): Expense
    {
        return Expense::query()
            ->where('is_loan_extra_payment', false)
            ->whereNotNull('loan_id')
            ->whereHas('categoryBudget.salaryIncome', fn ($query) => $query->where('month_year', $monthYear))
            ->sole();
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

    private function budgetFor(string $monthYear, string $categoryName): CategoryBudget
    {
        return CategoryBudget::query()
            ->whereHas('salaryIncome', fn ($query) => $query->where('month_year', $monthYear))
            ->where('category_name', $categoryName)
            ->firstOrFail();
    }
}
