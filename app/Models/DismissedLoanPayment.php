<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Records that a loan's auto-logged installment was deleted from a month, so loan sync never
 * logs it into that month again.
 */
class DismissedLoanPayment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'salary_income_id',
        'loan_id',
    ];

    /**
     * @return BelongsTo<SalaryIncome, $this>
     */
    public function salaryIncome(): BelongsTo
    {
        return $this->belongsTo(SalaryIncome::class);
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }
}
