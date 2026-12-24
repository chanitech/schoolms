<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The year whose "cleared to report" SMS the parent got (ParentSms::tellCleared
 * or the payment receipt), so it goes once per year. Students already cleared
 * count as told: their receipt said so, and switching the SMS on must not
 * text old news.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->unsignedSmallInteger('cleared_told_for_year')->nullable()->after('cleared_at');
        });

        DB::table('students')->whereNotNull('cleared_for_year')->update(['cleared_told_for_year' => DB::raw('cleared_for_year')]);
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('cleared_told_for_year');
        });
    }
};
