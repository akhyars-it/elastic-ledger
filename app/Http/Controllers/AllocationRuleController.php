<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SwitchAllocationRuleRequest;
use App\Models\AllocationRule;
use App\Models\SalaryIncome;
use App\Services\SalaryAllocationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AllocationRuleController extends Controller
{
    public function activate(SwitchAllocationRuleRequest $request, SalaryAllocationService $salaryAllocationService): RedirectResponse
    {
        $allocationRuleId = (int) $request->validated('allocation_rule_id');
        $monthYear = $request->validated('month_year');
        $monthYear = is_string($monthYear) && $monthYear !== '' ? $monthYear : null;

        try {
            DB::transaction(function () use ($allocationRuleId, $monthYear, $salaryAllocationService): void {
                AllocationRule::query()->update(['is_active' => false]);
                AllocationRule::query()->whereKey($allocationRuleId)->update(['is_active' => true]);

                $salaryIncome = $this->salaryToRecalculate($monthYear);

                if ($salaryIncome instanceof SalaryIncome) {
                    $salaryAllocationService->reallocate($salaryIncome);
                }
            });
        } catch (ModelNotFoundException|InvalidArgumentException $exception) {
            return $this->allocationFailed($exception);
        }

        return back()->with('success', 'Allocation rule activated.');
    }

    private function salaryToRecalculate(?string $monthYear): ?SalaryIncome
    {
        if ($monthYear !== null) {
            return SalaryIncome::query()->where('month_year', $monthYear)->first();
        }

        return SalaryIncome::query()->orderByDesc('month_year')->first();
    }
}
