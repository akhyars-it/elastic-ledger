<?php

declare(strict_types=1);

namespace App\Enums;

enum LoanCalculationMode: string
{
    /** A known fixed monthly deduction (bank statement, BNPL, EPP). */
    case MONTHLY_AMOUNT = 'monthly_amount';

    /** Flat interest on the original principal, as used by Malaysian hire purchase. */
    case FLAT_RATE = 'flat_rate';

    /** Amortised interest on the outstanding balance, as used by housing loans. */
    case REDUCING_BALANCE = 'reducing_balance';
}
