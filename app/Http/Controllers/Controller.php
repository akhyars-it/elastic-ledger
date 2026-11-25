<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AllocationRule;
use App\Models\SalarySetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

abstract class Controller
{
    /**
     * Turn an allocation failure into a validation error on the dashboard instead of a 404/500 page.
     *
     * @param  ModelNotFoundException<Model>|InvalidArgumentException  $exception
     */
    protected function allocationFailed(ModelNotFoundException|InvalidArgumentException $exception): RedirectResponse
    {
        $message = $exception instanceof ModelNotFoundException
            ? match ($exception->getModel()) {
                AllocationRule::class => 'No allocation rule is active. Activate a rule before allocating a salary.',
                SalarySetting::class => 'Save your default salary settings before auto-allocating.',
                default => 'The record needed for this allocation could not be found.',
            }
        : $exception->getMessage();

        return back()->withErrors(['allocation' => $message]);
    }
}
