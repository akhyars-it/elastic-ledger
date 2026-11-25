<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Records that a recurring template's auto-logged expense was deleted from a
 * month, so recurring sync never logs it into that month again.
 */
class DismissedRecurringExpense extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'salary_income_id',
        'recurring_expense_id',
    ];

    /**
     * @return BelongsTo<SalaryIncome, $this>
     */
    public function salaryIncome(): BelongsTo
    {
        return $this->belongsTo(SalaryIncome::class);
    }

    /**
     * @return BelongsTo<RecurringExpense, $this>
     */
    public function recurringExpense(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class);
    }
}
