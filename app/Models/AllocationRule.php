<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllocationRule extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'is_active',
        'rules_json',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'rules_json' => 'array',
        ];
    }

    /**
     * Category names in this rule, ordered by priority.
     *
     * @return list<string>
     */
    public function categoryNames(): array
    {
        $entries = is_array($this->rules_json) ? $this->rules_json : [];

        return collect($entries)
            ->filter(fn (mixed $entry): bool => is_array($entry))
            ->sortBy(fn (array $entry): int => (int) ($entry['priority'] ?? PHP_INT_MAX))
            ->map(fn (array $entry): mixed => $entry['category_name'] ?? $entry['category'] ?? null)
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->values()
            ->all();
    }

    /**
     * Category names in the active rule, or an empty list when no rule is active.
     *
     * @return list<string>
     */
    public static function activeCategoryNames(): array
    {
        return static::query()->where('is_active', true)->first()?->categoryNames() ?? [];
    }
}
