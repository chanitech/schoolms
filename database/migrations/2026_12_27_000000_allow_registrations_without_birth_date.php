<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school website's first Form One bills did not ask for the date of
 * birth, so a registration moved from the website can arrive without one.
 * The school adds it when admitting the student (FormOneRegistrationController::admit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->date('date_of_birth')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left nullable: a registration without a birth date may exist by now.
    }
};
