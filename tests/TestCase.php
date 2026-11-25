<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // The seed_default_allocation_rules migration gives fresh installs three rules. Tests
        // define exactly the rules they need, so start each one from an empty rules table.
        if (isset(class_uses_recursive(static::class)[RefreshDatabase::class])) {
            DB::table('allocation_rules')->delete();
        }
    }
}
