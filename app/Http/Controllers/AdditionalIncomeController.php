<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreAdditionalIncomeRequest;
use App\Models\AdditionalIncome;
use App\Models\SalaryIncome;
use App\Services\SalaryAllocationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

class AdditionalIncomeController extends Controller
{
    public function store(StoreAdditionalIncomeRequest $request, SalaryAllocationService $salaryAllocationService): RedirectResponse
    {
        $validated = $request->validated();
        $salaryIncome = SalaryIncome::query()->findOrFail($validated['salary_income_id']);

        try {
            $salaryAllocationService->addAdditionalIncome(
                $salaryIncome,
                (int) $validated['amount_cents'],
                (string) $validated['description'],
                (string) $validated['received_date'],
            );
        } catch (ModelNotFoundException|InvalidArgumentException $exception) {
            return $this->allocationFailed($exception);
        }

        return back()->with('success', 'Additional income added.');
    }

    public function destroy(AdditionalIncome $additionalIncome, SalaryAllocationService $salaryAllocationService): RedirectResponse
    {
        try {
            $salaryAllocationService->removeAdditionalIncome($additionalIncome);
        } catch (ModelNotFoundException|InvalidArgumentException $exception) {
            return $this->allocationFailed($exception);
        }

        return back()->with('success', 'Additional income removed.');
    }
}
