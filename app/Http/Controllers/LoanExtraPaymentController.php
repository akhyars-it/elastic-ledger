<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreLoanExtraPaymentRequest;
use App\Models\Loan;
use App\Models\LoanExtraPayment;
use App\Services\LoanService;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

class LoanExtraPaymentController extends Controller
{
    public function store(StoreLoanExtraPaymentRequest $request, Loan $loan, LoanService $loanService): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $loanService->recordExtraPayment($loan, [
                'amount_cents' => (int) $validated['amount_cents'],
                'payment_date' => (string) $validated['payment_date'],
                'deduct_from_budget' => (bool) $validated['deduct_from_budget'],
                'category_name' => $validated['category_name'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['extra_payment' => $exception->getMessage()]);
        }

        return back()->with('success', 'Extra payment recorded for '.$loan->name.'.');
    }

    public function destroy(LoanExtraPayment $extraPayment, LoanService $loanService): RedirectResponse
    {
        $loanService->deleteExtraPayment($extraPayment);

        return back()->with('success', 'Extra payment removed. The loan schedule was restored.');
    }
}
