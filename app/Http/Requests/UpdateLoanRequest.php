<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * Editing a loan takes the same fields and checks as creating one.
 */
class UpdateLoanRequest extends StoreLoanRequest {}
