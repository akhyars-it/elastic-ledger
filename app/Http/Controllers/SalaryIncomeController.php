<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AutoAllocateSalaryRequest;
use App\Http\Requests\StoreSalaryIncomeRequest;
use App\Models\SalaryIncome;
use App\Models\SalarySetting;
use App\Services\SalaryAllocationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

class SalaryIncomeController extends Controller
{
    public function store(StoreSalaryIncomeRequest $request, SalaryAllocationService $service): RedirectResponse
    {
        $validated = $request->validated();
        $monthYear = (string) $validated['month_year'];
        $notes = $validated['notes'] ?? null;

        try {
            $service->allocateMonthlySalary(
                $monthYear,
                (int) $validated['net_amount_cents'],
                is_string($notes) ? $notes : null,
            );
        } catch (ModelNotFoundException|InvalidArgumentException $exception) {
            return $this->allocationFailed($exception);
        }

        return redirect()
            ->route('dashboard', ['month' => $monthYear])
            ->with('success', 'Salary allocated for '.$monthYear.'.');
    }

    public function autoAllocate(AutoAllocateSalaryRequest $request, SalaryAllocationService $service): RedirectResponse
    {
        $monthYear = (string) $request->validated('month_year');

        try {
            $setting = SalarySetting::query()->firstOrFail();

            $service->allocateMonthlySalary(
                $monthYear,
                $setting->default_net_amount_cents,
                $setting->default_notes,
                $service->calculatePaydayDate($monthYear, $setting->payday_day, $setting->weekend_rule),
            );
        } catch (ModelNotFoundException|InvalidArgumentException $exception) {
            return $this->allocationFailed($exception);
        }

        return redirect()
            ->route('dashboard', ['month' => $monthYear])
            ->with('success', 'Salary allocated for '.$monthYear.'.');
    }

    public function destroy(SalaryIncome $salaryIncome, SalaryAllocationService $service): RedirectResponse
    {
        $monthYear = $salaryIncome->month_year;

        $service->deleteMonth($salaryIncome);

        return redirect()
            ->route('dashboard', ['month' => $monthYear])
            ->with('success', 'Ledger for '.$monthYear.' was deleted.');
    }
}
