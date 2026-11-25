<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdditionalIncome extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'salary_income_id',
        'amount_cents',
        'description',
        'received_date',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'received_date' => 'date:Y-m-d',
        ];
    }

    /**
     * @return BelongsTo<SalaryIncome, $this>
     */
    public function salaryIncome(): BelongsTo
    {
        return $this->belongsTo(SalaryIncome::class);
    }
}
