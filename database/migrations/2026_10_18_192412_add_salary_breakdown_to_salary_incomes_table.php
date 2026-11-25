<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('salary_incomes', function (Blueprint $table) {
            $table->unsignedBigInteger('base_salary_cents')->default(0);
            $table->unsignedBigInteger('additional_income_cents')->default(0);
            $table->date('payday_date')->nullable();
        });

        DB::table('salary_incomes')->update([
            'base_salary_cents' => DB::raw('net_amount_cents'),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('salary_incomes', function (Blueprint $table) {
            $table->dropColumn(['base_salary_cents', 'additional_income_cents', 'payday_date']);
        });
    }
};
