<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendingBudgetAdjustment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'shock_absorber_log_id',
        'target_month_year',
        'category_name',
        'delta_cents',
        'is_applied',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'delta_cents' => 'integer',
            'is_applied' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ShockAbsorberLog, $this>
     */
    public function shockAbsorberLog(): BelongsTo
    {
        return $this->belongsTo(ShockAbsorberLog::class);
    }
}
