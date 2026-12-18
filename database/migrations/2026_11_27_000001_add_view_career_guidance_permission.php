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

        // Role::permission() throws for a permission that doesn't exist yet,
        // which is the case on a fresh database (the seeders create these).
        $related = Permission::where('guard_name', 'web')
            ->whereIn('name', ['view session reports', 'view counseling intake forms', 'view aptitude tests'])
            ->pluck('name')
            ->all();

        $roles = Role::whereIn('name', ['Admin', 'Principal', 'Academic'])->get()
            ->merge($related ? Role::permission($related)->get() : collect())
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
