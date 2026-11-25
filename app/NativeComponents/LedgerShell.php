<?php

declare(strict_types=1);

namespace App\NativeComponents;

use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/**
 * The app's only native screen: a full-screen, PHP-backed WebView that loads the existing
 * Inertia/Vue dashboard. The ledger UI stays identical to the web version.
 */
class LedgerShell extends NativeComponent
{
    public function render(): View
    {
        return view('native.ledger-shell');
    }
}
