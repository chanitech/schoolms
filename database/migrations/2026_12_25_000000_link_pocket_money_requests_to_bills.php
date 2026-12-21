<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pocket money can also be put on the student's account: a "pocket" bill
 * (App\Services\FeeExtras), paid after the fees, the bus and the shop. Money
 * that lands on it becomes a notice for the cashier, linked to that bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pocket_money_requests', 'student_bill_id')) {
            Schema::table('pocket_money_requests', function (Blueprint $table) {
                $table->foreignId('student_bill_id')->nullable()->after('student_id')->constrained('student_bills')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pocket_money_requests', 'student_bill_id')) {
            Schema::table('pocket_money_requests', function (Blueprint $table) {
                $table->dropConstrainedForeignId('student_bill_id');
            });
        }
    }
};
