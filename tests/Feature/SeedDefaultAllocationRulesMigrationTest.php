<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AllocationRule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeedDefaultAllocationRulesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_install_gets_the_three_default_rules_with_balanced_active(): void
    {
        $this->migration()->up();

        $this->assertSame(
            ['Balanced 50/20/15/15', 'Aggressive Savings', 'Vehicle & Maintenance Heavy'],
            AllocationRule::query()->orderBy('id')->pluck('name')->all(),
        );
        $this->assertSame(['Balanced 50/20/15/15'], AllocationRule::query()->where('is_active', true)->pluck('name')->all());
        $this->assertSame(
            ['Fixed Needs', 'Savings', 'Vehicle', 'Wants'],
            AllocationRule::query()->where('is_active', true)->firstOrFail()->categoryNames(),
        );
    }

    public function test_existing_rules_are_left_untouched(): void
    {
        $custom = AllocationRule::query()->create([
            'name' => 'My own split',
            'is_active' => true,
            'rules_json' => [['category_name' => 'Everything', 'percentage' => 100, 'priority' => 1]],
        ]);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame([$custom->id], AllocationRule::query()->pluck('id')->all());
        $this->assertSame('My own split', $custom->refresh()->name);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_25_181325_seed_default_allocation_rules.php');
    }
}
