<?php

declare(strict_types=1);

namespace App\Enums;

enum BudgetStatus: string
{
    case BALANCED = 'BALANCED';
    case SURPLUS = 'SURPLUS';
    case DEFICIT = 'DEFICIT';
    case RESOLVED_DEFICIT = 'RESOLVED_DEFICIT';
}
