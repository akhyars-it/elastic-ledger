<?php

declare(strict_types=1);

use App\NativeComponents\LedgerShell;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Native screens
|--------------------------------------------------------------------------
|
| NativePHP loads this file itself, and only inside the native runtime (and
| tests), so these routes never exist in the normal web app. The APK starts
| at NATIVEPHP_START_URL (/mobile), which opens the WebView shell.
|
*/

Route::native('/mobile', LedgerShell::class)->name('mobile');
