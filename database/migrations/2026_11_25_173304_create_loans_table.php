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
        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category_name');
            $table->unsignedBigInteger('principal_cents');
            $table->string('calculation_mode');
            $table->unsignedInteger('interest_rate_bps')->nullable();
            $table->unsignedBigInteger('monthly_payment_cents');
            $table->unsignedBigInteger('final_payment_cents');
            $table->unsignedBigInteger('total_payable_cents');
            $table->unsignedSmallInteger('term_months');
            $table->string('start_month_year');
            $table->unsignedTinyInteger('day_of_month')->default(1);
            $table->boolean('is_active')->default(true)->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('loans');
    }
};
