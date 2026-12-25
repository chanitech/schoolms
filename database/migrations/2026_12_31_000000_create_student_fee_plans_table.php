<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fees a continuing student's parent chose on the school website for a
 * year: the first term only, or the whole year (App\Services\FeePlans).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_fee_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->index();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('plan', 10);   // term1 | annual
            $table->timestamps();
            $table->unique(['student_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_fee_plans');
    }
};
