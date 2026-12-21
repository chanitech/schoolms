<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Career Guidance (Counseling Office): every role that already works with
// counseling or academic results gets it; class teachers see their own class
// through the is-class-coordinator gate without this permission.
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $p = Permission::firstOrCreate(['name' => 'view career guidance', 'guard_name' => 'web']);

        // Role::permission() throws for a permission that does not exist yet,
        // as on a fresh database before the seeders run.
        $existing = Permission::whereIn('name', ['view session reports', 'view counseling intake forms', 'view aptitude tests'])
            ->where('guard_name', 'web')->pluck('name')->all();
        $roles = Role::whereIn('name', ['Admin', 'Principal', 'Academic'])->get()
            ->merge($existing ? Role::permission($existing)->get() : collect())
            ->unique('id');
        foreach ($roles as $role) $role->givePermissionTo($p);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'view career guidance')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
