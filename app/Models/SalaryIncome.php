<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalaryIncome extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'month_year',
        'net_amount_cents',
        'base_salary_cents',
        'additional_income_cents',
        'payday_date',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'net_amount_cents' => 'integer',
            'base_salary_cents' => 'integer',
            'additional_income_cents' => 'integer',
            'payday_date' => 'date:Y-m-d',
        ];
    }

    /**
     * @return HasMany<CategoryBudget, $this>
     */
    public function categoryBudgets(): HasMany
    {
        return $this->hasMany(CategoryBudget::class);
    }

    /**
     * @return HasMany<AdditionalIncome, $this>
     */
    public function additionalIncomes(): HasMany
    {
        return $this->hasMany(AdditionalIncome::class);
    }
}
