<?php

use App\Services\ParentSms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * The school wants the parents of students cleared before the "cleared to
 * report" SMS was switched on to be texted too. The update that added it
 * marked them all as told: those whose parent got no SMS saying so (a
 * "cleared" SMS, an admission SMS or a receipt that said the student may
 * report) are marked not told again, and ParentSms::tellClearedIfDue texts
 * them a few at a time.
 */
return new class extends Migration
{
    public function up(): void
    {
        $count = ParentSms::untellStudentsNotTexted();
        Log::info('Cleared to report: students whose parents are still to be texted', ['count' => $count]);
    }

    public function down(): void
    {
        // Nothing to undo: who was told is kept on students.cleared_told_for_year.
    }
};
