<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Class bills name their academic year (bills.academic_session_id, made with
 * the table but never filled in). A bill made before this gets the session
 * most of its students are in: the year-end promotion moves students into the
 * new session, so bills made after it get the new year.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('bills', 'academic_session_id')) {
            Schema::table('bills', function (Blueprint $table) {
                $table->foreignId('academic_session_id')->nullable()->after('class_id')
                    ->constrained('academic_sessions')->nullOnDelete();
            });
        }

        $bills = DB::table('bills')->whereNull('academic_session_id')->pluck('id');

        foreach ($bills as $billId) {
            $sessionId = DB::table('student_bills')
                ->join('students', 'students.id', '=', 'student_bills.student_id')
                ->where('student_bills.bill_id', $billId)
                ->whereNotNull('students.academic_session_id')
                ->groupBy('students.academic_session_id')
                ->orderByRaw('COUNT(*) DESC')
                ->value('students.academic_session_id');

            if ($sessionId) {
                DB::table('bills')->where('id', $billId)->update(['academic_session_id' => $sessionId]);
            }
        }
    }

    public function down(): void
    {
        // The column came with the bills table; the years filled in are kept.
    }
};
