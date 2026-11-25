<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ResolutionStrategy;
use App\Models\AdditionalIncome;
use App\Models\AllocationRule;
use App\Models\CategoryBudget;
use App\Models\PendingBudgetAdjustment;
use App\Models\SalaryIncome;
use App\Models\SalarySetting;
use App\Models\ShockAbsorberLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SalaryAllocationService
{
    public function __construct(
        private RecurringExpenseService $recurringExpenseService = new RecurringExpenseService(new ExpenseService),
        private LoanService $loanService = new LoanService(new ExpenseService),
    ) {}

    public function calculatePaydayDate(string $monthYear, int $paydayDay = 26, string $weekendRule = 'SAT_BEFORE_SUN_AFTER'): string
    {
        if (preg_match('/^\d{4}-\d{2}$/', $monthYear) !== 1) {
            throw new InvalidArgumentException('Month year must use the YYYY-MM format.');
        }

        $billingDay = min(28, max(1, $paydayDay));
        $date = Carbon::createFromFormat('Y-m-d', sprintf('%s-%02d', $monthYear, $billingDay));

        if (! $date instanceof Carbon) {
            throw new InvalidArgumentException('Payday date could not be calculated.');
        }

        $date = $date->startOfDay();

        if ($weekendRule === 'SAT_BEFORE_SUN_AFTER') {
            if ($date->isSaturday()) {
                $date->subDay();
            } elseif ($date->isSunday()) {
                $date->addDay();
            }
        }

        return $date->toDateString();
    }

    public function allocateMonthlySalary(string $monthYear, int $baseSalaryCents, ?string $notes = null, ?string $paydayDate = null): SalaryIncome
    {
        if ($baseSalaryCents <= 0) {
            throw new InvalidArgumentException('Net salary amount must be greater than zero.');
        }

        if (preg_match('/^\d{4}-\d{2}$/', $monthYear) !== 1) {
            throw new InvalidArgumentException('Month year must use the YYYY-MM format.');
        }

        return DB::transaction(function () use ($monthYear, $baseSalaryCents, $notes, $paydayDate): SalaryIncome {
            $existingSalary = SalaryIncome::query()->where('month_year', $monthYear)->first();
            $additionalCents = $existingSalary instanceof SalaryIncome
                ? (int) $existingSalary->additionalIncomes()->sum('amount_cents')
                : 0;
            $totalNetCents = $baseSalaryCents + $additionalCents;
            $resolvedPaydayDate = $this->resolvedPaydayDate($monthYear, $paydayDate);

            $rule = AllocationRule::query()->where('is_active', true)->firstOrFail();
            $baselines = $this->baselinesFor($totalNetCents, $rule->rules_json);

            $salaryIncome = SalaryIncome::query()->updateOrCreate(
                ['month_year' => $monthYear],
                [
                    'base_salary_cents' => $baseSalaryCents,
                    'additional_income_cents' => $additionalCents,
                    'net_amount_cents' => $totalNetCents,
                    'payday_date' => $resolvedPaydayDate,
                    'notes' => $notes,
                ],
            );

            $existingBudgets = $this->lockedBudgetsFor($salaryIncome);
            $targets = [];

            foreach ($baselines as $categoryName => $baseAllocatedCents) {
                $targets[$categoryName] = ['base' => $baseAllocatedCents, 'retired' => false];
            }

            foreach ($existingBudgets as $categoryName => $existingBudget) {
                if (array_key_exists($categoryName, $targets)) {
                    continue;
                }

                if ($this->isRemovableOrphan($existingBudget, $existingBudgets)) {
                    $existingBudget->delete();
                    $existingBudgets->forget($categoryName);

                    continue;
                }

                // Categories that left the rule but still carry history keep their expenses and
                // logs. They receive no share of the new split, so any spending surfaces as a deficit.
                $targets[$categoryName] = ['base' => 0, 'retired' => true];
            }

            $this->writeBudgets($salaryIncome, $targets, $existingBudgets);

            $this->recurringExpenseService->syncForSalaryIncome($salaryIncome);
            $this->loanService->syncForSalaryIncome($salaryIncome);

            return $salaryIncome->load('categoryBudgets');
        });
    }

    /**
     * Re-run the split for an allocated month using its stored salary figures and the active rule.
     */
    public function reallocate(SalaryIncome $salaryIncome): SalaryIncome
    {
        return $this->allocateMonthlySalary(
            $salaryIncome->month_year,
            $this->baseSalaryCents($salaryIncome),
            $salaryIncome->notes,
            $salaryIncome->payday_date?->toDateString(),
        );
    }

    /**
     * Recompute an allocated month's ceilings, spending and statuses from its stored base
     * allocations, pending adjustments and shock logs, without re-splitting the salary.
     */
    public function recalculateCeilings(SalaryIncome $salaryIncome): void
    {
        DB::transaction(function () use ($salaryIncome): void {
            $existingBudgets = $this->lockedBudgetsFor($salaryIncome);
            $targets = $existingBudgets
                ->map(fn (CategoryBudget $budget): array => [
                    'base' => $budget->base_allocated_cents,
                    'retired' => $budget->is_retired,
                ])
                ->all();

            $this->writeBudgets($salaryIncome, $targets, $existingBudgets);
        });
    }

    /**
     * Recalculate the ceilings of every listed month that is already allocated.
     *
     * @param  iterable<string>  $monthYears
     */
    public function recalculateCeilingsForMonths(iterable $monthYears): void
    {
        $months = collect($monthYears)->unique()->values()->all();

        if ($months === []) {
            return;
        }

        SalaryIncome::query()
            ->whereIn('month_year', $months)
            ->orderBy('month_year')
            ->get()
            ->each(fn (SalaryIncome $salaryIncome) => $this->recalculateCeilings($salaryIncome));
    }

    /**
     * Delete an allocated month, then resync the future months its shock spreads had reduced.
     */
    public function deleteMonth(SalaryIncome $salaryIncome): void
    {
        DB::transaction(function () use ($salaryIncome): void {
            $affectedMonths = PendingBudgetAdjustment::query()
                ->whereHas('shockAbsorberLog.categoryBudget', fn ($query) => $query->where('salary_income_id', $salaryIncome->id))
                ->pluck('target_month_year')
                ->all();

            PendingBudgetAdjustment::query()
                ->where('target_month_year', $salaryIncome->month_year)
                ->where('is_applied', true)
                ->update(['is_applied' => false]);

            $salaryIncome->delete();

            $this->recalculateCeilingsForMonths($affectedMonths);
        });
    }

    public function addAdditionalIncome(SalaryIncome $salaryIncome, int $amountCents, string $description, string $receivedDate): AdditionalIncome
    {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Additional income amount must be greater than zero.');
        }

        return DB::transaction(function () use ($salaryIncome, $amountCents, $description, $receivedDate): AdditionalIncome {
            $additionalIncome = AdditionalIncome::query()->create([
                'salary_income_id' => $salaryIncome->id,
                'amount_cents' => $amountCents,
                'description' => $description,
                'received_date' => $receivedDate,
            ]);

            $this->reallocate($salaryIncome);

            return $additionalIncome;
        });
    }

    public function removeAdditionalIncome(AdditionalIncome $additionalIncome): void
    {
        DB::transaction(function () use ($additionalIncome): void {
            $salaryIncome = $additionalIncome->salaryIncome()->firstOrFail();
            $additionalIncome->delete();

            $this->reallocate($salaryIncome);
        });
    }

    /**
     * @return Collection<string, CategoryBudget>
     */
    private function lockedBudgetsFor(SalaryIncome $salaryIncome): Collection
    {
        return CategoryBudget::query()
            ->where('salary_income_id', $salaryIncome->id)
            ->with(['expenses', 'shockAbsorberLogs'])
            ->lockForUpdate()
            ->get()
            ->keyBy('category_name');
    }

    /**
     * Write each target category's base, ceiling, spending, overflow and status, and mark the
     * month's pending adjustments as applied.
     *
     * @param  array<string, array{base: int, retired: bool}>  $targets
     * @param  Collection<string, CategoryBudget>  $existingBudgets
     */
    private function writeBudgets(SalaryIncome $salaryIncome, array $targets, Collection $existingBudgets): void
    {
        $adjustmentsByCategory = PendingBudgetAdjustment::query()
            ->where('target_month_year', $salaryIncome->month_year)
            ->lockForUpdate()
            ->get()
            ->groupBy('category_name');

        foreach ($targets as $categoryName => $target) {
            $existingBudget = $existingBudgets->get($categoryName);
            $existingBudget = $existingBudget instanceof CategoryBudget ? $existingBudget : null;

            /** @var Collection<int, PendingBudgetAdjustment> $adjustments */
            $adjustments = $adjustmentsByCategory->get($categoryName, collect());

            $rawCeilingCents = $target['base']
                + (int) $adjustments->sum('delta_cents')
                + $this->shockCeilingDeltaCents($existingBudget, $categoryName, $existingBudgets);

            // A payback larger than the ceiling cannot be deducted. The ceiling stops at zero and
            // the rest is recorded so the dashboard can show it instead of letting it vanish.
            $adjustedAllocatedCents = max(0, $rawCeilingCents);
            $unappliedAdjustmentCents = max(0, -$rawCeilingCents);

            $actualSpentCents = $existingBudget instanceof CategoryBudget
                ? (int) $existingBudget->expenses->sum('amount_cents')
                : 0;
            $hasResolvedShock = $existingBudget instanceof CategoryBudget
                && $existingBudget->shockAbsorberLogs->isNotEmpty();

            CategoryBudget::query()->updateOrCreate(
                [
                    'salary_income_id' => $salaryIncome->id,
                    'category_name' => $categoryName,
                ],
                [
                    'base_allocated_cents' => $target['base'],
                    'adjusted_allocated_cents' => $adjustedAllocatedCents,
                    'actual_spent_cents' => $actualSpentCents,
                    'unapplied_adjustment_cents' => $unappliedAdjustmentCents,
                    'is_retired' => $target['retired'],
                    'status' => CategoryBudget::statusForAmounts($actualSpentCents, $adjustedAllocatedCents, $hasResolvedShock),
                ],
            );

            $unapplied = $adjustments->where('is_applied', false);

            if ($unapplied->isNotEmpty()) {
                PendingBudgetAdjustment::query()
                    ->whereKey($unapplied->modelKeys())
                    ->update(['is_applied' => true]);
            }
        }
    }

    /**
     * An orphaned category can be dropped only when nothing hangs off it: no expenses, no shock
     * logs of its own, and no absorb resolution in the month that drew from it.
     *
     * @param  Collection<string, CategoryBudget>  $existingBudgets
     */
    private function isRemovableOrphan(CategoryBudget $budget, Collection $existingBudgets): bool
    {
        if ($budget->expenses->isNotEmpty() || $budget->shockAbsorberLogs->isNotEmpty()) {
            return false;
        }

        return ! $existingBudgets
            ->flatMap(fn (CategoryBudget $other) => $other->shockAbsorberLogs)
            ->contains(fn (ShockAbsorberLog $log): bool => $log->resolution_strategy === ResolutionStrategy::ABSORB_SAVINGS
                && ($log->parameters_json['source_category'] ?? null) === $budget->category_name);
    }

    private function resolvedPaydayDate(string $monthYear, ?string $paydayDate): string
    {
        if (is_string($paydayDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paydayDate) === 1) {
            return $paydayDate;
        }

        $setting = SalarySetting::query()->first();

        return $this->calculatePaydayDate(
            $monthYear,
            $setting instanceof SalarySetting ? $setting->payday_day : 26,
            $setting instanceof SalarySetting ? $setting->weekend_rule : 'SAT_BEFORE_SUN_AFTER',
        );
    }

    private function baseSalaryCents(SalaryIncome $salaryIncome): int
    {
        return $salaryIncome->base_salary_cents > 0
            ? $salaryIncome->base_salary_cents
            : $salaryIncome->net_amount_cents;
    }

    /**
     * @param  array<int, mixed>  $rules
     * @return array<string, int>
     */
    private function baselinesFor(int $netAmountCents, array $rules): array
    {
        if ($rules === [] || ! array_is_list($rules)) {
            throw new InvalidArgumentException('Allocation rules must be a list of category percentages.');
        }

        $allocatedByCategory = [];
        $percentageTotal = 0;
        $priorityOneCategory = null;

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                throw new InvalidArgumentException('Each allocation rule must be an array.');
            }

            $categoryName = $this->categoryName($rule);
            $percentage = $this->integerField($rule, 'percentage');
            $priority = $this->integerField($rule, 'priority');

            if (array_key_exists($categoryName, $allocatedByCategory)) {
                throw new InvalidArgumentException("Allocation rules include duplicate category [{$categoryName}].");
            }

            // Integer floor division is the cent-safe form of floor(amount * percentage / 100).
            $allocatedByCategory[$categoryName] = intdiv($netAmountCents * $percentage, 100);
            $percentageTotal += $percentage;

            if ($priority === 1 && $priorityOneCategory === null) {
                $priorityOneCategory = $categoryName;
            }
        }

        if ($percentageTotal !== 100) {
            throw new InvalidArgumentException('Allocation rule percentages must sum to 100.');
        }

        if ($priorityOneCategory === null) {
            throw new InvalidArgumentException('Allocation rules must include a category with priority 1.');
        }

        $remainder = $netAmountCents - (int) array_sum($allocatedByCategory);
        $allocatedByCategory[$priorityOneCategory] += $remainder;

        return $allocatedByCategory;
    }

    /**
     * Net ceiling change from this month's shock resolutions: deficits this category had
     * covered, minus amounts other categories absorbed out of it.
     *
     * @param  Collection<string, CategoryBudget>  $existingBudgets
     */
    private function shockCeilingDeltaCents(?CategoryBudget $existingBudget, string $categoryName, Collection $existingBudgets): int
    {
        $raisedCents = $existingBudget instanceof CategoryBudget
            ? (int) $existingBudget->shockAbsorberLogs->sum('deficit_cents')
            : 0;

        $absorbedAwayCents = (int) $existingBudgets
            ->flatMap(fn (CategoryBudget $budget) => $budget->shockAbsorberLogs)
            ->filter(function (ShockAbsorberLog $log) use ($categoryName): bool {
                if ($log->resolution_strategy !== ResolutionStrategy::ABSORB_SAVINGS) {
                    return false;
                }

                $sourceCategory = $log->parameters_json['source_category'] ?? null;

                return $sourceCategory === $categoryName;
            })
            ->sum('deficit_cents');

        return $raisedCents - $absorbedAwayCents;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function categoryName(array $rule): string
    {
        $categoryName = $rule['category_name'] ?? $rule['category'] ?? null;

        if (! is_string($categoryName) || $categoryName === '') {
            throw new InvalidArgumentException('Each allocation rule must include a category_name.');
        }

        return $categoryName;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function integerField(array $rule, string $key): int
    {
        $value = $rule[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException("Each allocation rule must include an integer {$key}.");
    }
}
