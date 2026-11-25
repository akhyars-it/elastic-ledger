<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ResolutionStrategy;
use App\Models\CategoryBudget;
use App\Models\SalaryIncome;
use App\Models\ShockAbsorberLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class ShockAbsorberService
{
    public const int MIN_SPREAD_MONTHS = 2;

    public const int MAX_SPREAD_MONTHS = 12;

    public const int DEFAULT_SPREAD_MONTHS = 3;

    public function __construct(
        private SalaryAllocationService $salaryAllocationService = new SalaryAllocationService,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function resolveDeficit(CategoryBudget $deficitBudget, ResolutionStrategy $strategy, array $parameters = []): ShockAbsorberLog
    {
        return DB::transaction(function () use ($deficitBudget, $strategy, $parameters): ShockAbsorberLog {
            $lockedBudget = CategoryBudget::query()
                ->lockForUpdate()
                ->findOrFail($deficitBudget->getKey());

            $deficitCents = $lockedBudget->unabsorbedDeficitCents();

            if ($deficitCents <= 0) {
                throw new InvalidArgumentException('Category budget has no unabsorbed deficit to resolve.');
            }

            $log = match ($strategy) {
                ResolutionStrategy::ABSORB_SAVINGS => $this->absorbFromCategory($lockedBudget, $deficitCents, $parameters),
                ResolutionStrategy::SPREAD_NEXT_MONTHS => $this->spreadNextMonths(
                    $lockedBudget,
                    $deficitCents,
                    $this->spreadMonths($parameters),
                    $strategy,
                    $parameters,
                ),
                ResolutionStrategy::ROLLOVER_DEFICIT => $this->spreadNextMonths(
                    $lockedBudget,
                    $deficitCents,
                    1,
                    $strategy,
                    $parameters,
                ),
                ResolutionStrategy::MANUAL_ADJUST => $this->manualAdjust($lockedBudget, $deficitCents, $parameters),
            };

            $deficitBudget->setRawAttributes($lockedBudget->getAttributes(), true);

            return $log;
        });
    }

    /**
     * Undo a resolution and resync every month it touched: the deficit month (ceiling and any
     * absorb source) and any allocated future month that its spread had reduced.
     */
    public function undoResolution(ShockAbsorberLog $log): void
    {
        DB::transaction(function () use ($log): void {
            $salaryIncome = SalaryIncome::query()
                ->whereHas('categoryBudgets', fn ($query) => $query->whereKey($log->category_budget_id))
                ->firstOrFail();

            $affectedMonths = $log->pendingBudgetAdjustments()->pluck('target_month_year')->all();

            $log->delete();

            $this->salaryAllocationService->recalculateCeilings($salaryIncome);
            $this->salaryAllocationService->recalculateCeilingsForMonths($affectedMonths);
        });
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function absorbFromCategory(CategoryBudget $deficitBudget, int $deficitCents, array $parameters): ShockAbsorberLog
    {
        $sourceCategory = $parameters['source_category'] ?? null;

        if (! is_string($sourceCategory) || $sourceCategory === '') {
            throw new InvalidArgumentException('Choose a source category to absorb the deficit from.');
        }

        if ($sourceCategory === $deficitBudget->category_name) {
            throw new InvalidArgumentException('A category cannot absorb its own deficit.');
        }

        $sourceBudget = CategoryBudget::query()
            ->where('salary_income_id', $deficitBudget->salary_income_id)
            ->where('category_name', $sourceCategory)
            ->lockForUpdate()
            ->first();

        if ($sourceBudget === null) {
            throw new RuntimeException("Source category [{$sourceCategory}] was not found for this salary income.");
        }

        $availableCents = $sourceBudget->adjusted_allocated_cents - $sourceBudget->actual_spent_cents;

        if ($availableCents < $deficitCents) {
            throw new RuntimeException('Source category does not have enough unspent budget to absorb the deficit.');
        }

        $sourceBudget->adjusted_allocated_cents -= $deficitCents;
        $sourceBudget->syncStatus();
        $sourceBudget->save();

        $this->markDeficitResolved($deficitBudget, $deficitCents);

        $parameters['source_category'] = $sourceCategory;

        return $this->recordLog($deficitBudget, ResolutionStrategy::ABSORB_SAVINGS, $deficitCents, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function spreadMonths(array $parameters): int
    {
        $months = (int) ($parameters['months'] ?? self::DEFAULT_SPREAD_MONTHS);

        if ($months < self::MIN_SPREAD_MONTHS || $months > self::MAX_SPREAD_MONTHS) {
            throw new InvalidArgumentException(sprintf(
                'Spread months must be between %d and %d.',
                self::MIN_SPREAD_MONTHS,
                self::MAX_SPREAD_MONTHS,
            ));
        }

        return $months;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function spreadNextMonths(
        CategoryBudget $deficitBudget,
        int $deficitCents,
        int $months,
        ResolutionStrategy $strategy,
        array $parameters,
    ): ShockAbsorberLog {
        $this->markDeficitResolved($deficitBudget, $deficitCents);

        $parameters['months'] = $months;

        $log = $this->recordLog($deficitBudget, $strategy, $deficitCents, $parameters);

        $perMonthCents = intdiv($deficitCents, $months);
        $remainder = $deficitCents % $months;
        $monthYear = $deficitBudget->salaryIncome()->value('month_year');

        if (! is_string($monthYear)) {
            throw new RuntimeException('Deficit budget is missing its salary income month.');
        }

        $targetMonths = [];

        for ($i = 1; $i <= $months; $i++) {
            $deltaCents = -($perMonthCents + ($i === 1 ? $remainder : 0));
            $targetMonth = $this->futureMonth($monthYear, $i);
            $targetMonths[] = $targetMonth;

            $log->pendingBudgetAdjustments()->create([
                'target_month_year' => $targetMonth,
                'category_name' => $deficitBudget->category_name,
                'delta_cents' => $deltaCents,
                'is_applied' => false,
            ]);
        }

        // Future months that are already allocated take the deduction now instead of waiting
        // for their next reallocation.
        $this->salaryAllocationService->recalculateCeilingsForMonths($targetMonths);

        return $log;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function manualAdjust(CategoryBudget $deficitBudget, int $deficitCents, array $parameters): ShockAbsorberLog
    {
        $this->markDeficitResolved($deficitBudget, $deficitCents);

        return $this->recordLog($deficitBudget, ResolutionStrategy::MANUAL_ADJUST, $deficitCents, $parameters);
    }

    private function markDeficitResolved(CategoryBudget $deficitBudget, int $deficitCents): void
    {
        $deficitBudget->adjusted_allocated_cents += $deficitCents;
        $deficitBudget->status = CategoryBudget::statusForAmounts(
            $deficitBudget->actual_spent_cents,
            $deficitBudget->adjusted_allocated_cents,
            hasResolvedShock: true,
        );
        $deficitBudget->save();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function recordLog(
        CategoryBudget $deficitBudget,
        ResolutionStrategy $strategy,
        int $deficitCents,
        array $parameters,
    ): ShockAbsorberLog {
        return $deficitBudget->shockAbsorberLogs()->create([
            'deficit_cents' => $deficitCents,
            'resolution_strategy' => $strategy,
            'parameters_json' => $parameters,
        ]);
    }

    private function futureMonth(string $monthYear, int $offset): string
    {
        $anchor = CarbonImmutable::createFromFormat('!Y-m', $monthYear);

        if ($anchor === false || $anchor->format('Y-m') !== $monthYear) {
            throw new InvalidArgumentException("Month year [{$monthYear}] is not a valid YYYY-MM value.");
        }

        return $anchor->addMonthsNoOverflow($offset)->format('Y-m');
    }
}
