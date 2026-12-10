<?php

namespace Tests\Feature\Security;

use App\Models\SupervisorTechnician;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Shared fixtures for the security feature tests. Runs against a real (migrated) MySQL/MariaDB database;
 * every test is wrapped in a transaction and rolled back.
 */
abstract class SecurityTestCase extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['super_admin', 'admin', 'support', 'supervisor'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        foreach (['update technicians', 'update employees', 'update customers'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    protected function makeUser(string $type = 'tech', ?string $role = null, array $attributes = []): User
    {
        $user = User::create(array_merge([
            'username' => 'user_' . Str::random(6),
            'email'    => Str::random(10) . '@example.test',
            'phone'    => '05' . random_int(10000000, 99999999),
            'password' => bcrypt('secret-password'),
            'type'     => $type,
            'status'   => 'active',
        ], $attributes));

        if ($role !== null) {
            $user->assignRole($role);
        }

        return $user->fresh();
    }

    protected function tech(array $attributes = []): User
    {
        return $this->makeUser('tech', null, $attributes);
    }

    protected function superAdmin(): User
    {
        return $this->makeUser('employee', 'super_admin');
    }

    protected function admin(): User
    {
        $admin = $this->makeUser('employee', 'admin');
        $admin->givePermissionTo(['update technicians', 'update employees', 'update customers']);

        return $admin->fresh();
    }

    protected function support(): User
    {
        return $this->makeUser('employee', 'support');
    }

    protected function supervisor(): User
    {
        return $this->makeUser('employee', 'supervisor');
    }

    protected function addToTeam(User $supervisor, User $technician): void
    {
        SupervisorTechnician::create([
            'supervisor_id' => $supervisor->id,
            'technician_id' => $technician->id,
            'assigned_by'   => $supervisor->id,
        ]);
    }

    /** Sends a request with a real Sanctum token (so token deletion and the active check are exercised). */
    public function withToken(string $token, string $type = 'Bearer')
    {
        // Forget the user the guard resolved on an earlier request of the same test.
        $this->app['auth']->forgetGuards();

        return parent::withToken($token, $type);
    }

    protected function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }
}
