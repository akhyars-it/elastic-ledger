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
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('loan_id')
                ->nullable()
                ->constrained('loans')
                ->nullOnDelete();
            $table->unsignedSmallInteger('loan_installment_number')->nullable();
            $table->boolean('is_loan_extra_payment')->default(false);

            // One scheduled installment number per loan per budget. Extra payments leave the
            // installment number null, and SQLite treats nulls as distinct, so a month can hold
            // any number of extra payments alongside its single scheduled installment.
            $table->unique(['category_budget_id', 'loan_id', 'loan_installment_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropUnique(['category_budget_id', 'loan_id', 'loan_installment_number']);
            $table->dropConstrainedForeignId('loan_id');
            $table->dropColumn(['loan_installment_number', 'is_loan_extra_payment']);
        });
    }
};
