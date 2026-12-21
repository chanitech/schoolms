<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A student's bill can be a school bus or school shop bill (App\Services\FeeExtras),
 * which parents of continuing students choose on the school website. Class and
 * brought-forward bills keep category null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_bills', function (Blueprint $table) {
            if (! Schema::hasColumn('student_bills', 'category')) {
                $table->string('category', 20)->nullable()->after('bill_id')->index();
            }
            if (! Schema::hasColumn('student_bills', 'details')) {
                $table->json('details')->nullable()->after('notes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('student_bills', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn(['category', 'details']);
        });
    }
};
