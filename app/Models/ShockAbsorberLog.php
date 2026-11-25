<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ResolutionStrategy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShockAbsorberLog extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'category_budget_id',
        'deficit_cents',
        'resolution_strategy',
        'parameters_json',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deficit_cents' => 'integer',
            'resolution_strategy' => ResolutionStrategy::class,
            'parameters_json' => 'array',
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
     * @return HasMany<PendingBudgetAdjustment, $this>
     */
    public function pendingBudgetAdjustments(): HasMany
    {
        return $this->hasMany(PendingBudgetAdjustment::class);
    }
}
