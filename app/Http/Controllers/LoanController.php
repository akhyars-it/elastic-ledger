<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\LoanCalculationMode;
use App\Http\Requests\StoreLoanRequest;
use App\Http\Requests\SyncLoansRequest;
use App\Http\Requests\UpdateLoanRequest;
use App\Models\Loan;
use App\Models\SalaryIncome;
use App\Services\LoanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LoanController extends Controller
{
    public function store(StoreLoanRequest $request, LoanService $loanService): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $syncedCount = DB::transaction(function () use ($validated, $loanService): int {
                Loan::query()->create([...$this->loanAttributes($validated, $loanService), 'is_active' => true]);

                $salaryIncome = $this->salaryIncomeFor($validated['month_year'] ?? null);

                return $salaryIncome instanceof SalaryIncome ? $loanService->syncForSalaryIncome($salaryIncome) : 0;
            });
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['loan' => $exception->getMessage()]);
        }

        return back()->with('success', $syncedCount > 0 ? 'Loan added and logged to this month.' : 'Loan added.');
    }

    public function update(UpdateLoanRequest $request, Loan $loan, LoanService $loanService): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $loan, $loanService): void {
                $loan->update($this->loanAttributes($request->validated(), $loanService));
                $loanService->reconcileAllocatedMonths($loan);
            });
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['loan' => $exception->getMessage()]);
        }

        return back()->with('success', 'Loan updated.');
    }

    public function toggle(Loan $loan): RedirectResponse
    {
        $loan->update(['is_active' => ! $loan->is_active]);

        return back()->with('success', $loan->is_active ? 'Loan resumed.' : 'Loan paused. Future months will not deduct it.');
    }

    public function destroy(Loan $loan): RedirectResponse
    {
        $loan->delete();

        return back()->with('success', 'Loan deleted. Past installments stay in their months.');
    }

    public function sync(SyncLoansRequest $request, LoanService $loanService): RedirectResponse
    {
        $monthYear = (string) $request->validated('month_year');
        $salaryIncome = $this->salaryIncomeFor($monthYear);

        if (! $salaryIncome instanceof SalaryIncome) {
            return back()->with('error', 'Allocate '.$monthYear.' before syncing loans.');
        }

        $syncedCount = $loanService->syncForSalaryIncome($salaryIncome);

        return back()->with('success', 'Synced '.$syncedCount.' loan installment(s) to '.$monthYear.'.');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function loanAttributes(array $validated, LoanService $loanService): array
    {
        $mode = LoanCalculationMode::from((string) $validated['calculation_mode']);
        $interestRateBps = $mode === LoanCalculationMode::MONTHLY_AMOUNT ? null : (int) ($validated['interest_rate_bps'] ?? 0);
        $monthlyPaymentCents = $mode === LoanCalculationMode::MONTHLY_AMOUNT && isset($validated['monthly_payment_cents'])
            ? (int) $validated['monthly_payment_cents']
            : null;

        $baseline = $loanService->calculateBaselineSchedule(
            (int) $validated['principal_cents'],
            (int) $validated['term_months'],
            $mode,
            $interestRateBps,
            $monthlyPaymentCents,
        );

        return [
            'name' => (string) $validated['name'],
            'category_name' => (string) $validated['category_name'],
            'principal_cents' => (int) $validated['principal_cents'],
            'calculation_mode' => $mode,
            'interest_rate_bps' => $interestRateBps,
            'term_months' => (int) $validated['term_months'],
            'start_month_year' => (string) $validated['start_month_year'],
            'day_of_month' => (int) $validated['day_of_month'],
            'notes' => isset($validated['notes']) && $validated['notes'] !== '' ? (string) $validated['notes'] : null,
            ...$baseline,
        ];
    }

    private function salaryIncomeFor(mixed $monthYear): ?SalaryIncome
    {
        return is_string($monthYear) && $monthYear !== ''
            ? SalaryIncome::query()->where('month_year', $monthYear)->first()
            : null;
    }
}
