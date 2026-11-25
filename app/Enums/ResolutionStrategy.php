<?php

declare(strict_types=1);

namespace App\Enums;

enum ResolutionStrategy: string
{
    case ABSORB_SAVINGS = 'ABSORB_SAVINGS';
    case SPREAD_NEXT_MONTHS = 'SPREAD_NEXT_MONTHS';
    case ROLLOVER_DEFICIT = 'ROLLOVER_DEFICIT';
    case MANUAL_ADJUST = 'MANUAL_ADJUST';
}
