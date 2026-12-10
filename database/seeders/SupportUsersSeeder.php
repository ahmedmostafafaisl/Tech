<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Two Support users with the "support" role and all of its permissions (= super_admin's).
 *
 *   php artisan db:seed --class=SupportUsersSeeder
 *
 * No password is stored in the code. Each user's email/password come from .env:
 *   SUPPORT_USER_1_EMAIL, SUPPORT_USER_1_PASSWORD, SUPPORT_USER_2_EMAIL, SUPPORT_USER_2_PASSWORD
 * When a password isn't set, a random 16-character one is generated and printed once in the console — save
 * it then. Re-running never changes an existing user's password (it only re-applies the role/permissions).
 */
class SupportUsersSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = Role::where('name', 'super_admin')->value('guard_name') ?? config('auth.defaults.guard', 'web');
        $role = Role::firstOrCreate(['name' => 'support', 'guard_name' => $guard]);
        $role->syncPermissions(Permission::where('guard_name', $guard)->get());

        $users = [
            ['username' => 'support1', 'email' => env('SUPPORT_USER_1_EMAIL', 'support1@naqi.sa'), 'password' => env('SUPPORT_USER_1_PASSWORD')],
            ['username' => 'support2', 'email' => env('SUPPORT_USER_2_EMAIL', 'support2@naqi.sa'), 'password' => env('SUPPORT_USER_2_PASSWORD')],
        ];

        foreach ($users as $data) {
            $user = User::where('email', $data['email'])->first();

            if (! $user) {
                $password = $data['password'] ?: Str::password(16, symbols: false);

                $user = User::create([
                    'username' => $data['username'],
                    'email'    => $data['email'],
                    'password' => bcrypt($password),
                    'type'     => 'employee',
                    'role'     => 'support',
                    'status'   => 'active',
                ]);

                $this->command?->info("Created {$data['email']}" . ($data['password'] ? ' (password from .env)' : " — generated password: {$password}  (shown once, save it now)"));
            } else {
                $this->command?->info("{$data['email']} already exists — password unchanged, role re-applied.");
            }

            $user->syncRoles([$role]);
            $user->syncPermissions($role->permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
