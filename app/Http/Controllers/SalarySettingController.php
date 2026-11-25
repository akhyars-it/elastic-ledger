<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSalarySettingRequest;
use App\Models\SalarySetting;
use App\Services\SalaryAllocationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SalarySettingController extends Controller
{
    public function update(UpdateSalarySettingRequest $request, SalaryAllocationService $salaryAllocationService): RedirectResponse
    {
        $validated = $request->validated();
        $applyToMonth = $validated['apply_to_month'] ?? null;
        $applyToMonth = is_string($applyToMonth) && $applyToMonth !== '' ? $applyToMonth : null;
        $notes = $validated['default_notes'] ?? null;

        try {
            DB::transaction(function () use ($validated, $notes, $applyToMonth, $salaryAllocationService): void {
                $setting = SalarySetting::query()->first() ?? new SalarySetting;
                $setting->fill([
                    'default_net_amount_cents' => (int) $validated['default_net_amount_cents'],
                    'payday_day' => (int) $validated['payday_day'],
                    'weekend_rule' => (string) $validated['weekend_rule'],
                    'default_notes' => is_string($notes) && $notes !== '' ? $notes : null,
                ]);
                $setting->save();

                if ($applyToMonth !== null) {
                    $salaryAllocationService->allocateMonthlySalary(
                        $applyToMonth,
                        $setting->default_net_amount_cents,
                        $setting->default_notes,
                        $salaryAllocationService->calculatePaydayDate(
                            $applyToMonth,
                            $setting->payday_day,
                            $setting->weekend_rule,
                        ),
                    );
                }
            });
        } catch (ModelNotFoundException|InvalidArgumentException $exception) {
            return $this->allocationFailed($exception);
        }

        return back()->with('success', 'Salary settings saved.');
    }
}
