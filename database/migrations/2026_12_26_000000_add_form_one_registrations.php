<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Form One registrations from the school website (App\Services\FormOneRegistrations):
 *
 * - a registered student (status "registered") has no admission number and
 *   no class until the school admits them; Student's "admitted" scope keeps
 *   them out of class lists, counts, attendance and results;
 * - students.registration keeps the joining form's details, and
 *   form_one_reference the website's bill reference;
 * - bills.for_new_students marks Form One fees for an intake year: they go to
 *   the year's registrations, not to the students already in the class;
 *   bills.term (1 or 2) lets parents pay the first term only;
 * - payments.slip_url links to the bank slip a parent uploaded on the
 *   website, and external_id is the website's own payment number, so moving
 *   old payments over twice never copies one twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('admission_no')->nullable()->change();
            $table->enum('status', ['active', 'inactive', 'graduated', 'suspended', 'registered'])->default('active')->change();
            $table->string('form_one_reference', 40)->nullable()->after('admission_no');
            $table->json('registration')->nullable()->after('billing_phones');
            $table->index(['school_id', 'form_one_reference']);
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->boolean('for_new_students')->default(false)->after('academic_session_id');
            $table->unsignedTinyInteger('term')->nullable()->after('for_new_students');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('slip_url', 500)->nullable();
            $table->string('external_id', 60)->nullable();
            $table->index(['school_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'external_id']);
            $table->dropColumn(['slip_url', 'external_id']);
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->dropColumn(['for_new_students', 'term']);
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'form_one_reference']);
            $table->dropColumn(['form_one_reference', 'registration']);
            $table->enum('status', ['active', 'inactive', 'graduated', 'suspended'])->default('active')->change();
        });
    }
};
