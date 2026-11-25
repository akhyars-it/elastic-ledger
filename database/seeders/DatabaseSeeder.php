<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AllocationRule;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (! User::query()->where('email', 'test@example.com')->exists()) {
            User::factory()->create([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
        }

        $this->seedAllocationRules();
        $this->call(DemoLedgerSeeder::class);
    }

    private function seedAllocationRules(): void
    {
        AllocationRule::query()->updateOrCreate(
            ['name' => 'Balanced 50/20/15/15'],
            [
                'is_active' => true,
                'rules_json' => [
                    ['category_name' => 'Fixed Needs', 'percentage' => 50, 'priority' => 1],
                    ['category_name' => 'Savings', 'percentage' => 20, 'priority' => 2],
                    ['category_name' => 'Vehicle', 'percentage' => 15, 'priority' => 3],
                    ['category_name' => 'Wants', 'percentage' => 15, 'priority' => 4],
                ],
            ],
        );

        AllocationRule::query()->updateOrCreate(
            ['name' => 'Aggressive Savings'],
            [
                'is_active' => false,
                'rules_json' => [
                    ['category_name' => 'Fixed Needs', 'percentage' => 45, 'priority' => 1],
                    ['category_name' => 'Savings', 'percentage' => 35, 'priority' => 2],
                    ['category_name' => 'Vehicle', 'percentage' => 10, 'priority' => 3],
                    ['category_name' => 'Wants', 'percentage' => 10, 'priority' => 4],
                ],
            ],
        );

        AllocationRule::query()->updateOrCreate(
            ['name' => 'Vehicle & Maintenance Heavy'],
            [
                'is_active' => false,
                'rules_json' => [
                    ['category_name' => 'Fixed Needs', 'percentage' => 45, 'priority' => 1],
                    ['category_name' => 'Vehicle', 'percentage' => 25, 'priority' => 2],
                    ['category_name' => 'Savings', 'percentage' => 15, 'priority' => 3],
                    ['category_name' => 'Wants', 'percentage' => 15, 'priority' => 4],
                ],
            ],
        );
    }
}
