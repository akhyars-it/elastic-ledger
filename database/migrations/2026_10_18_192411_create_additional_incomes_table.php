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
        Schema::create('additional_incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_income_id')->constrained('salary_incomes')->cascadeOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->string('description');
            $table->date('received_date');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('additional_incomes');
    }
};
