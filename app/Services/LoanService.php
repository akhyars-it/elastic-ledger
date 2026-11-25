<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\LoanCalculationMode;
use App\Models\CategoryBudget;
use App\Models\DismissedLoanPayment;
use App\Models\Expense;
use App\Models\Loan;
use App\Models\LoanExtraPayment;
use App\Models\SalaryIncome;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Loans run off one deterministic month-by-month schedule that starts at the loan's start month.
 * Every figure is integer sen. Extra payments are applied after that month's scheduled
 * installment, and they shorten the loan instead of changing the regular monthly amount.
 */
class LoanService
{
    public const int MAX_TERM_MONTHS = 600;

    public function __construct(private ExpenseService $expenseService = new ExpenseService) {}

    /**
     * The baseline (no extra payment) installment figures for a loan.
     *
     * @return array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}
     */
    public function calculateBaselineSchedule(
        int $principalCents,
        int $termMonths,
        LoanCalculationMode $mode,
        ?int $interestRateBps,
        ?int $monthlyPaymentCents,
    ): array {
        if ($principalCents <= 0) {
            throw new InvalidArgumentException('Loan principal must be greater than zero.');
        }

        if ($termMonths < 1 || $termMonths > self::MAX_TERM_MONTHS) {
            throw new InvalidArgumentException('Loan term must be between 1 and '.self::MAX_TERM_MONTHS.' months.');
        }

        $rateBps = max(0, (int) $interestRateBps);

        return match ($mode) {
            LoanCalculationMode::MONTHLY_AMOUNT => $this->monthlyAmountBaseline($principalCents, $termMonths, $monthlyPaymentCents),
            LoanCalculationMode::FLAT_RATE => $this->flatRateBaseline($principalCents, $termMonths, $rateBps),
            LoanCalculationMode::REDUCING_BALANCE => $this->reducingBalanceBaseline($principalCents, $termMonths, $rateBps),
        };
    }

    /**
     * Simulate the loan month by month, applying its extra payments, and summarise the result
     * as of the reference month.
     *
     * @param  Collection<int, LoanExtraPayment>|null  $extraPayments  Defaults to the loan's saved extra payments.
     * @return array{
     *     entries: list<array{month_year: string, installment_number: int, scheduled_cents: int, extra_cents: int, ending_balance_cents: int}>,
     *     projected_end_month_year: string|null,
     *     original_end_month_year: string,
     *     months_saved: int,
     *     interest_saved_cents: int,
     *     remaining_balance_cents: int,
     *     installments_completed: int,
     *     projected_total_installments: int,
     *     total_extra_paid_cents: int,
     *     is_completed: bool
     * }
     */
    public function simulateSchedule(Loan $loan, ?string $referenceMonthYear = null, ?Collection $extraPayments = null): array
    {
        $extraPayments ??= $loan->relationLoaded('extraPayments') ? $loan->extraPayments : $loan->extraPayments()->get();
        $extraByMonth = $extraPayments
            ->groupBy('payment_month_year')
            ->map(fn (Collection $payments): int => (int) $payments->sum('amount_cents'));

        $isReducing = $loan->calculation_mode === LoanCalculationMode::REDUCING_BALANCE;
        $rateBps = max(0, (int) $loan->interest_rate_bps);
        $balance = $isReducing ? $loan->principal_cents : $loan->total_payable_cents;
        $interestPaidCents = 0;
        $entries = [];

        for ($installment = 1; $installment <= $loan->term_months; $installment++) {
            if ($balance <= 0) {
                break;
            }

            $monthYear = $this->monthAt($loan->start_month_year, $installment - 1);
            $isFinalBaselineMonth = $installment === $loan->term_months;

            if ($isReducing) {
                $interestCents = $this->monthlyInterestCents($balance, $rateBps);
                $dueCents = $balance + $interestCents;
                $scheduledCents = $isFinalBaselineMonth ? $dueCents : min($dueCents, $loan->monthly_payment_cents);
                $interestPaidCents += min($interestCents, $scheduledCents);
                $balance = max(0, $balance - max(0, $scheduledCents - $interestCents));
            } else {
                // The final baseline month clears whatever is left, so remainder sen land exactly.
                $scheduledCents = $isFinalBaselineMonth ? $balance : min($balance, $loan->monthly_payment_cents);
                $balance -= $scheduledCents;
            }

            $extraCents = min($balance, (int) ($extraByMonth[$monthYear] ?? 0));
            $balance -= $extraCents;

            $entries[] = [
                'month_year' => $monthYear,
                'installment_number' => $installment,
                'scheduled_cents' => $scheduledCents,
                'extra_cents' => $extraCents,
                'ending_balance_cents' => $balance,
            ];
        }

        $baselineInterestCents = max(0, $loan->total_payable_cents - $loan->principal_cents);
        $simulatedInterestCents = $isReducing ? $interestPaidCents : $baselineInterestCents;
        $projectedEnd = $entries === [] ? null : $entries[array_key_last($entries)]['month_year'];
        $referenceMonthYear ??= now()->format('Y-m');

        $completedEntries = array_values(array_filter(
            $entries,
            fn (array $entry): bool => $entry['month_year'] <= $referenceMonthYear,
        ));
        $lastCompleted = $completedEntries === [] ? null : $completedEntries[array_key_last($completedEntries)];
        $startingBalance = $isReducing ? $loan->principal_cents : $loan->total_payable_cents;

        return [
            'entries' => $entries,
            'projected_end_month_year' => $projectedEnd,
            'original_end_month_year' => $loan->originalEndMonthYear(),
            'months_saved' => max(0, $loan->term_months - count($entries)),
            'interest_saved_cents' => max(0, $baselineInterestCents - $simulatedInterestCents),
            'remaining_balance_cents' => $lastCompleted['ending_balance_cents'] ?? $startingBalance,
            'installments_completed' => count($completedEntries),
            'projected_total_installments' => count($entries),
            'total_extra_paid_cents' => (int) $extraPayments->sum('amount_cents'),
            'is_completed' => $projectedEnd !== null && $projectedEnd <= $referenceMonthYear,
        ];
    }

    /**
     * Log each active loan's scheduled installment into the month once. Dismissed months, months
     * outside the schedule, and loans whose category has no budget this month are skipped.
     */
    public function syncForSalaryIncome(SalaryIncome $salaryIncome): int
    {
        return DB::transaction(function () use ($salaryIncome): int {
            $createdCount = 0;
            $loans = Loan::query()->where('is_active', true)->with('extraPayments')->orderBy('id')->get();

            foreach ($loans as $loan) {
                if ($this->syncLoanIntoMonth($loan, $salaryIncome, $this->simulateSchedule($loan, $salaryIncome->month_year))) {
                    $createdCount++;
                }
            }

            return $createdCount;
        });
    }

    /**
     * Record an extra (early partial) payment, optionally funded from a budget category of the
     * payment month, then resync every allocated month the shorter schedule changes.
     *
     * @param  array{amount_cents: int, payment_date: string, deduct_from_budget: bool, category_name?: string|null, notes?: string|null}  $data
     */
    public function recordExtraPayment(Loan $loan, array $data): LoanExtraPayment
    {
        $amountCents = (int) $data['amount_cents'];
        $paymentDate = (string) $data['payment_date'];
        $paymentMonthYear = substr($paymentDate, 0, 7);

        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Extra payment must be greater than zero.');
        }

        return DB::transaction(function () use ($loan, $data, $amountCents, $paymentDate, $paymentMonthYear): LoanExtraPayment {
            $maximumCents = $this->maxExtraPaymentCents($loan, $paymentMonthYear);

            if ($maximumCents <= 0) {
                throw new InvalidArgumentException("{$loan->name} has nothing left to pay in {$paymentMonthYear}.");
            }

            if ($amountCents > $maximumCents) {
                throw new InvalidArgumentException(sprintf(
                    'Extra payment exceeds the remaining balance of RM %s for %s.',
                    number_format($maximumCents / 100, 2),
                    $paymentMonthYear,
                ));
            }

            $expenseId = null;

            if ((bool) $data['deduct_from_budget']) {
                $expenseId = $this->logExtraPaymentExpense($loan, $data, $amountCents, $paymentDate, $paymentMonthYear)->id;
            }

            $extraPayment = $loan->extraPayments()->create([
                'expense_id' => $expenseId,
                'payment_month_year' => $paymentMonthYear,
                'payment_date' => $paymentDate,
                'amount_cents' => $amountCents,
                'notes' => isset($data['notes']) && $data['notes'] !== '' ? $data['notes'] : null,
            ]);

            $this->reconcileAllocatedMonths($loan);

            return $extraPayment;
        });
    }

    /**
     * Remove an extra payment and its funding expense, then restore the longer schedule in every
     * allocated month. No dismissal is recorded, so restored installments come back.
     */
    public function deleteExtraPayment(LoanExtraPayment $extraPayment): void
    {
        DB::transaction(function () use ($extraPayment): void {
            $loan = $extraPayment->loan()->firstOrFail();
            $expense = $extraPayment->expense()->first();

            $extraPayment->delete();

            if ($expense instanceof Expense) {
                $this->expenseService->removeExpense($expense);
            }

            $this->reconcileAllocatedMonths($loan);
        });
    }

    /**
     * The most that can be paid early in a month: the balance left after that month's scheduled
     * installment and any extra payments already recorded for it.
     */
    public function maxExtraPaymentCents(Loan $loan, string $paymentMonthYear): int
    {
        if ($paymentMonthYear < $loan->start_month_year) {
            return 0;
        }

        $entry = collect($this->simulateSchedule($loan, $paymentMonthYear)['entries'])
            ->firstWhere('month_year', $paymentMonthYear);

        return is_array($entry) ? $entry['ending_balance_cents'] : 0;
    }

    /**
     * Bring every allocated month's scheduled installment for this loan in line with the current
     * schedule: shrink or remove installments a shorter schedule no longer needs, move them when
     * the category changed, and log installments that are now due. Dismissed months stay empty.
     */
    public function reconcileAllocatedMonths(Loan $loan): void
    {
        DB::transaction(function () use ($loan): void {
            $loan->unsetRelation('extraPayments');
            $schedule = $this->simulateSchedule($loan);
            $entriesByMonth = collect($schedule['entries'])->keyBy('month_year');

            // Months from the start onward, plus any earlier month still holding an installment
            // (for example after the start month was moved later).
            $salaryIncomes = SalaryIncome::query()
                ->where(fn ($query) => $query
                    ->where('month_year', '>=', $loan->start_month_year)
                    ->orWhereHas('categoryBudgets.expenses', fn ($expenses) => $expenses
                        ->where('loan_id', $loan->id)
                        ->where('is_loan_extra_payment', false)))
                ->orderBy('month_year')
                ->get();

            foreach ($salaryIncomes as $salaryIncome) {
                $entry = $entriesByMonth->get($salaryIncome->month_year);
                $existing = $this->scheduledExpenseFor($loan, $salaryIncome);

                if ($existing instanceof Expense) {
                    $this->reconcileScheduledExpense($loan, $salaryIncome, $existing, $entry, $schedule['projected_total_installments']);

                    continue;
                }

                if ($loan->is_active) {
                    $this->syncLoanIntoMonth($loan, $salaryIncome, $schedule);
                }
            }
        });
    }

    /**
     * Present a loan for the dashboard, with its schedule summarised as of the selected month.
     *
     * @return array<string, mixed>
     */
    public function presentForMonth(Loan $loan, string $monthYear): array
    {
        $schedule = $this->simulateSchedule($loan, $monthYear, $loan->extraPayments);
        $entry = collect($schedule['entries'])->firstWhere('month_year', $monthYear);

        return [
            ...$loan->toArray(),
            'extra_payments' => $loan->extraPayments->sortBy('payment_date')->values()->toArray(),
            'projected_end_month_year' => $schedule['projected_end_month_year'],
            'original_end_month_year' => $schedule['original_end_month_year'],
            'months_saved' => $schedule['months_saved'],
            'interest_saved_cents' => $schedule['interest_saved_cents'],
            'remaining_balance_cents' => $schedule['remaining_balance_cents'],
            'installments_completed' => $schedule['installments_completed'],
            'projected_total_installments' => $schedule['projected_total_installments'],
            'total_extra_paid_cents' => $schedule['total_extra_paid_cents'],
            'is_completed' => $schedule['is_completed'],
            'month_scheduled_cents' => is_array($entry) ? $entry['scheduled_cents'] : 0,
            'month_installment_number' => is_array($entry) ? $entry['installment_number'] : null,
            'max_extra_payment_cents' => is_array($entry) ? $entry['ending_balance_cents'] : 0,
        ];
    }

    /**
     * @param  array{entries: list<array{month_year: string, installment_number: int, scheduled_cents: int}>, projected_total_installments: int}  $schedule
     */
    private function syncLoanIntoMonth(Loan $loan, SalaryIncome $salaryIncome, array $schedule): bool
    {
        $entry = collect($schedule['entries'])->firstWhere('month_year', $salaryIncome->month_year);

        if (! is_array($entry) || $entry['scheduled_cents'] <= 0) {
            return false;
        }

        $isDismissed = DismissedLoanPayment::query()
            ->where('salary_income_id', $salaryIncome->id)
            ->where('loan_id', $loan->id)
            ->exists();

        if ($isDismissed || $this->scheduledExpenseFor($loan, $salaryIncome) instanceof Expense) {
            return false;
        }

        $categoryBudget = $salaryIncome->categoryBudgets()->where('category_name', $loan->category_name)->first();

        if (! $categoryBudget instanceof CategoryBudget) {
            return false;
        }

        $this->expenseService->logExpense(
            $categoryBudget,
            $entry['scheduled_cents'],
            $this->installmentDescription($loan, $entry['installment_number'], $schedule['projected_total_installments']),
            $this->billingDate($salaryIncome->month_year, $loan->day_of_month),
            loanId: $loan->id,
            loanInstallmentNumber: $entry['installment_number'],
        );

        return true;
    }

    /**
     * @param  array{installment_number: int, scheduled_cents: int}|null  $entry
     */
    private function reconcileScheduledExpense(Loan $loan, SalaryIncome $salaryIncome, Expense $expense, ?array $entry, int $projectedTotal): void
    {
        if ($entry === null || $entry['scheduled_cents'] <= 0) {
            $this->expenseService->removeExpense($expense);

            return;
        }

        $targetBudget = $salaryIncome->categoryBudgets()->where('category_name', $loan->category_name)->first();
        $currentBudget = CategoryBudget::query()->findOrFail($expense->category_budget_id);
        $targetBudget = $targetBudget instanceof CategoryBudget ? $targetBudget : $currentBudget;

        $expense->fill([
            'category_budget_id' => $targetBudget->id,
            'amount_cents' => $entry['scheduled_cents'],
            'description' => $this->installmentDescription($loan, $entry['installment_number'], $projectedTotal),
            'loan_installment_number' => $entry['installment_number'],
            'expense_date' => $this->billingDate($salaryIncome->month_year, $loan->day_of_month),
        ]);

        if (! $expense->isDirty()) {
            return;
        }

        $expense->save();

        $this->expenseService->refreshBudgetSpend($currentBudget);

        if ($targetBudget->isNot($currentBudget)) {
            $this->expenseService->refreshBudgetSpend($targetBudget);
        }

        $targetBudget->refresh();
        $expense->is_shock = $targetBudget->actual_spent_cents > $targetBudget->adjusted_allocated_cents;
        $expense->save();
    }

    /**
     * @param  array{amount_cents: int, payment_date: string, deduct_from_budget: bool, category_name?: string|null}  $data
     */
    private function logExtraPaymentExpense(Loan $loan, array $data, int $amountCents, string $paymentDate, string $paymentMonthYear): Expense
    {
        $salaryIncome = SalaryIncome::query()->where('month_year', $paymentMonthYear)->first();

        if (! $salaryIncome instanceof SalaryIncome) {
            throw new InvalidArgumentException("Allocate {$paymentMonthYear} before deducting an extra payment from its budget, or pay it from external funds.");
        }

        $categoryName = $data['category_name'] ?? $loan->category_name;
        $categoryBudget = $salaryIncome->categoryBudgets()->where('category_name', $categoryName)->first();

        if (! $categoryBudget instanceof CategoryBudget) {
            throw new InvalidArgumentException("{$paymentMonthYear} has no [{$categoryName}] budget to deduct the extra payment from.");
        }

        return $this->expenseService->logExpense(
            $categoryBudget,
            $amountCents,
            "{$loan->name} (Extra Payment)",
            $paymentDate,
            loanId: $loan->id,
            isLoanExtraPayment: true,
        );
    }

    private function scheduledExpenseFor(Loan $loan, SalaryIncome $salaryIncome): ?Expense
    {
        return Expense::query()
            ->where('loan_id', $loan->id)
            ->where('is_loan_extra_payment', false)
            ->whereHas('categoryBudget', fn ($query) => $query->where('salary_income_id', $salaryIncome->id))
            ->first();
    }

    private function installmentDescription(Loan $loan, int $installmentNumber, int $projectedTotal): string
    {
        return "{$loan->name} ({$installmentNumber}/{$projectedTotal})";
    }

    private function billingDate(string $monthYear, int $dayOfMonth): string
    {
        return sprintf('%s-%02d', $monthYear, min(28, max(1, $dayOfMonth)));
    }

    /**
     * @return array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}
     */
    private function monthlyAmountBaseline(int $principalCents, int $termMonths, ?int $monthlyPaymentCents): array
    {
        if ($monthlyPaymentCents === null || $monthlyPaymentCents <= 0) {
            return $this->equalSplit($principalCents, $termMonths);
        }

        if ($monthlyPaymentCents * $termMonths < $principalCents) {
            throw new InvalidArgumentException('Monthly payment × term is less than the principal.');
        }

        return [
            'monthly_payment_cents' => $monthlyPaymentCents,
            'final_payment_cents' => $monthlyPaymentCents,
            'total_payable_cents' => $monthlyPaymentCents * $termMonths,
        ];
    }

    /**
     * Flat interest: P × r × n/12 on the original principal, with leftover sen on the final
     * installment.
     *
     * @return array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}
     */
    private function flatRateBaseline(int $principalCents, int $termMonths, int $rateBps): array
    {
        // P × (bps / 10000) × (n / 12) = P × bps × n / 120000, rounded half up in integer maths.
        $totalInterestCents = $this->roundedDivision($principalCents * $rateBps * $termMonths, 120000);
        $totalPayableCents = $principalCents + $totalInterestCents;
        $monthlyCents = intdiv($totalPayableCents, $termMonths);

        return [
            'monthly_payment_cents' => $monthlyCents,
            'final_payment_cents' => $totalPayableCents - ($monthlyCents * ($termMonths - 1)),
            'total_payable_cents' => $totalPayableCents,
        ];
    }

    /**
     * Reducing balance: standard amortisation M = P·i(1+i)^n / ((1+i)^n − 1), rounded to the sen,
     * then simulated month by month so the final installment and total payable are exact.
     *
     * @return array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}
     */
    private function reducingBalanceBaseline(int $principalCents, int $termMonths, int $rateBps): array
    {
        if ($rateBps === 0) {
            return $this->equalSplit($principalCents, $termMonths);
        }

        $monthlyRate = $rateBps / 10000 / 12;
        $growth = (1 + $monthlyRate) ** $termMonths;
        $monthlyCents = (int) round($principalCents * $monthlyRate * $growth / ($growth - 1));

        $balance = $principalCents;
        $totalPayableCents = 0;
        $finalCents = 0;

        for ($installment = 1; $installment <= $termMonths && $balance > 0; $installment++) {
            $interestCents = $this->monthlyInterestCents($balance, $rateBps);
            $dueCents = $balance + $interestCents;
            $paymentCents = $installment === $termMonths ? $dueCents : min($dueCents, $monthlyCents);
            $balance = max(0, $balance - max(0, $paymentCents - $interestCents));
            $totalPayableCents += $paymentCents;
            $finalCents = $paymentCents;
        }

        return [
            'monthly_payment_cents' => $monthlyCents,
            'final_payment_cents' => $finalCents,
            'total_payable_cents' => $totalPayableCents,
        ];
    }

    /**
     * @return array{monthly_payment_cents: int, final_payment_cents: int, total_payable_cents: int}
     */
    private function equalSplit(int $principalCents, int $termMonths): array
    {
        $monthlyCents = intdiv($principalCents, $termMonths);

        return [
            'monthly_payment_cents' => $monthlyCents,
            'final_payment_cents' => $principalCents - ($monthlyCents * ($termMonths - 1)),
            'total_payable_cents' => $principalCents,
        ];
    }

    /**
     * One month of interest on a balance: balance × bps / 120000, rounded half up.
     */
    private function monthlyInterestCents(int $balanceCents, int $rateBps): int
    {
        return $rateBps > 0 ? $this->roundedDivision($balanceCents * $rateBps, 120000) : 0;
    }

    private function roundedDivision(int $numerator, int $denominator): int
    {
        return intdiv((2 * $numerator) + $denominator, 2 * $denominator);
    }

    private function monthAt(string $startMonthYear, int $offset): string
    {
        [$year, $month] = array_map(intval(...), explode('-', $startMonthYear));
        $monthIndex = ($year * 12) + ($month - 1) + $offset;

        return sprintf('%04d-%02d', intdiv($monthIndex, 12), ($monthIndex % 12) + 1);
    }
}
