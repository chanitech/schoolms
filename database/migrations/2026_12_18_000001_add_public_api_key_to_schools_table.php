<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-school key for the public API that a school's own website calls
 * (students-by-class, guardian-registration). With one key shared by every
 * school, any school's website could read or write another school's data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->string('public_api_key', 64)->nullable()->unique()->after('biometric_api_key');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropUnique(['public_api_key']);
            $table->dropColumn('public_api_key');
        });
    }
};
