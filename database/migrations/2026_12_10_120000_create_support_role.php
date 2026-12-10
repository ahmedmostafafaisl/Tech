<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the "support" role with the same permissions as super_admin (all of them), so it exists on every
 * environment via `php artisan migrate` — without running RolesAndPermissionsSeeder, which also creates demo
 * users with a default password and must not be run on production.
 *
 * The routes for this role are in routes/support.php (prefix /api/support).
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Same guard as the existing roles (super_admin), so role:support checks behave like role:super_admin.
        $guard = Role::where('name', 'super_admin')->value('guard_name') ?? config('auth.defaults.guard', 'web');

        $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => $guard]);
        $support->syncPermissions(Permission::where('guard_name', $guard)->get());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::where('name', 'support')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
