<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BudgetStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CategoryBudget extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'salary_income_id',
        'category_name',
        'base_allocated_cents',
        'adjusted_allocated_cents',
        'actual_spent_cents',
        'unapplied_adjustment_cents',
        'is_retired',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_allocated_cents' => 'integer',
            'adjusted_allocated_cents' => 'integer',
            'actual_spent_cents' => 'integer',
            'unapplied_adjustment_cents' => 'integer',
            'is_retired' => 'boolean',
            'status' => BudgetStatus::class,
        ];
    }

    /**
     * @return BelongsTo<SalaryIncome, $this>
     */
    public function salaryIncome(): BelongsTo
    {
        return $this->belongsTo(SalaryIncome::class);
    }

    /**
     * @return HasMany<Expense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * @return HasMany<ShockAbsorberLog, $this>
     */
    public function shockAbsorberLogs(): HasMany
    {
        return $this->hasMany(ShockAbsorberLog::class);
    }

    public function unabsorbedDeficitCents(): int
    {
        return (int) max(0, $this->actual_spent_cents - $this->adjusted_allocated_cents);
    }

    /**
     * The single source of truth for a budget's status.
     *
     * Spending above the ceiling is a DEFICIT. A budget whose ceiling was raised by a
     * shock resolution and is no longer over is RESOLVED_DEFICIT. Otherwise a budget with
     * some spending below its ceiling is SURPLUS, and an untouched or exactly spent
     * budget is BALANCED.
     */
    public static function statusForAmounts(int $actualSpentCents, int $adjustedAllocatedCents, bool $hasResolvedShock = false): BudgetStatus
    {
        if ($actualSpentCents > $adjustedAllocatedCents) {
            return BudgetStatus::DEFICIT;
        }

        if ($hasResolvedShock) {
            return BudgetStatus::RESOLVED_DEFICIT;
        }

        if ($actualSpentCents > 0 && $actualSpentCents < $adjustedAllocatedCents) {
            return BudgetStatus::SURPLUS;
        }

        return BudgetStatus::BALANCED;
    }

    /**
     * Recompute and assign this budget's status from its current amounts and shock logs.
     */
    public function syncStatus(): void
    {
        $this->status = self::statusForAmounts(
            $this->actual_spent_cents,
            $this->adjusted_allocated_cents,
            $this->shockAbsorberLogs()->exists(),
        );
    }
}
