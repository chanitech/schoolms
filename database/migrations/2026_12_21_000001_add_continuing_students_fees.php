<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Continuing students' fees, shared with the school's website:
 *
 * - students.account_code: the student's code in the school's accounting
 *   system (for example SKAAAB001), from the year-end balances sheet.
 * - students.billing_phones: phone numbers from that sheet. A parent who
 *   opens a student's fees on the website must give one of these, the
 *   student's own phone or the guardian's phone.
 * - student_bills.carried_from_year: marks the "balance brought forward"
 *   row made from the year-end sheet. A debt is a positive total; a credit
 *   (money paid in advance) is a negative total, so it lowers the student's
 *   balance without counting as money received this year.
 * - payments.source / applied / payer_*: payments that parents record on
 *   the website. They wait for an accountant (applied = false) and reach the
 *   student's bills only when verified. Staff payments keep applied = true.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'account_code')) {
                $table->string('account_code', 30)->nullable()->index();
            }
            if (! Schema::hasColumn('students', 'billing_phones')) {
                $table->json('billing_phones')->nullable();
            }
        });

        Schema::table('student_bills', function (Blueprint $table) {
            if (! Schema::hasColumn('student_bills', 'carried_from_year')) {
                $table->unsignedSmallInteger('carried_from_year')->nullable()->index();
            }
        });

        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'source')) {
                $table->string('source', 20)->nullable()->index();
            }
            if (! Schema::hasColumn('payments', 'applied')) {
                $table->boolean('applied')->default(true);
            }
            if (! Schema::hasColumn('payments', 'payer_name')) {
                $table->string('payer_name')->nullable();
            }
            if (! Schema::hasColumn('payments', 'payer_phone')) {
                $table->string('payer_phone', 20)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'applied', 'payer_name', 'payer_phone']);
        });
        Schema::table('student_bills', function (Blueprint $table) {
            $table->dropIndex(['carried_from_year']);
            $table->dropColumn('carried_from_year');
        });
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex(['account_code']);
            $table->dropColumn(['account_code', 'billing_phones']);
        });
    }
};
