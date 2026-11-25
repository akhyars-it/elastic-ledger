<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalarySetting extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'default_net_amount_cents',
        'payday_day',
        'weekend_rule',
        'default_notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'default_net_amount_cents' => 'integer',
            'payday_day' => 'integer',
        ];
    }
}
