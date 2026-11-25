<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Native\Mobile\UI\NativeUIServiceProvider;

/**
 * NativePHP reads this class by name (it does not need registering in bootstrap/providers.php)
 * to decide which native plugins are compiled into mobile builds.
 */
class NativeServiceProvider extends ServiceProvider
{
    /**
     * The NativePHP plugins to enable.
     *
     * Only plugins listed here will be compiled into your native builds.
     * This is a security measure to prevent transitive dependencies from
     * automatically registering plugins without your explicit consent.
     *
     * @return array<int, class-string<ServiceProvider>>
     */
    public function plugins(): array
    {
        return [
            NativeUIServiceProvider::class,
        ];
    }
}
