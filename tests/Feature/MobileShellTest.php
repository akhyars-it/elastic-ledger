<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\NativeComponents\LedgerShell;
use Native\Mobile\Testing\Native;
use Tests\TestCase;

class MobileShellTest extends TestCase
{
    public function test_app_starts_on_the_native_shell_route(): void
    {
        $this->assertSame('/mobile', config('nativephp.start_url'));
        $this->assertSame('/mobile', route('mobile', absolute: false));
    }

    public function test_shell_renders_a_fullscreen_php_webview_of_the_dashboard(): void
    {
        Native::visit('/mobile')
            ->assertScreen(LedgerShell::class)
            ->assertElement('webview', fn (array $node): bool => ($node['props']['php'] ?? null) === true
                && ($node['props']['src'] ?? null) === '/dashboard'
                && ($node['props']['fullscreen'] ?? null) === true);
    }

    public function test_android_build_targets_api_26_to_36(): void
    {
        $this->assertSame(26, (int) config('nativephp.android.min_sdk'));
        $this->assertSame(36, (int) config('nativephp.android.compile_sdk'));
        $this->assertSame(36, (int) config('nativephp.android.target_sdk'));
        // The ID itself comes from NATIVEPHP_APP_ID and may differ per machine; it must be a valid Android application ID.
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', config('nativephp.app_id'));
    }
}
