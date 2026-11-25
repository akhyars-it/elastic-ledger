<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives a fresh install (such as a newly installed APK) the default allocation rules, so the
 * first salary can be allocated without running seeders. An existing ledger already has rules
 * and is left untouched.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::table('allocation_rules')->exists()) {
            return;
        }

        $now = now();

        DB::table('allocation_rules')->insert(array_map(
            fn (array $rule): array => [
                'name' => $rule['name'],
                'is_active' => $rule['is_active'],
                'rules_json' => json_encode($rule['rules_json'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                [
                    'name' => 'Balanced 50/20/15/15',
                    'is_active' => true,
                    'rules_json' => [
                        ['category_name' => 'Fixed Needs', 'percentage' => 50, 'priority' => 1],
                        ['category_name' => 'Savings', 'percentage' => 20, 'priority' => 2],
                        ['category_name' => 'Vehicle', 'percentage' => 15, 'priority' => 3],
                        ['category_name' => 'Wants', 'percentage' => 15, 'priority' => 4],
                    ],
                ],
                [
                    'name' => 'Aggressive Savings',
                    'is_active' => false,
                    'rules_json' => [
                        ['category_name' => 'Fixed Needs', 'percentage' => 45, 'priority' => 1],
                        ['category_name' => 'Savings', 'percentage' => 35, 'priority' => 2],
                        ['category_name' => 'Vehicle', 'percentage' => 10, 'priority' => 3],
                        ['category_name' => 'Wants', 'percentage' => 10, 'priority' => 4],
                    ],
                ],
                [
                    'name' => 'Vehicle & Maintenance Heavy',
                    'is_active' => false,
                    'rules_json' => [
                        ['category_name' => 'Fixed Needs', 'percentage' => 45, 'priority' => 1],
                        ['category_name' => 'Vehicle', 'percentage' => 25, 'priority' => 2],
                        ['category_name' => 'Savings', 'percentage' => 15, 'priority' => 3],
                        ['category_name' => 'Wants', 'percentage' => 15, 'priority' => 4],
                    ],
                ],
            ],
        ));
    }

    /**
     * Reverse the migrations.
     *
     * Intentionally a no-op: these rules may be in use by allocated months, so rolling back must
     * never delete them.
     */
    public function down(): void
    {
        //
    }
};
