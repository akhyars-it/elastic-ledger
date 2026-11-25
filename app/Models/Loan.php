<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LoanCalculationMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Loan extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'category_name',
        'principal_cents',
        'calculation_mode',
        'interest_rate_bps',
        'monthly_payment_cents',
        'final_payment_cents',
        'total_payable_cents',
        'term_months',
        'start_month_year',
        'day_of_month',
        'is_active',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'principal_cents' => 'integer',
            'calculation_mode' => LoanCalculationMode::class,
            'interest_rate_bps' => 'integer',
            'monthly_payment_cents' => 'integer',
            'final_payment_cents' => 'integer',
            'total_payable_cents' => 'integer',
            'term_months' => 'integer',
            'day_of_month' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<LoanExtraPayment, $this>
     */
    public function extraPayments(): HasMany
    {
        return $this->hasMany(LoanExtraPayment::class);
    }

    /**
     * @return HasMany<Expense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * The month of the last installment on the original (no extra payment) schedule.
     */
    public function originalEndMonthYear(): string
    {
        [$year, $month] = array_map(intval(...), explode('-', $this->start_month_year));
        $monthIndex = ($year * 12) + ($month - 1) + ($this->term_months - 1);

        return sprintf('%04d-%02d', intdiv($monthIndex, 12), ($monthIndex % 12) + 1);
    }
}
