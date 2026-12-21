<?php

use App\Support\FeeBanks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Accountants work by bank: payments.bank says which bank a payment went
 * through and users.fee_bank which bank an accountant handles. Existing
 * payments get the bank their method names ("NMB Bank" from the website).
 * Accountants may verify and flag payments; one given a bank sees only that
 * bank's, and one without a bank (or an assigned class) sees none.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'fee_bank')) {
            Schema::table('users', fn (Blueprint $table) => $table->string('fee_bank', 20)->nullable()->after('role'));
        }
        if (! Schema::hasColumn('payments', 'bank')) {
            Schema::table('payments', fn (Blueprint $table) => $table->string('bank', 20)->nullable()->after('method')->index());
        }

        DB::table('payments')->whereNull('bank')->whereNotNull('method')->orderBy('id')
            ->select(['id', 'method'])
            ->chunkById(500, function ($payments) {
                foreach ($payments as $payment) {
                    if ($bank = FeeBanks::fromText($payment->method)) {
                        DB::table('payments')->where('id', $payment->id)->update(['bank' => $bank]);
                    }
                }
            });

        if ($role = Role::where('name', 'accountant')->where('guard_name', 'web')->first()) {
            foreach (['verify payments', 'flag payments', 'view payments'] as $name) {
                $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        if ($role = Role::where('name', 'accountant')->where('guard_name', 'web')->first()) {
            $role->revokePermissionTo(['verify payments', 'flag payments']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['bank']);
            $table->dropColumn('bank');
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('fee_bank'));
    }
};
