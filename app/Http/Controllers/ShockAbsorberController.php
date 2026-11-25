<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ResolutionStrategy;
use App\Http\Requests\ResolveDeficitRequest;
use App\Models\CategoryBudget;
use App\Models\ShockAbsorberLog;
use App\Services\ShockAbsorberService;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;
use RuntimeException;

class ShockAbsorberController extends Controller
{
    public function store(ResolveDeficitRequest $request, ShockAbsorberService $service): RedirectResponse
    {
        $validated = $request->validated();
        $categoryBudget = CategoryBudget::query()->findOrFail($validated['category_budget_id']);
        $strategy = ResolutionStrategy::from((string) $validated['resolution_strategy']);

        $parameters = [];

        if (array_key_exists('months', $validated) && $validated['months'] !== null) {
            $parameters['months'] = (int) $validated['months'];
        }

        if (is_string($validated['source_category'] ?? null) && $validated['source_category'] !== '') {
            $parameters['source_category'] = $validated['source_category'];
        }

        try {
            $service->resolveDeficit($categoryBudget, $strategy, $parameters);
        } catch (RuntimeException|InvalidArgumentException $exception) {
            return back()->withErrors(['resolution' => $exception->getMessage()]);
        }

        return back()->with('success', 'Deficit resolved.');
    }

    public function destroy(ShockAbsorberLog $shockAbsorberLog, ShockAbsorberService $service): RedirectResponse
    {
        $service->undoResolution($shockAbsorberLog);

        return back()->with('success', 'Shock resolution undone.');
    }
}
