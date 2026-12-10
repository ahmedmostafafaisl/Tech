<?php

namespace Tests\Feature\Security;

use App\Models\User;

/**
 * Decision 2: only super_admin may create users or assign/change roles. Technicians, Support users,
 * supervisors (and admins) trying to change their own or someone else's role must be refused, and the
 * role must stay as it was.
 */
class RoleAssignmentAuthorizationTest extends SecurityTestCase
{
    private function roles(User $user): array
    {
        return $user->fresh()->getRoleNames()->all();
    }

    // ---- technicians ---------------------------------------------------------------------------------------

    public function test_technician_cannot_make_themselves_super_admin(): void
    {
        $tech = $this->tech();

        $this->withToken($this->tokenFor($tech))
            ->putJson("/api/users/{$tech->id}", ['role' => 'super_admin'])
            ->assertForbidden();

        $this->assertSame([], $this->roles($tech));
    }

    public function test_technician_cannot_change_another_users_role(): void
    {
        $tech = $this->tech();
        $other = $this->tech();

        foreach (['super_admin', 'support', 'supervisor'] as $role) {
            $this->withToken($this->tokenFor($tech))
                ->putJson("/api/users/{$other->id}", ['role' => $role])
                ->assertForbidden();
        }

        $this->assertSame([], $this->roles($other));
    }

    public function test_technician_cannot_create_users_on_either_route(): void
    {
        $tech = $this->tech();

        foreach (['/api/users', '/api/technician/users'] as $url) {
            $this->withToken($this->tokenFor($tech))->postJson($url, [
                'username' => 'evil', 'email' => "evil{$tech->id}@example.test", 'phone' => '0500000001',
                'password' => 'secret123', 'role' => 'super_admin',
            ])->assertForbidden();
        }

        $this->assertFalse(User::where('username', 'evil')->exists());
    }

    public function test_technician_cannot_change_own_status_or_warehouse(): void
    {
        $tech = $this->tech(['status' => 'active']);

        $this->withToken($this->tokenFor($tech))
            ->putJson("/api/users/{$tech->id}", ['warehouse_id' => 'WH-OTHER'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($tech))
            ->postJson("/api/users/{$tech->id}/status", ['status' => 'inactive'])
            ->assertForbidden();
    }

    public function test_technician_without_permissions_still_cannot_edit_own_profile(): void
    {
        $tech = $this->tech();

        $this->withToken($this->tokenFor($tech))
            ->putJson("/api/users/{$tech->id}", ['username' => 'renamed_tech'])
            ->assertForbidden();
    }

    public function test_admin_may_edit_own_profile_resending_unchanged_role_but_not_own_status(): void
    {
        $admin = $this->admin();

        $this->withToken($this->tokenFor($admin))
            ->putJson("/api/users/{$admin->id}", ['username' => 'renamed_admin', 'role' => 'admin', 'status' => 'active'])
            ->assertOk();

        $this->assertSame('renamed_admin', $admin->fresh()->username);

        $this->withToken($this->tokenFor($admin))
            ->putJson("/api/users/{$admin->id}", ['status' => 'inactive'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($admin))
            ->putJson("/api/users/{$admin->id}", ['role' => 'super_admin'])
            ->assertForbidden();

        $this->assertSame(['admin'], $admin->fresh()->getRoleNames()->all());
    }

    // ---- Support -------------------------------------------------------------------------------------------

    public function test_support_cannot_change_own_role(): void
    {
        $support = $this->support();

        $this->withToken($this->tokenFor($support))
            ->putJson("/api/users/{$support->id}", ['role' => 'super_admin'])
            ->assertForbidden();

        $this->assertSame(['support'], $this->roles($support));
    }

    public function test_support_cannot_change_another_users_role(): void
    {
        $support = $this->support();
        $tech = $this->tech();
        $supervisor = $this->supervisor();

        $this->withToken($this->tokenFor($support))
            ->putJson("/api/users/{$tech->id}", ['role' => 'supervisor'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($support))
            ->putJson("/api/users/{$supervisor->id}", ['role' => 'super_admin'])
            ->assertForbidden();

        $this->assertSame([], $this->roles($tech));
        $this->assertSame(['supervisor'], $this->roles($supervisor));
    }

    public function test_support_cannot_create_users_or_supervisors(): void
    {
        $support = $this->support();

        $this->withToken($this->tokenFor($support))->postJson('/api/users', [
            'username' => 'new_one', 'email' => 'new_one@example.test', 'phone' => '0500000002', 'role' => 'support',
        ])->assertForbidden();

        $this->withToken($this->tokenFor($support))->postJson('/api/support/supervisors', [
            'username' => 'new_sup', 'phone' => '0500000003',
        ])->assertForbidden();

        $this->assertFalse(User::whereIn('username', ['new_one', 'new_sup'])->exists());
    }

    public function test_support_cannot_change_a_supervisors_phone_but_can_rename(): void
    {
        $support = $this->support();
        $supervisor = $this->supervisor();
        $phone = $supervisor->phone;

        $this->withToken($this->tokenFor($support))
            ->putJson("/api/support/supervisors/{$supervisor->id}", ['phone' => '0599999999'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($support))
            ->putJson("/api/support/supervisors/{$supervisor->id}", ['username' => 'renamed_sup'])
            ->assertOk();

        $this->assertSame($phone, $supervisor->fresh()->phone);
        $this->assertSame('renamed_sup', $supervisor->fresh()->username);
    }

    public function test_support_cannot_edit_or_deactivate_privileged_accounts_through_users_api(): void
    {
        $support = $this->support();
        $superAdmin = $this->superAdmin();

        $this->withToken($this->tokenFor($support))
            ->putJson("/api/users/{$superAdmin->id}", ['password' => 'taken-over'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($support))
            ->postJson("/api/users/{$superAdmin->id}/status", ['status' => 'inactive'])
            ->assertForbidden();

        $this->assertSame('active', $superAdmin->fresh()->status);
    }

    // ---- supervisors ---------------------------------------------------------------------------------------

    public function test_supervisor_cannot_change_own_role(): void
    {
        $supervisor = $this->supervisor();

        $this->withToken($this->tokenFor($supervisor))
            ->putJson("/api/users/{$supervisor->id}", ['role' => 'super_admin'])
            ->assertForbidden();

        $this->assertSame(['supervisor'], $this->roles($supervisor));
    }

    public function test_supervisor_cannot_change_a_team_members_role(): void
    {
        $supervisor = $this->supervisor();
        $tech = $this->tech();
        $this->addToTeam($supervisor, $tech);

        $this->withToken($this->tokenFor($supervisor))
            ->putJson("/api/users/{$tech->id}", ['role' => 'supervisor'])
            ->assertForbidden();

        $this->assertSame([], $this->roles($tech));
    }

    public function test_supervisor_cannot_create_users(): void
    {
        $supervisor = $this->supervisor();

        $this->withToken($this->tokenFor($supervisor))->postJson('/api/users', [
            'username' => 'sup_made', 'email' => 'sup_made@example.test', 'phone' => '0500000004',
        ])->assertForbidden();
    }

    public function test_supervisor_status_changes_limited_to_own_team(): void
    {
        $supervisor = $this->supervisor();
        $member = $this->tech();
        $outsider = $this->tech();
        $this->addToTeam($supervisor, $member);

        $this->withToken($this->tokenFor($supervisor))
            ->postJson("/api/users/{$outsider->id}/status", ['status' => 'inactive'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($supervisor))
            ->postJson("/api/users/{$member->id}/status", ['status' => 'inactive'])
            ->assertOk();

        $this->assertSame('active', $outsider->fresh()->status);
        $this->assertSame('inactive', $member->fresh()->status);
    }

    // ---- admins and role definitions -----------------------------------------------------------------------

    public function test_admin_cannot_assign_roles_but_can_edit_a_technician(): void
    {
        $admin = $this->admin();
        $tech = $this->tech();

        $this->withToken($this->tokenFor($admin))
            ->putJson("/api/users/{$tech->id}", ['role' => 'admin'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($admin))
            ->putJson("/api/users/{$tech->id}", ['username' => 'edited_by_admin'])
            ->assertOk();

        $this->assertSame([], $this->roles($tech));
        $this->assertSame('edited_by_admin', $tech->fresh()->username);
    }

    public function test_admin_cannot_change_role_definitions(): void
    {
        $admin = $this->admin();

        $this->withToken($this->tokenFor($admin))
            ->postJson('/api/admin/roles', ['name' => 'shadow_admin'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($admin))
            ->postJson('/api/admin/permissions', ['name' => 'do anything'])
            ->assertForbidden();

        $this->withToken($this->tokenFor($admin))->getJson('/api/admin/roles')->assertOk();
    }

    // ---- super_admin ---------------------------------------------------------------------------------------

    public function test_super_admin_can_create_users_and_change_roles(): void
    {
        $superAdmin = $this->superAdmin();

        $this->withToken($this->tokenFor($superAdmin))->postJson('/api/users', [
            'username' => 'made_by_sa', 'email' => 'made_by_sa@example.test', 'phone' => '0500000005',
            'password' => 'secret123', 'role' => 'support', 'type' => 'employee',
        ])->assertSuccessful();

        $created = User::where('username', 'made_by_sa')->firstOrFail();
        $this->assertSame(['support'], $this->roles($created));

        $this->withToken($this->tokenFor($superAdmin))
            ->putJson("/api/users/{$created->id}", ['role' => 'supervisor'])
            ->assertOk();

        $this->assertSame(['supervisor'], $this->roles($created));

        $this->withToken($this->tokenFor($superAdmin))->postJson('/api/support/supervisors', [
            'username' => 'sup_by_sa', 'phone' => '0500000006',
        ])->assertCreated();
    }
}
