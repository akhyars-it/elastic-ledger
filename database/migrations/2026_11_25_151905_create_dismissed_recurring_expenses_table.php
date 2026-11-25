<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dismissed_recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_income_id')->constrained('salary_incomes')->cascadeOnDelete();
            $table->foreignId('recurring_expense_id')->constrained('recurring_expenses')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['salary_income_id', 'recurring_expense_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dismissed_recurring_expenses');
    }
};
