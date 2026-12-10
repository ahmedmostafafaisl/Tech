<?php

namespace App\Services\Auth;

use App\Models\User;

/**
 * Who may create users, change roles, and edit or (de)activate which accounts.
 *
 * Rules (every user-management endpoint goes through these):
 *  - Creating a user (any type, any role): super_admin only.
 *  - Assigning or changing a role: super_admin only. This covers every role, not just the privileged ones,
 *    because creating users is super_admin-only too, and roles carry permissions.
 *  - A privileged account (super_admin, admin, support, supervisor) can be edited or (de)activated only by a
 *    super_admin; its owner may still edit their own profile fields (below).
 *  - Your own account: only profile fields (username, email, phone, image, password, pin_code), and only with
 *    the permission for your account type (as before). Never your own role, status, department, technician
 *    ids or warehouse.
 *  - Anyone else: the permission for the target's type ("update technicians" / "update employees" /
 *    "update customers"), or super_admin.
 *
 * Only fields whose value actually changes count, so a client that sends the whole form back with the same
 * role/status is not refused for fields it did not change.
 */
final class UserManagementAuthorizer
{
    public const SUPER_ADMIN = 'super_admin';

    /** Roles whose holders only a super_admin may edit, and that only a super_admin may grant. */
    public const PRIVILEGED_ROLES = ['super_admin', 'admin', 'support', 'supervisor'];

    /** Fields a user may change on their own account. */
    public const SELF_EDITABLE = ['username', 'email', 'phone', 'image', 'password', 'pin_code'];

    private const TYPE_PERMISSION = [
        'tech'     => 'update technicians',
        'employee' => 'update employees',
        'customer' => 'update customers',
    ];

    public static function isSuperAdmin(?User $actor): bool
    {
        return $actor !== null && $actor->hasRole(self::SUPER_ADMIN);
    }

    public static function isPrivileged(User $user): bool
    {
        return $user->hasAnyRole(self::PRIVILEGED_ROLES);
    }

    /** Null when allowed; otherwise the reason (safe to return to the client). */
    public static function createDenial(?User $actor): ?string
    {
        return self::isSuperAdmin($actor) ? null : 'Only a super admin can create users.';
    }

    /**
     * Null when $actor may apply $input to $target; otherwise the reason.
     *
     * @param  array<string, mixed>  $input  the request input (unvalidated is fine: only keys and values are read)
     */
    public static function updateDenial(?User $actor, User $target, array $input): ?string
    {
        if ($actor === null) {
            return 'Unauthenticated.';
        }

        if (self::isSuperAdmin($actor)) {
            return null;
        }

        $changed = self::changedFields($target, $input);

        if (in_array('role', $changed, true)) {
            return 'Only a super admin can assign or change roles.';
        }

        if ($actor->is($target)) {
            $notAllowed = array_values(array_diff($changed, self::SELF_EDITABLE));

            if ($notAllowed !== []) {
                return 'You cannot change these fields on your own account: ' . implode(', ', $notAllowed) . '.';
            }
            // Own profile fields still need the permission for this account type, as before this change:
            // this class only ever narrows who may edit what.
        } elseif (self::isPrivileged($target)) {
            return 'Only a super admin can edit this account.';
        }

        return self::hasTypePermission($actor, $target) ? null : 'You are not authorized to update this user.';
    }

    /** Null when $actor may set $target's status; otherwise the reason. Supervisors: their own team only. */
    public static function statusDenial(?User $actor, User $target, ?string $newStatus): ?string
    {
        if ($actor === null) {
            return 'Unauthenticated.';
        }

        if (self::isSuperAdmin($actor)) {
            return null;
        }

        if ($actor->is($target)) {
            return 'You cannot change your own status.';
        }

        if (self::isPrivileged($target)) {
            return 'Only a super admin can activate or deactivate this account.';
        }

        if ($actor->hasRole('supervisor')) {
            $inTeam = $target->type === 'tech'
                && \App\Services\Supervisor\SupervisorTeam::technician($actor, (int) $target->id) !== null;

            return $inTeam ? null : 'This technician is not in your team.';
        }

        return self::hasTypePermission($actor, $target) ? null : 'You are not authorized to update this user.';
    }

    /** @return list<string> the input keys whose value differs from the target's current value */
    public static function changedFields(User $target, array $input): array
    {
        $changed = [];

        foreach ($input as $key => $value) {
            if ($key === 'role') {
                if ($value === null || $value === '') {
                    continue;
                }
                $current = $target->getRoleNames()->all();
                if ($current !== [(string) $value]) {
                    $changed[] = 'role';
                }
                continue;
            }

            // Secrets and files are always treated as changes: they cannot be compared to what is stored.
            if (in_array($key, ['password', 'pin_code', 'image'], true)) {
                if ($value !== null && $value !== '') {
                    $changed[] = $key;
                }
                continue;
            }

            if (! array_key_exists($key, $target->getAttributes())) {
                continue; // not a user column: validation drops it anyway
            }

            if ((string) ($target->getAttribute($key) ?? '') !== (string) ($value ?? '')) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    private static function hasTypePermission(User $actor, User $target): bool
    {
        $permission = self::TYPE_PERMISSION[$target->type] ?? null;

        return $permission !== null && $actor->checkPermissionTo($permission);
    }
}
