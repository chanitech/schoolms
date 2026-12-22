<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A student is cleared to report for a year once their first-term fees of
 * that year, and any debt from earlier years, are paid
 * (App\Services\FirstTermClearance). Form One registrations are admitted
 * at that moment; everyone else is marked cleared here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->unsignedSmallInteger('cleared_for_year')->nullable()->after('registration');
            $table->timestamp('cleared_at')->nullable()->after('cleared_for_year');
            $table->index(['school_id', 'cleared_for_year']);
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'cleared_for_year']);
            $table->dropColumn(['cleared_for_year', 'cleared_at']);
        });
    }
};
