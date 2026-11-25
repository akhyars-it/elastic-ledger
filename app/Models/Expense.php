<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'category_budget_id',
        'recurring_expense_id',
        'amount_cents',
        'description',
        'expense_date',
        'is_shock',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'recurring_expense_id' => 'integer',
            'expense_date' => 'date:Y-m-d',
            'is_shock' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<CategoryBudget, $this>
     */
    public function categoryBudget(): BelongsTo
    {
        return $this->belongsTo(CategoryBudget::class);
    }

    /**
     * @return BelongsTo<RecurringExpense, $this>
     */
    public function recurringExpense(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class);
    }
}
