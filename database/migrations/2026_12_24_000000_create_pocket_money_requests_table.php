<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Pocket money a parent tells the school about on the school website
 * (App\Services\PocketMoney): paid into a school bank account or to be handed
 * to the cashier. It waits for the cashier, who approves it (it then becomes a
 * deposit in pocket_transactions) or rejects it. A Form One student is not in
 * ShulePRO yet, so their notices carry the website's bill reference and the
 * cashier links the student when approving.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pocket_money_requests')) {
            Schema::create('pocket_money_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->nullable()->index();
                $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
                $table->string('form_one_reference', 40)->nullable()->index();
                $table->string('student_name', 150)->nullable();
                $table->decimal('amount', 12, 2);
                $table->string('method', 20);                 // a bank code (config/fees.php) or cash
                $table->string('reference', 100)->nullable();
                $table->date('paid_on')->nullable();
                $table->string('payer_name', 120)->nullable();
                $table->string('payer_phone', 30)->nullable();
                $table->string('note', 500)->nullable();
                $table->string('status', 20)->default('pending')->index();   // pending, approved, rejected
                $table->string('source', 20)->default('website');
                $table->decimal('amount_received', 12, 2)->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 300)->nullable();
                $table->foreignId('pocket_transaction_id')->nullable()->constrained('pocket_transactions')->nullOnDelete();
                $table->timestamps();
            });
        }

        // The cashier approves them ("manage pocket money"); make sure the
        // permissions exist and the cashier role holds them.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $view = Permission::findOrCreate('view pocket money', 'web');
        $manage = Permission::findOrCreate('manage pocket money', 'web');
        if ($cashier = Role::where('name', 'cashier')->first()) {
            $cashier->givePermissionTo($view, $manage);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('pocket_money_requests');
    }
};
