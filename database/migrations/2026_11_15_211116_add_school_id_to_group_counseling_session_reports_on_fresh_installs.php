<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026_09_18_000001 adds school_id to group_counseling_session_reports, but on
 * a fresh database it runs before the table is created (2026_11_15_211114),
 * so it now skips there and this migration adds the column instead. On
 * databases where 2026_09_18_000001 already added it, this is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('group_counseling_session_reports', 'school_id')) {
            return;
        }

        Schema::table('group_counseling_session_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('school_id')->nullable()->after('id');
            $table->index('school_id');
        });
    }

    public function down(): void
    {
        // Intentionally empty: the column belongs to 2026_09_18_000001 on
        // databases where it already existed, and rolling this back must not
        // drop it there.
    }
};
