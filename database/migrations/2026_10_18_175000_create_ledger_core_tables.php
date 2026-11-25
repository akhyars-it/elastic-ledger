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
        Schema::create('allocation_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(false)->index();
            $table->json('rules_json');
            $table->timestamps();
        });

        Schema::create('salary_incomes', function (Blueprint $table) {
            $table->id();
            $table->string('month_year')->unique();
            $table->unsignedBigInteger('net_amount_cents');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('category_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_income_id')->constrained('salary_incomes')->cascadeOnDelete();
            $table->string('category_name');
            $table->unsignedBigInteger('base_allocated_cents');
            $table->unsignedBigInteger('adjusted_allocated_cents');
            $table->unsignedBigInteger('actual_spent_cents')->default(0);
            $table->string('status')->default('BALANCED');
            $table->timestamps();

            $table->unique(['salary_income_id', 'category_name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_budget_id')->constrained('category_budgets')->cascadeOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->string('description');
            $table->date('expense_date');
            $table->boolean('is_shock')->default(false);
            $table->timestamps();
        });

        Schema::create('shock_absorber_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_budget_id')->constrained('category_budgets')->cascadeOnDelete();
            $table->unsignedBigInteger('deficit_cents');
            $table->string('resolution_strategy');
            $table->json('parameters_json')->nullable();
            $table->timestamps();
        });

        Schema::create('pending_budget_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shock_absorber_log_id')->constrained('shock_absorber_logs')->cascadeOnDelete();
            $table->string('target_month_year')->index();
            $table->string('category_name');
            $table->bigInteger('delta_cents');
            $table->boolean('is_applied')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pending_budget_adjustments');
        Schema::dropIfExists('shock_absorber_logs');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('category_budgets');
        Schema::dropIfExists('salary_incomes');
        Schema::dropIfExists('allocation_rules');
    }
};
